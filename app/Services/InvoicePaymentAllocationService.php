<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Unit;
use App\Models\UnitInvoice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Reserves a single payment against one unit's selected invoice(s). */
final class InvoicePaymentAllocationService
{
    public function create(Collection $selection, User $payer, PaymentMethod $method, string $key, string $description, ?int $amount = null): Payment
    {
        if ($selection->isEmpty()) {
            throw ValidationException::withMessages(['settlement_target' => 'صورتحساب قابل پرداختی برای انتخاب شما وجود ندارد.']);
        }

        return DB::transaction(function () use ($selection, $payer, $method, $key, $description, $amount) {
            $anchor = $selection->first();
            Unit::whereKey($anchor->unit_id)->lockForUpdate()->firstOrFail();
            $invoices = UnitInvoice::whereKey($selection->modelKeys())->orderBy('id')->lockForUpdate()->get();
            foreach ($invoices as $invoice) {
                if ((int) $invoice->unit_id !== (int) $anchor->unit_id || (int) $invoice->building_id !== (int) $anchor->building_id || $invoice->start_charge_period_id !== null) {
                    throw ValidationException::withMessages(['settlement_target' => 'صورتحساب‌ها باید متعلق به همین واحد و ساختمان باشند.']);
                }
            }
            $existing = Payment::where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                $ids = $existing->paymentAllocations()->pluck('payable_id');
                if ((int) $existing->building_id !== (int) $anchor->building_id || (int) $existing->payer_user_id !== (int) $payer->id
                    || $existing->method !== $method || $existing->description !== $description
                    || ($amount !== null && $existing->amount !== $amount) || $ids->isEmpty() || $ids->diff($invoices->modelKeys())->isNotEmpty()) {
                    throw ValidationException::withMessages(['idempotency_key' => 'این شناسه برای پرداخت دیگری ثبت شده است.']);
                }

                return $existing;
            }
            $payable = $invoices->filter(fn ($invoice) => $invoice->outstanding_amount > 0);
            foreach ($payable as $invoice) {
                if (! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::Partial, InvoiceStatus::Overdue], true)) {
                    throw ValidationException::withMessages(['settlement_target' => 'صورتحساب انتخاب‌شده قابل پرداخت نیست.']);
                }
            }
            $pendingIds = PaymentAllocation::query()->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->whereIn('payment_allocations.payable_type', array_unique([(new UnitInvoice)->getMorphClass(), UnitInvoice::class]))
                ->whereIn('payment_allocations.payable_id', $invoices->modelKeys())
                ->whereIn('payments.status', [PaymentStatus::Pending->value, PaymentStatus::Processing->value])
                ->distinct()->pluck('payment_allocations.payment_id');
            if ($pendingIds->isNotEmpty()) {
                // A reload resumes the same gateway request rather than reserving the debt twice.
                $pending = $pendingIds->count() === 1 ? Payment::find($pendingIds->first()) : null;
                $allocations = $pending?->paymentAllocations()->get();
                if ($method === PaymentMethod::Online && $amount === null && $pending?->method === $method
                    && (int) $pending->payer_user_id === (int) $payer->id && $pending->description === $description
                    && $pending->amount === (int) $payable->sum('outstanding_amount')
                    && $allocations->count() === $payable->count()
                    && $allocations->every(fn ($a) => (int) $payable->firstWhere('id', $a->payable_id)?->outstanding_amount === (int) $a->amount)) {
                    return $pending;
                }
                throw ValidationException::withMessages(['settlement_target' => 'صورتحساب پرداخت در انتظار تأیید دارد؛ ابتدا وضعیت آن مشخص شود.']);
            }
            $amount ??= (int) $payable->sum('outstanding_amount');
            if ($amount <= 0 || $amount > (int) $payable->sum('outstanding_amount')) {
                throw ValidationException::withMessages(['amount' => 'مبلغ باید مثبت و حداکثر برابر مانده بدهی انتخاب‌شده باشد.']);
            }
            $payment = Payment::create([
                'uuid' => (string) Str::uuid(), 'building_id' => $anchor->building_id, 'payer_user_id' => $payer->id,
                'payment_number' => 'PAY-'.Str::uuid(), 'idempotency_key' => $key,
                'amount' => $amount, 'currency' => $anchor->building->currency ?: 'IRR',
                'method' => $method, 'status' => PaymentStatus::Pending, 'description' => $description,
            ]);
            $remaining = $amount;
            foreach ($payable as $invoice) {
                $applied = min($remaining, (int) $invoice->outstanding_amount);
                if ($applied === 0) {
                    break;
                }
                $payment->paymentAllocations()->create(['payable_type' => $invoice->getMorphClass(), 'payable_id' => $invoice->id, 'amount' => $applied]);
                $remaining -= $applied;
            }

            return $payment;
        }, 3);
    }
}
