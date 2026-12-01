<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Unit;
use App\Models\Building;
use App\Models\Block;
use App\Models\BuildingBankAccount;
use App\Models\FinancialCategory;
use App\Models\Fund;
use App\Services\Security\BuildingPermissionScopeService;
use App\Services\Web\ManagementUiContextService;
use App\Support\ManagementPageCatalog;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class FinanceWorkspacePageController extends Controller
{
    public function __invoke(Request $request, string $resource, PermissionChecker $permissions, ManagementUiContextService $ui): Response
    {
        $user = $request->user();
        $invoiceHistory = $resource === 'expenses' && $request->boolean('history');
        $permissionResource = $invoiceHistory ? 'invoices' : $resource;
        $configuration = $ui->resourceForUser($user, config("management_crud.resources.$permissionResource"));
        $required = config("management_crud.resources.$permissionResource.permission");
        $prefix = explode('.', $required)[0];
        $actionPermissions = [];
        foreach ($configuration['actions'] ?? [] as $action) {
            $actionPermissions[$action['key']] = $prefix.'.'.($resource === 'loyalty-claims' ? 'update' : match ($action['key']) { 'paid' => 'pay', default => $action['key'] });
        }
        $buildingIds = app(BuildingPermissionScopeService::class)->buildingIds($user, $required);
        $buildings = Building::query()->when($buildingIds !== null, fn ($query) => $query->whereIn('id', $buildingIds))->orderBy('title')->get()
            ->filter(fn ($building): bool => $resource === 'expenses' || $permissions->allows($user, $required, $building))
            ->map(function ($building) use ($user, $permissions, $prefix, $actionPermissions): array {
                $abilities = [];
                foreach (array_unique(['invoices.view', 'invoices.create', 'invoices.update', 'invoices.delete', 'invoices.issue', 'invoices.adjust', 'payments.view', 'payments.create', 'payments.verify', 'charge-periods.view', "$prefix.create", "$prefix.update", "$prefix.delete", ...array_values($actionPermissions)]) as $permission) {
                    $abilities[$permission] = $permissions->allows($user, $permission, $building);
                }

                return ['id' => $building->id, 'title' => $building->title, 'currency' => $building->currency, 'abilities' => $abilities];
            })->values();
        $readableIds = in_array($resource, ['invoices', 'invoice-installments', 'payments'], true)
            ? $buildings->filter(fn (array $building): bool => $building['abilities']['invoices.view'])->pluck('id') : collect();
        if ($resource === 'expenses' && ! $invoiceHistory) $readableIds = $buildings->pluck('id');
        if ($invoiceHistory) $readableIds = $buildings->filter(fn ($building) => $building['abilities']['invoices.view'])->pluck('id');
        $units = Unit::query()->whereHas('floor.block', fn ($query) => $query->whereIn('building_id', $readableIds))
            ->with('floor.block.building')->orderBy('unit_number')->get()
            ->filter(fn ($unit) => $resource !== 'expenses' || $invoiceHistory || ($unit->is_active && ($permissions->allows($user, 'expenses.view', $unit->floor->block->building) || $permissions->allows($user, 'expenses.view', $unit->floor->block))))
            ->map(fn (Unit $unit): array => [
                'id' => $unit->id, 'building_id' => $unit->floor->block->building_id, 'block_id' => $unit->floor->block_id,
                'label' => $unit->floor->block->title.' / '.($unit->floor->title ?: 'طبقه '.$unit->floor->floor_number).' / واحد '.$unit->unit_number,
            ])->values();
        if ($request->boolean('glance_embed') && (in_array($resource, ['invoices', 'invoice-installments', 'payments'], true) || $invoiceHistory)) {
            $unit = $units->firstWhere('id', $request->integer('unit_id'));
            abort_unless($unit && $unit['building_id'] === $request->integer('building_id'), 403);
            $units = collect([$unit]);
            $buildings = $buildings->where('id', $unit['building_id'])->values();
        }
        $visible = $ui->visibleResourceKeys($user);
        $navigation = collect(config('management_crud.resources'))->filter(fn (array $item, string $key): bool => $item['group'] === 'finance' && in_array($key, $visible, true))
            ->map(fn (array $item, string $key): array => ['key' => $key, 'title' => ManagementPageCatalog::FINANCE_TITLES[$key] ?? $item['title'], 'url' => route('management.operations.show', $key)])->values();
        $scopeIds = $buildings->pluck('id');
        $lookups = [];
        $blocks = collect();
        if ($resource === 'incomes') {
            $lookups['fund_id'] = Fund::query()->whereIn('building_id', $scopeIds)->orderBy('title')->get()
                ->map(fn ($fund): array => ['value' => $fund->id, 'label' => $fund->title, 'building_id' => $fund->building_id])->values();
            $lookups['financial_category_id'] = FinancialCategory::query()->where(fn ($query) => $query->whereIn('building_id', $scopeIds)->orWhereNull('building_id'))
                ->where('type', $resource === 'expenses' ? 'expense' : 'income')->where('is_active', true)->orderBy('title')->get()
                ->map(fn ($category): array => ['value' => $category->id, 'label' => $category->title, 'building_id' => $category->building_id])->values();
        }
        if ($resource === 'expenses') {
            $directCategoryIds = \App\Models\ChargeFormula::whereIn('building_id', $scopeIds)->where('is_active', true)
                ->where('calculation_type', 'unit_expense')->with('chargeItems')->get()
                ->flatMap(fn ($formula) => $formula->chargeItems->pluck('financial_category_id'))->all();
            $lookups['category_parent_id'] = FinancialCategory::query()
                ->where(fn ($q) => $q->whereIn('building_id', $scopeIds)->orWhereNull('building_id'))
                ->where('type', 'expense')->whereNull('parent_id')->where('is_active', true)->orderBy('title')->get()
                ->map(fn ($category) => ['value' => $category->id, 'label' => $category->title, 'building_id' => $category->building_id])->values();
            $lookups['financial_category_id'] = FinancialCategory::query()
                ->where(fn ($q) => $q->whereIn('building_id', $scopeIds)->orWhereNull('building_id'))
                ->where('type', 'expense')->whereNotNull('parent_id')->where('is_active', true)
                ->whereHas('parent', fn ($q) => $q->where('is_active', true))->with('parent')->orderBy('title')->get()
                ->map(fn ($category) => ['value' => $category->id, 'label' => $category->title,
                    'parent_id' => $category->parent_id, 'parent_title' => $category->parent->title, 'building_id' => $category->building_id, 'direct_per_unit' => in_array($category->id, $directCategoryIds, true)])->values();
            $blocks = Block::query()->whereIn('building_id', $scopeIds)->orderBy('sort_order')->get()->map(function (Block $block) use ($user, $permissions): array {
                $abilities = [];
                foreach (['view', 'create', 'update', 'delete'] as $action) $abilities[$action] = $permissions->allows($user, "expenses.$action", $block);
                return ['value' => $block->id, 'label' => $block->title, 'building_id' => $block->building_id, 'abilities' => $abilities];
            })->values();
            $lookups['block_id'] = $blocks;
        }
        if ($resource === 'expense-categories') {
            $lookups['parent_id'] = FinancialCategory::whereIn('building_id', $scopeIds)->where('type', 'expense')
                ->whereNull('parent_id')->orderBy('title')->get()->map(fn ($category) => [
                    'value' => $category->id, 'label' => $category->title, 'building_id' => $category->building_id,
                ])->values();
        }
        if ($resource === 'wallet-payouts') {
            $lookups['building_bank_account_id'] = BuildingBankAccount::query()->whereIn('building_id', $scopeIds)->where('is_verified', true)->where('is_active', true)->get()
                ->map(fn ($account): array => ['value' => $account->id, 'label' => $account->bank_name.' · '.$account->account_holder_name.' · '.$account->iban, 'building_id' => $account->building_id])->values();
        }

        return Inertia::render($invoiceHistory || in_array($resource, ['invoices', 'invoice-installments', 'payments'], true) ? 'management/finance/Invoices' : 'management/finance/Records', [
            'resourceKey' => $invoiceHistory ? 'invoices' : $resource,
            'archiveOnly' => $invoiceHistory,
            'title' => $invoiceHistory ? 'صورتحساب ساختمان · سوابق واحدها' : config("management_crud.resources.$resource.title"),
            'resource' => $configuration,
            'workspace' => [
                'periods' => in_array($resource, ['expenses', 'invoices', 'invoice-installments'], true) ? \App\Models\ChargePeriod::whereIn('building_id', $readableIds)->whereIn('status', ['draft', 'calculated'])->orderBy('period_start')->orderBy('id')->get(['id', 'building_id', 'title', 'period_start', 'period_end', 'due_date', 'status']) : [],
                'buildings' => $buildings, 'units' => $units, 'navigation' => $navigation,
                'chargeTabs' => ManagementPageCatalog::CHARGE_TABS, 'groups' => ManagementPageCatalog::FINANCE_GROUPS, 'prefix' => $prefix, 'actionPermissions' => $actionPermissions,
                'lookups' => $lookups, 'blocks' => $blocks,
                'initial' => $request->only(['building_id', 'unit_id', 'unit_invoice_id', 'charge_period_id']),
            ],
            'csrfToken' => csrf_token(),
        ]);
    }
}
