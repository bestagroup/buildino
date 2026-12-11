<?php

namespace App\Console\Commands;

use App\Models\FacilityReservation;
use App\Services\Facility\ExpireFacilityReservation;
use Illuminate\Console\Command;

class ExpireFacilityReservations extends Command
{
    protected $signature = 'domain:expire-facility-reservations';
    protected $description = 'Expire reservations and preserve an actionable refund for paid, unapproved bookings.';

    public function handle(ExpireFacilityReservation $expiration): int
    {
        FacilityReservation::query()->where(function ($query): void {
            $query->whereIn('status', ['pending', 'payment_pending', 'approved', 'confirmed'])
                ->orWhere(function ($expired): void {
                    $expired->where('status', 'expired')->whereHas('walletPayment')->whereDoesntHave('reservationCancellations');
                });
        })->chunkById(100, function ($rows) use ($expiration): void {
            foreach ($rows as $row) $expiration->execute($row);
        });
        return self::SUCCESS;
    }
}
