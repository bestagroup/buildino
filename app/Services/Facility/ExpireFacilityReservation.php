<?php

namespace App\Services\Facility;

use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Models\BuildingFacility;
use App\Models\FacilityReservation;
use App\Models\ReservationCancellation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExpireFacilityReservation
{
    public function __construct(private readonly FacilityWalletPaymentService $payments) {}

    public function execute(FacilityReservation $candidate): void
    {
        $cancellation = DB::transaction(function () use ($candidate): ?ReservationCancellation {
            BuildingFacility::query()->whereKey($candidate->building_facility_id)->lockForUpdate()->firstOrFail();
            $reservation = FacilityReservation::query()->with(['buildingFacility.building', 'walletPayment'])->lockForUpdate()->find($candidate->id);
            if (!$reservation) return null;
            $unapproved = in_array($reservation->status, [ReservationStatus::Pending, ReservationStatus::PaymentPending], true);
            $due = $reservation->hasElapsed() || $reservation->paymentDeadline()?->lte(now()) || ($unapproved && $reservation->expires_at?->lte(now()));
            if ($due && $unapproved) {
                $reservation->update(['status' => ReservationStatus::Expired]);
            } elseif ($reservation->hasElapsed() && in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::Confirmed], true)) {
                $reservation->update(['status' => ReservationStatus::Completed]);
            }
            // Include historical expirations, which may have no refund document yet.
            if ($reservation->status !== ReservationStatus::Expired || !$reservation->walletPayment || $reservation->walletPayment->amount <= 0) return null;
            return $reservation->reservationCancellations()->firstOrCreate([], [
                'cancelled_by' => null,
                'reason' => 'انقضای خودکار پیش از تأیید؛ ذی‌نفع کیف پول پرداخت‌کننده و مسئول پیگیری مدیر ساختمان است.',
                'cancellation_fee' => 0,
                'refund_amount' => $reservation->walletPayment->amount,
                'refund_status' => RefundStatus::Pending,
                'cancelled_at' => now(),
            ]);
        }, 3);

        if ($cancellation && $cancellation->refund_status === RefundStatus::Pending) {
            try {
                $this->payments->refund($cancellation);
            } catch (ValidationException) {
                // The committed document retains amount and original payer wallet for retry.
            }
        }
    }
}
