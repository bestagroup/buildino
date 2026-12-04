<?php

namespace App\Services\System;

use App\Models\NotificationLog;
use App\Models\SystemRelease;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SystemReleaseService
{
    private const COMMANDS = [
        'optimize:clear', 'event:clear', 'migrate', 'optimize',
        'config:cache', 'route:cache', 'view:cache', 'event:cache', 'queue:restart',
    ];

    public function create(User $actor, string $version, string $changes): SystemRelease
    {
        // Serialize admission through a stable row; never use cache locks cleared by Artisan.
        return DB::transaction(function () use ($actor, $version, $changes) {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (SystemRelease::whereNotNull('active_key')->exists()) {
                throw ValidationException::withMessages(['release' => 'یک به‌روزرسانی ناتمام وجود دارد؛ ابتدا نتیجه آن را بررسی کنید.']);
            }
            if (SystemRelease::where('version', $version)->exists()) {
                throw ValidationException::withMessages(['version' => 'این نسخه قبلاً ثبت شده است.']);
            }
            return SystemRelease::create([
                'version' => $version, 'changes' => $changes, 'created_by' => $actor->id,
                'status' => 'pending', 'active_key' => 'system',
                'steps' => array_map(fn ($command) => ['command' => $command, 'status' => 'pending', 'output' => ''], self::COMMANDS),
            ]);
        });
    }

    public function step(SystemRelease $release, int $index): SystemRelease
    {
        $execute = DB::transaction(function () use ($release, $index): bool {
            $release = SystemRelease::whereKey($release->id)->lockForUpdate()->firstOrFail();
            $steps = $release->steps;
            abort_unless(isset($steps[$index]), 422);
            if ($steps[$index]['status'] === 'succeeded') {
                return false; // Repeated POST after a lost response must not rerun commands.
            }
            abort_unless(in_array($release->status, ['pending', 'running'], true), 409);
            abort_unless($steps[$index]['status'] === 'pending', 409, 'این مرحله در حال اجرا یا نیازمند بررسی است.');
            foreach (array_slice($steps, 0, $index) as $previous) {
                abort_unless($previous['status'] === 'succeeded', 409);
            }
            $steps[$index]['status'] = 'running';
            $steps[$index]['started_at'] = now()->toIso8601String();
            $release->update(['status' => 'running', 'steps' => $steps]);
            return true;
        });
        if (! $execute) {
            return $release->fresh();
        }
        $command = self::COMMANDS[$index];
        $active = true;
        $nestedFailure = false;
        Event::listen(CommandFinished::class, function (CommandFinished $event) use (&$active, &$nestedFailure): void {
            if ($active && $event->exitCode !== 0) {
                $nestedFailure = true;
            }
        });
        try {
            $code = Artisan::call($command, $command === 'migrate' ? ['--force' => true, '--no-interaction' => true] : ['--no-interaction' => true]);
            if ($nestedFailure) {
                $code = 1;
            }
            // Do not persist raw console output: exceptions may contain DB credentials/SQL data.
            $output = $code === 0 ? 'دستور با کد خروج صفر تکمیل شد.' : 'دستور ناموفق بود؛ لاگ سرور را بررسی کنید.';
        } catch (Throwable $exception) {
            $code = 1;
            $output = 'اجرای دستور با خطا متوقف شد ('.class_basename($exception).').';
        } finally {
            $active = false;
        }
        return DB::transaction(function () use ($release, $index, $code, $output): SystemRelease {
            $release = SystemRelease::whereKey($release->id)->lockForUpdate()->firstOrFail();
            $steps = $release->steps;
            $steps[$index] = [...$steps[$index], 'status' => $code === 0 ? 'succeeded' : 'failed', 'exit_code' => $code, 'output' => $output, 'finished_at' => now()->toIso8601String()];
            $release->steps = $steps;
            if ($code !== 0) {
                $release->status = 'failed';
                $release->active_key = null;
            } elseif ($index === count(self::COMMANDS) - 1) {
                $this->notifyManagers($release);
                $release->status = 'succeeded';
                $release->active_key = null;
                $release->completed_at = now();
            }
            $release->save();
            return $release;
        });
    }

    private function notifyManagers(SystemRelease $release): void
    {
        User::where('is_active', true)->where('is_blocked', false)
            ->whereHas('userRoleAssignments', fn ($query) => $query->active()
                ->whereHas('role', fn ($role) => $role->where('name', 'building_manager')))
            ->chunkById(200, function ($users) use ($release): void {
                foreach ($users as $user) {
                    NotificationLog::firstOrCreate(['idempotency_key' => 'system-release:'.$release->id.':'.$user->id], [
                        'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                        'notification_type' => 'system.release', 'channel' => 'database', 'provider' => 'database',
                        'title' => 'به‌روزرسانی سامانه؛ نسخه '.$release->version, 'message' => $release->changes,
                        'status' => 'sent', 'sent_at' => now(),
                        'response' => ['data' => ['url' => route('management.releases.notes', $release, false)]],
                    ]);
                }
            });
    }
}
