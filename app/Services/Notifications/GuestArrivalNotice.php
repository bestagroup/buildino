<?php
namespace App\Services\Notifications;

use App\Data\Notifications\NotificationMessage;
use App\Models\GuestVisit;
use App\Models\User;
use App\Support\Authorization\PermissionChecker;

final class GuestArrivalNotice
{
    public function send(GuestVisit $visit): void
    {
        $visit->loadMissing('unit.floor.block.building');
        $building = $visit->unit->floor->block->building;
        User::query()->where('is_active', true)->whereHas('userRoleAssignments.role.permissions', fn ($q) => $q->whereIn('name', ['guest-visits.view', 'guest-visits.update']))
            ->chunkById(100, function ($users) use ($building, $visit): void {
                foreach ($users as $user) {
                    $permissions = app(PermissionChecker::class);
                    if (!$permissions->allows($user, 'guest-visits.view', $building) && !$permissions->allows($user, 'guest-visits.update', $building)) continue;
                    app(UserNotificationService::class)->send($user, new NotificationMessage(
                        'guest.registered', 'اطلاع از مراجعه مهمان', "واحد {$visit->unit->unit_number} مهمان دارد؛ هماهنگی ورود انجام شود.", ['guest_visit_id' => $visit->id]
                    ), 'database', "guest:{$visit->id}:registered:{$user->id}");
                }
            });
    }
}
