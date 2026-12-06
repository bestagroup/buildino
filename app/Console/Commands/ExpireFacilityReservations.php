<?php

namespace App\Console\Commands;

use App\Models\FacilityReservation;
use Illuminate\Console\Command;

class ExpireFacilityReservations extends Command
{
    protected $signature = 'domain:expire-facility-reservations';
    protected $description = 'Expire temporary facility reservations after their expiration time.';

    public function handle(): int
    {
        FacilityReservation::query()
            ->whereIn('status', ['pending', 'payment_pending'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);

        FacilityReservation::query()->with('buildingFacility.building')
            ->whereIn('status', ['pending', 'payment_pending', 'approved', 'confirmed'])
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    if ($row->hasElapsed()) {
                        FacilityReservation::whereKey($row->id)->where('status', $row->status->value)
                            ->whereDate('reservation_date', $row->reservation_date->toDateString())
                            ->where('end_time', $row->end_time)
                            ->update(['status' => in_array($row->status->value, ['approved', 'confirmed'], true) ? 'completed' : 'expired']);
                    }
                }
            });

        return self::SUCCESS;
    }
}
