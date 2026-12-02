<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\SmsTemplateMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

final class FailoverSmsSender implements SmsSender
{
    public function __construct(
        private readonly MelipayamakSmsSender $primary,
        private readonly GhasedakSmsSender $fallback,
    ) {}

    public function send(string $mobile, string|SmsTemplateMessage $message): array
    {
        if ($message instanceof SmsTemplateMessage) {
            app(SmsTemplateRegistry::class)->validate($message);
        }
        $usePrimary = ! Cache::has('sms:melipayamak:open');
        if ($usePrimary) {
            // Serialize admission only; never hold a cache lock during the HTTP request.
            $usePrimary = Cache::lock('sms:melipayamak:admission', 5)->block(2, function (): bool {
                $limit = max(1, (int) config('notifications.failover.primary_per_minute', 60));
                if (RateLimiter::tooManyAttempts('sms:melipayamak:rate', $limit)) {
                    return false;
                }
                RateLimiter::hit('sms:melipayamak:rate', 60);
                return true;
            });
        }
        if ($usePrimary) {
            try {
                return $this->primary->send($mobile, $message);
            } catch (SmsTransportException $exception) {
                Cache::put('sms:melipayamak:open', true, max(1, (int) config('notifications.failover.cooldown_seconds', 60)));
                Log::warning('SMS primary circuit opened', ['provider' => 'melipayamak', 'safe_to_fallback' => $exception->safeToFallback]);
                if (! $exception->safeToFallback && ! config('notifications.failover.on_ambiguous', false)) {
                    throw $exception;
                }
            }
        }
        // Reserve fallback capacity as well, so switching does not overload the backup.
        $admitted = Cache::lock('sms:ghasedak:admission', 5)->block(2, function (): bool {
            $limit = max(1, (int) config('notifications.failover.fallback_per_minute', 60));
            if (RateLimiter::tooManyAttempts('sms:ghasedak:rate', $limit)) {
                return false;
            }
            RateLimiter::hit('sms:ghasedak:rate', 60);
            return true;
        });
        if (! $admitted) {
            throw new SmsTransportException(true, 'SMS providers are temporarily rate limited.');
        }
        try {
            return $this->fallback->send($mobile, $message) + ['provider' => 'ghasedak', 'provider_template' => $message instanceof SmsTemplateMessage
                ? config('notifications.sms_templates.'.$message->purpose.'.template') : null];
        } catch (\Throwable) {
            throw new SmsTransportException(false, 'Fallback SMS delivery was not confirmed; review provider records.');
        }
    }
}
