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
        $count = GuestVisit::query()
            ->whereIn('status', [GuestVisitStatus::Invited->value, GuestVisitStatus::Entered->value])
            ->where(function ($query): void {
                $query->where('expected_exit_at', '<=', now())
                    ->orWhere(function ($legacy): void {
                        $legacy->whereNull('expected_exit_at')->where('created_at', '<=', now()->subDays(3));
                    });
            })
            ->update([
                'status' => GuestVisitStatus::Expired->value,
            ]);

        $this->info(
            sprintf(
                '%d guest visit(s) expired.',
                $count
            )
        );

        return self::SUCCESS;
    }
}
