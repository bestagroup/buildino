<?php

namespace App\Console\Commands;

use App\Enums\GuestVisitStatus;
use App\Models\GuestVisit;
use Illuminate\Console\Command;

class ExpireGuestVisits extends Command
{
    protected $signature = 'domain:expire-guest-visits';

    protected $description = 'Expire invited guest visits after their expected exit time.';

    public function handle(): int
    {
        $count = 0;
        GuestVisit::query()->whereIn('status', [GuestVisitStatus::Invited->value, GuestVisitStatus::Entered->value])
            ->chunkById(100, function ($visits) use (&$count): void {
                foreach ($visits as $candidate) {
                    $count += \Illuminate\Support\Facades\DB::transaction(function () use ($candidate): int {
                        $visit = GuestVisit::query()->lockForUpdate()->find($candidate->id);
                        if (!$visit || !in_array($visit->status, [GuestVisitStatus::Invited, GuestVisitStatus::Entered], true) || !$visit->hasElapsed()) return 0;
                        // Lifecycle metadata bypasses the immutable-history guard only here.
                        GuestVisit::query()->whereKey($visit->id)->update(['status' => GuestVisitStatus::Expired->value, 'auto_expired_at' => now()]);
                        return 1;
                    }, 3);
                }
            });

        $this->info(
            sprintf(
                '%d guest visit(s) expired.',
                $count
            )
        );

        return self::SUCCESS;
    }
}
