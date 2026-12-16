<?php

namespace App\Services\Subscriptions;

use App\Models\ActivityLog;
use App\Models\Block;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Unit;
use App\Models\User;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BuildingRemoval
{
    // These records are never discarded when cleaning up an unused structure.
    private const BUSINESS = [
        'building_emergency_contacts', 'building_rules', 'building_features', 'building_facilities',
        'financial_accounts', 'charge_formulas', 'charge_periods', 'financial_transactions', 'payments',
        'building_incomes', 'loyalty_rules', 'loyalty_rewards', 'support_tickets', 'generated_reports',
        'meeting_minutes', 'service_requests', 'accounting_periods', 'financial_reconciliations',
        'building_charge_policies', 'building_expense_allocation_rules', 'building_bank_accounts',
        'wallet_payout_requests', 'building_bill_payments', 'building_service_financial_settings',
        'building_wallet_accounting_profiles', 'wallet_accounting_postings', 'building_complex_requests',
        'unit_invoices', 'building_expenses', 'wallet_cash_documents', 'charge_sms_notices',
        'fund_cash_documents', 'announcements',
    ];

    public function __construct(private readonly PermissionChecker $permissions) {}

    public function allowed(User $user): bool
    {
        return $this->permissions->allows($user, 'subscriptions.manage')
            && $user->userRoleAssignments()->active()->whereNull('scope_type')->whereNull('scope_id')
                ->whereHas('role', fn ($q) => $q->where('name', 'superadmin'))->exists();
    }

    public function restore(User $actor, int $id): void
    {
        abort_unless($this->allowed($actor), 403);
        DB::transaction(function () use ($actor, $id) {
            $building = Building::onlyTrashed()->lockForUpdate()->findOrFail($id);
            $building->restore();
            $this->audit($actor, $building, 'restored');
        }, 3);
    }

    public function remove(User $actor, Building $target): string
    {
        abort_unless($this->allowed($actor), 403);
        try {
            return DB::transaction(function () use ($actor, $target) {
                $building = Building::lockForUpdate()->findOrFail($target->id);
                if (! array_key_exists('last_visited_at', $building->getAttributes())) {
                    $this->deny('ابتدا به‌روزرسانی بانک اطلاعاتی را اجرا کنید.');
                }
                $id = $building->id;
                $direct = fn ($table) => DB::table($table)->where('building_id', $id);
                $blocks = $this->ids($direct('blocks'));
                $floors = $this->ids(DB::table('floors')->whereIntegerInRaw('block_id', $blocks));
                $units = $this->ids(DB::table('units')->whereIntegerInRaw('floor_id', $floors));
                $byUnit = fn ($table) => DB::table($table)->whereIntegerInRaw('unit_id', $units);
                $targets = [
                    (new Building)->getMorphClass() => [$id], (new Block)->getMorphClass() => $blocks,
                    (new Floor)->getMorphClass() => $floors, (new Unit)->getMorphClass() => $units,
                ];
                $related = fn ($table, $key) => $this->related($table, $key, $targets);
                $roles = $related('user_role_assignments', 'scope');
                $managers = DB::table('roles')->whereIn('name', ['building_manager', 'block_manager'])->select('id');
                // The initial manager belongs to the setup, not the resident list.
                $people = $byUnit('unit_ownerships')->exists() || $byUnit('unit_occupancies')->exists()
                    || $byUnit('unit_invitations')->exists() || $direct('building_staff')->exists()
                    || $related('managed_user_scopes', 'scope')->exists()
                    || (clone $roles)->whereNotIn('role_id', $managers)->exists()
                    || (clone $roles)->distinct()->count('user_id') > 1;

                $structural = $floors || $direct('parking_spaces')->exists() || $direct('storage_units')->exists();
                $records = [
                    $direct('blocks'), DB::table('floors')->whereIntegerInRaw('id', $floors),
                    DB::table('units')->whereIntegerInRaw('id', $units), $roles,
                    $direct('parking_spaces'), $direct('storage_units'), $direct('building_subscriptions'),
                    $direct('financial_categories'), $direct('funds'), $related('wallets', 'owner'),
                    $byUnit('unit_parking_assignments'), $byUnit('unit_storage_assignments'),
                    $byUnit('unit_resident_counts'), $related('activity_logs', 'subject'),
                ];
                $protected = [
                    $related('file_relations', 'related'), $related('document_records', 'documentable'),
                    $related('system_settings', 'scope'), $related('loyalty_accounts', 'owner'),
                    $related('announcement_targets', 'target'), $direct('building_staff'),
                    $related('managed_user_scopes', 'scope'),
                ];
                foreach (self::BUSINESS as $table) {
                    $protected[] = $direct($table);
                }
                foreach (['unit_ownerships', 'unit_occupancies', 'unit_invitations', 'guest_visits',
                    'unit_charge_settings', 'facility_reservations', 'charge_calculations',
                    'charge_expense_allocations', 'charge_sms_recipients', 'announcement_deliveries'] as $table) {
                    $protected[] = $byUnit($table);
                }
                $latest = $this->latest($protected);
                if ($people || $structural) {
                    $last = max($building->created_at?->toDateTimeString(), $building->updated_at?->toDateTimeString(),
                        $building->last_visited_at, $building->setup_completed_at?->toDateTimeString(), $latest, $this->latest($records));
                    $months = $people ? 3 : 1;
                    if (! $last || now()->startOfSecond()->lte(Carbon::parse($last)->addMonthsNoOverflow($months))) {
                        $this->deny($people ? 'ساختمان دارای کاربر است و بیش از سه ماه از آخرین فعالیت نگذشته است.' : 'باید بیش از یک ماه از آخرین ثبت، تغییر یا مراجعه گذشته باشد.');
                    }
                }
                if ($people) {
                    $building->delete();
                    $this->audit($actor, $building, 'archived');

                    return 'ساختمان بایگانی شد و از بخش ساختمان‌های حذف‌شده قابل بازگردانی است.';
                }

                $wallets = $related('wallets', 'owner');
                $walletIds = $this->ids($wallets);
                if ($latest || (clone $wallets)->where(fn ($q) => $q->where('balance', '<>', 0)->orWhere('locked_balance', '<>', 0))->exists()
                    || DB::table('wallet_reconciliations')->whereIntegerInRaw('wallet_id', $walletIds)->exists()
                    || $direct('building_subscriptions')->get()->contains(fn ($row) => (json_decode($row->metadata ?? '{}', true)['provisioned_as'] ?? null) !== 'initial_trial' || $row->renewed_at)
                    || $direct('funds')->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'building_cash'))->exists()
                    || $direct('financial_categories')->where(fn ($q) => $q->whereNull('default_key')
                        ->orWhere('is_active', false)->orWhereColumn('updated_at', '>', 'created_at'))->exists()) {
                    $this->deny('ساختمان اطلاعات عملیاتی یا مالی دارد.');
                }

                $wallets->delete();
                $roles->delete();
                foreach (['unit_parking_assignments', 'unit_storage_assignments', 'unit_resident_counts'] as $table) {
                    $byUnit($table)->delete();
                }
                DB::table('units')->whereIntegerInRaw('id', $units)->delete();
                DB::table('floors')->whereIntegerInRaw('id', $floors)->delete();
                $direct('financial_categories')->whereNotNull('parent_id')->delete();
                foreach (['blocks', 'storage_units', 'parking_spaces', 'financial_categories', 'building_subscriptions', 'funds'] as $table) {
                    $direct($table)->delete();
                }
                $building->forceDelete();
                $this->audit($actor, $building, 'permanently_deleted');

                return 'ساختمان به‌طور دائمی حذف شد.';
            }, 3);
        } catch (QueryException $error) {
            if ($error->getCode() !== '23000') {
                throw $error;
            }
            $this->deny('اطلاعات وابسته به ساختمان وجود دارد.');
        }
    }

    private function ids(Builder $query): array
    {
        return (clone $query)->orderBy('id')->lockForUpdate()->pluck('id')->all();
    }

    private function related(string $table, string $key, array $targets): Builder
    {
        return DB::table($table)->where(function ($query) use ($key, $targets) {
            foreach ($targets as $type => $ids) {
                $query->orWhere(fn ($q) => $q->where($key.'_type', $type)->whereIntegerInRaw($key.'_id', $ids));
            }
        });
    }

    private function latest(array $queries): ?string
    {
        $summary = null;
        foreach ($queries as $query) {
            $part = (clone $query)->selectRaw("MAX(COALESCE(updated_at, created_at, '9999-12-31')) AS last_change");
            $summary = $summary ? $summary->unionAll($part) : $part;
        }

        return DB::query()->fromSub($summary, 'changes')->max('last_change');
    }

    private function deny(string $reason): never
    {
        throw ValidationException::withMessages(['building' => 'امکان حذف وجود ندارد. '.$reason]);
    }

    private function audit(User $actor, Building $building, string $action): void
    {
        ActivityLog::create(['user_id' => $actor->id, 'module' => 'buildings', 'action' => $action,
            'subject_type' => $building->getMorphClass(), 'subject_id' => $building->id,
            'properties' => ['code' => $building->code]]);
    }
}
