<?php

namespace App\Services\Funds;

use App\Enums\PaymentMethod;
use App\Models\Building;
use App\Models\BuildingBankAccount;
use App\Models\File;
use App\Models\Fund;
use App\Models\FundCashDocument;
use App\Models\PaymentTransaction;
use App\Models\Unit;
use App\Models\User;
use App\Models\WalletCashDocument;
use App\Services\Files\FileStorageService;
use App\Services\InvoicePaymentAllocationService;
use App\Services\MonthlyUnitStatementService;
use App\Services\PaymentService;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FundCashDocumentService
{
    public function __construct(
        private readonly BuildingCashFundService $funds,
        private readonly FileStorageService $files,
        private readonly PermissionChecker $permissions,
        private readonly InvoicePaymentAllocationService $allocations,
        private readonly PaymentService $payments,
    ) {}

    public function post(Building $building, User $actor, array $data, ?UploadedFile $image = null): FundCashDocument
    {
        abort_unless($this->permissions->allows($actor, 'wallet-cash.manage', $building)
            || (! empty($data['unit_id']) && ($data['direction'] ?? null) === 'receipt'
                && $this->permissions->allows($actor, 'unit-wallet-deposits.create', $building)), 403);
        $data = Validator::make($data, [
            'uuid' => ['required', 'uuid'], 'direction' => ['required', 'in:receipt,payment'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'document_number' => ['required', 'string', 'max:100'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'building_bank_account_id' => ['required', 'integer', 'min:1'],
            'settlement_target' => ['nullable', 'regex:/^(invoice|period):[1-9][0-9]*$/'],
            'description' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $file = null;
        try {
            return DB::transaction(function () use ($building, $actor, $data, $image, &$file) {
                Building::whereKey($building->id)->lockForUpdate()->firstOrFail();
                $unit = empty($data['unit_id']) ? null : Unit::whereHas('floor.block', fn ($q) => $q->where('building_id', $building->id))
                    ->lockForUpdate()->findOrFail($data['unit_id']);
                [$targetType, $targetId] = empty($data['settlement_target']) ? [null, null] : explode(':', $data['settlement_target']);
                if (($unit && $data['direction'] === 'receipt' && ! $targetId) || ($targetId && (! $unit || $data['direction'] !== 'receipt'))) {
                    throw ValidationException::withMessages(['settlement_target' => 'برای دریافت واحد، صورتحساب یا دوره موردنظر را انتخاب کنید.']);
                }
                $existing = FundCashDocument::where('uuid', $data['uuid'])->orWhere(fn ($q) => $q->where('building_id', $building->id)
                    ->where('direction', $data['direction'])->where('document_number', trim($data['document_number'])))->first();
                if ($existing) {
                    foreach (['building_id' => $building->id, 'unit_id' => $unit?->id, 'direction' => $data['direction'],
                        'amount' => (int) $data['amount'], 'building_bank_account_id' => $data['building_bank_account_id'],
                        'unit_invoice_id' => $targetType === 'invoice' ? $targetId : null,
                        'charge_period_id' => $targetType === 'period' ? $targetId : null,
                        'document_number' => trim($data['document_number']), 'description' => $data['description'] ?? null] as $field => $value) {
                        if ((string) $existing->$field !== (string) $value) {
                            throw ValidationException::withMessages(['document_number' => 'این شناسه یا شماره سند قبلاً با اطلاعات دیگری ثبت شده است.']);
                        }
                    }

                    return $existing;
                }
                $legacy = WalletCashDocument::where('building_id', $building->id)->where('direction', $data['direction'])
                    ->where('document_number', trim($data['document_number']))->exists();
                $legacyDeposit = $data['direction'] === 'receipt' && PaymentTransaction::where('idempotency_key',
                    'manager-deposit:'.$building->id.':'.hash('sha256', trim($data['document_number'])))->exists();
                if ($legacy || $legacyDeposit) {
                    throw ValidationException::withMessages(['document_number' => 'این سند قبلاً در سوابق کیف پول ثبت شده است و قابل ثبت مجدد در صندوق نیست.']);
                }
                $account = BuildingBankAccount::where('building_id', $building->id)->where('is_active', true)
                    ->lockForUpdate()->find($data['building_bank_account_id']);
                if (! $account) {
                    throw ValidationException::withMessages(['building_bank_account_id' => 'حساب بانکی فعال همین ساختمان را انتخاب کنید.']);
                }
                $fund = $this->funds->forBuilding($building);
                $fund = Fund::whereKey($fund->id)->lockForUpdate()->firstOrFail();
                if (FundCashDocument::where('fund_id', $fund->id)->where('currency', '!=', $building->currency ?: 'IRR')->exists()) {
                    throw ValidationException::withMessages(['currency' => 'واحد پول ساختمان با اسناد قبلی صندوق یکسان نیست.']);
                }
                if (! $fund->is_active) {
                    throw ValidationException::withMessages(['fund' => 'صندوق ساختمان غیرفعال است.']);
                }
                if ($data['direction'] === 'payment' && $this->funds->balance($fund) < (int) $data['amount']) {
                    throw ValidationException::withMessages(['balance' => 'مانده ثبت‌شده صندوق برای این پرداخت کافی نیست.']);
                }
                $payment = null;
                if ($targetId) {
                    $invoices = app(MonthlyUnitStatementService::class)->query([$unit->id])->where('building_id', $building->id)
                        ->when($targetType === 'invoice', fn ($q) => $q->whereKey($targetId), fn ($q) => $q->where('charge_period_id', $targetId))->get();
                    $payment = $this->allocations->create($invoices, $actor, PaymentMethod::BankTransfer,
                        'fund-receipt:'.$data['uuid'], 'واریزی صندوق: '.trim($data['document_number']), (int) $data['amount']);
                }
                $document = FundCashDocument::create([
                    'uuid' => $data['uuid'], 'building_id' => $building->id, 'fund_id' => $fund->id,
                    'building_bank_account_id' => $account->id, 'unit_id' => $unit?->id,
                    'unit_invoice_id' => $targetType === 'invoice' ? $targetId : null,
                    'charge_period_id' => $targetType === 'period' ? $targetId : null,
                    'payment_id' => $payment?->id, 'direction' => $data['direction'], 'amount' => $data['amount'],
                    'currency' => $building->currency ?: 'IRR', 'document_number' => trim($data['document_number']),
                    'description' => $data['description'] ?? null, 'created_by' => $actor->id,
                ]);
                if ($image) {
                    $file = $this->files->store($image, $actor, $building, ['category' => 'receipt', 'purpose' => 'fund_cash_document:'.$document->id]);
                    $document->update(['file_id' => $file->id]);
                }
                if ($payment) {
                    $this->payments->verify($payment, $actor);
                }
                $fund->update(['building_bank_account_id' => $account->id]);

                return $document;
            }, 3);
        } catch (\Throwable $exception) {
            if ($file && ! File::whereKey($file->id)->exists()) {
                Storage::disk($file->disk)->delete($file->path);
            }
            throw $exception;
        }
    }
}
