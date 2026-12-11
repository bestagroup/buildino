<?php
namespace App\Services\Announcements;

use App\Models\Announcement;
use App\Models\Unit;
use App\Models\User;
use App\Data\Notifications\NotificationMessage;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublishAnnouncement
{
    public function execute(Announcement $notice, ?int $blockId): void
    {
        DB::transaction(function () use ($notice, $blockId): void {
            $notice = Announcement::query()->lockForUpdate()->findOrFail($notice->id);
            if (!$notice->building_id || !$notice->is_active || $notice->starts_at?->isFuture() || $notice->expires_at?->isPast()) {
                throw ValidationException::withMessages(['announcement' => ['اطلاعیه باید فعال و در بازه انتشار و متعلق به یک ساختمان باشد.']]);
            }
            if (DB::table('announcement_deliveries')->where('announcement_id', $notice->id)->exists()) return;
            if ($blockId && !\App\Models\Block::whereKey($blockId)->where('building_id', $notice->building_id)->exists()) abort(403);
            $units = Unit::query()->whereHas('floor.block', fn ($q) => $q->where('building_id', $notice->building_id)->when($blockId, fn ($q) => $q->whereKey($blockId)))->get();
            foreach ($units as $unit) {
                $current = fn ($q) => $q->where('unit_id', $unit->id)->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhereDate('starts_at', '<=', today()))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhereDate('ends_at', '>=', today()));
                $ids = $current(\App\Models\UnitOwnership::query())->pluck('user_id')
                    ->merge($current(\App\Models\UnitOccupancy::query())->pluck('user_id'))->unique();
                $users = User::whereIn('id', $ids)->where('is_active', true)->where('is_blocked', false)->get();
                if ($users->isEmpty()) DB::table('announcement_deliveries')->insert(['announcement_id'=>$notice->id,'unit_id'=>$unit->id,'created_at'=>now(),'updated_at'=>now()]);
                foreach ($users as $user) {
                    $log = app(UserNotificationService::class)->send($user, new NotificationMessage('announcement.published', $notice->title, $notice->content,
                        ['announcement_id' => $notice->id, 'unit_id' => $unit->id]), 'database', "announcement:{$notice->id}:unit:{$unit->id}:user:{$user->id}");
                    DB::table('announcement_deliveries')->insert(['announcement_id'=>$notice->id,'unit_id'=>$unit->id,'user_id'=>$user->id,'notification_log_id'=>$log?->id,'created_at'=>now(),'updated_at'=>now()]);
                }
            }
            $notice->update(['published_at' => now()]);
        }, 3);
    }
}
