<?php

namespace App\Services\Notifications;

use App\Data\Notifications\SmsTemplateMessage;

use App\Contracts\Notifications\PushSender;
use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\NotificationMessage;
use App\Enums\NotificationChannel;
use App\Enums\NotificationStatus;
use App\Models\NotificationLog;
use App\Models\UserDevice;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserNotificationService
{
    private function canSend(User $user, string $channel): bool
    {
        return match ($channel) {
            NotificationChannel::Database->value => true,

            NotificationChannel::Sms->value =>
            filled($user->mobile),

            NotificationChannel::Email->value =>
            filled($user->email),

            NotificationChannel::Push->value =>
            $user->userDevices()
                ->whereNotNull('push_token')
                ->exists(),

            default => false,
        };
    }
    public function __construct(
        private readonly NotificationPreferenceService $preferences,
        private readonly SmsSender $sms,
        private readonly PushSender $push,
    ) {}

    public function send(
        User $user,
        NotificationMessage $notification,
        string $channel,
        string $idempotencyKey,
    ): ?NotificationLog {

        if (! $user->is_active || $user->is_blocked) {
            return null;
        }
        if (! $this->preferences->enabled($user, $notification->type, $channel)) {
            return null;
        }
        if (! $this->canSend($user, $channel)) {
            return null;
        }

        // Unconfigured Ghasedak purposes are not sent and must not be marked sent.
        if ($channel === 'sms' && in_array(config('notifications.sms_provider'), ['ghasedak', 'melipayamak', 'failover'], true)
            && ! app(SmsTemplateRegistry::class)->available($notification->type)) {
            return null;
        }

        $log = NotificationLog::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->getKey(),
                'notification_type' => $notification->type,
                'channel' => $channel,
                'provider' => $this->providerName($channel),
                'title' => $notification->title,
                'message' => $notification->message,
                'status' => NotificationStatus::Queued,
                'attempts' => 0,
                'response' => ['data' => $notification->data],
            ],
        );

        if (! $log->wasRecentlyCreated) {
            $this->assertIdempotentNotification(
                $log,
                $user,
                $notification,
                $channel
            );
        }

        if (! $log->wasRecentlyCreated && in_array(
            $log->status,
            [NotificationStatus::Sent, NotificationStatus::Delivered],
            true
        )) {
            return $log;
        }

        /*
         * Claim the delivery attempt atomically. A unique idempotency key
         * prevents duplicate rows; this compare-and-set prevents two queue
         * workers from delivering the same row concurrently.
         *
         * Processing rows may be reclaimed only after a bounded stale window
         * so a worker crash does not leave notifications permanently stuck.
         */
        if (! $this->claimForDelivery($log)) {
            return $log->fresh();
        }

        try {
            $response = match ($channel) {
                NotificationChannel::Database->value => ['stored' => true],
                NotificationChannel::Sms->value => $this->sendSms($user, $notification),
                NotificationChannel::Email->value => $this->sendEmail($user, $notification),
                NotificationChannel::Push->value => $this->sendPush($user, $notification),
                default => throw new \InvalidArgumentException("Unsupported channel [$channel]."),
            };

            $safeResponse = $this->redactSensitiveProviderData(
                $response,
                array_values(array_filter([
                    $user->mobile,
                    $user->email,
                ]))
            );

            $log->forceFill([
                'status' => NotificationStatus::Sent,
                'provider' => in_array($response['provider'] ?? null, ['melipayamak', 'ghasedak'], true)
                    ? $response['provider'] : $log->provider,
                'provider_message_id' =>
                    $this->providerMessageId(
                        $safeResponse
                    ),
                'sent_at' => now(),
                'failure_reason' => null,
                'failed_at' => null,
                'response' => array_merge(
                    $log->response ?? [],
                    [
                        'provider_response' =>
                            $safeResponse,
                    ]
                ),
            ])->save();

            return $log->refresh();
        } catch (Throwable $e) {
            report($e);

            $log->forceFill([
                'status' => $e instanceof SmsTransportException && ! $e->safeToFallback
                    ? NotificationStatus::Unknown : NotificationStatus::Failed,
                'failed_at' => now(),
                'failure_reason' => sprintf(
                    'Notification delivery failed [%s].',
                    class_basename($e)
                ),
            ])->save();

            throw $e;
        }
    }

    private function assertIdempotentNotification(
        NotificationLog $log,
        User $user,
        NotificationMessage $notification,
        string $channel
    ): void {
        $storedData = Arr::sortRecursive(
            (array) data_get(
                $log->response,
                'data',
                []
            )
        );

        $requestedData = Arr::sortRecursive(
            $notification->data
        );

        $storedChannel =
            $log->channel instanceof \BackedEnum
                ? $log->channel->value
                : (string) $log->channel;

        if (
            $log->notifiable_type
                !== $user->getMorphClass()
            || (int) $log->notifiable_id
                !== (int) $user->getKey()
            || (string) $log->notification_type
                !== $notification->type
            || $storedChannel !== $channel
            || (string) $log->title
                !== $notification->title
            || (string) $log->message
                !== $notification->message
            || $storedData !== $requestedData
        ) {
            throw ValidationException::withMessages([
                'idempotency_key' =>
                    'The idempotency key has already been used for a different notification operation.',
            ]);
        }
    }

    private function sendSms(User $user, NotificationMessage $notification): array
    {
        if (! $user->mobile) {
            throw new \RuntimeException('User has no mobile number.');
        }

        $message = (app(SmsTemplateRegistry::class)->available($notification->type)
            || app(SmsTemplateRegistry::class)->configured($notification->type))
            ? new SmsTemplateMessage(
                $notification->type, $notification->data['sms_parameters'] ?? []
            )
            : $notification->message;

        return $this->sms->send($user->mobile, $message);
    }

    private function sendEmail(User $user, NotificationMessage $notification): array
    {
        if (! $user->email) {
            throw new \RuntimeException('User has no email address.');
        }

        Mail::raw(
            $notification->message,
            fn ($mail) => $mail->to($user->email)->subject($notification->title),
        );

        return ['accepted' => true, 'recipient' => $user->email];
    }

    private function sendPush(User $user, NotificationMessage $notification): array
    {
        $tokens = $user->userDevices()
            ->whereNotNull('push_token')
            ->pluck('push_token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($tokens === []) {
            throw new \RuntimeException('User has no push token.');
        }

        $response = $this->push->send(
            $tokens,
            $notification->title,
            $notification->message,
            $notification->data,
        );

        $invalidTokens =
            collect(
                $response['invalid_tokens']
                ?? []
            )
                ->filter(
                    fn ($token): bool =>
                        is_string($token)
                        && $token !== ''
                )
                ->unique()
                ->values();

        if ($invalidTokens->isNotEmpty()) {
            UserDevice::query()
                ->whereIn(
                    'push_token',
                    $invalidTokens->all()
                )
                ->update([
                    'push_token' => null,
                ]);
        }

        /*
         * Never persist raw device tokens in notification_logs.
         * FCM sender already exposes token hashes in its diagnostics.
         */
        unset(
            $response['invalid_tokens']
        );

        if (
            array_key_exists(
                'accepted',
                $response
            )
            && ! $response['accepted']
        ) {
            throw new \RuntimeException(
                'Push provider rejected all target devices.'
            );
        }

        return $this->redactPushTokens(
            $response,
            $tokens
        );
    }

    private function claimForDelivery(
        NotificationLog $log
    ): bool {
        $staleBefore = now()->subSeconds(
            max(
                30,
                (int) config(
                    'notifications.processing_stale_seconds',
                    90
                )
            )
        );

        $claimed = NotificationLog::query()
            ->whereKey($log->getKey())
            ->where(function ($query) use ($staleBefore): void {
                $query
                    ->whereIn('status', [
                        NotificationStatus::Queued->value,
                        NotificationStatus::Failed->value,
                    ])
                    ->orWhere(function ($processing) use ($staleBefore): void {
                        $processing
                            ->where(
                                'status',
                                NotificationStatus::Processing->value
                            )
                            ->where(function ($stale) use ($staleBefore): void {
                                $stale
                                    ->whereNull('last_attempt_at')
                                    ->orWhere(
                                        'last_attempt_at',
                                        '<=',
                                        $staleBefore
                                    );
                            });
                    });
            })
            ->increment(
                'attempts',
                1,
                [
                    'status' =>
                        NotificationStatus::Processing->value,
                    'last_attempt_at' => now(),
                    'updated_at' => now(),
                ]
            );

        return $claimed === 1;
    }

    private function redactPushTokens(
        mixed $value,
        array $tokens
    ): mixed {
        if (is_array($value)) {
            return collect($value)
                ->map(
                    fn ($item) =>
                        $this->redactPushTokens(
                            $item,
                            $tokens
                        )
                )
                ->all();
        }

        if (! is_string($value) || $value === '') {
            return $value;
        }

        $redacted = $value;

        foreach ($tokens as $token) {
            if (! is_string($token) || $token === '') {
                continue;
            }

            $redacted = str_replace(
                $token,
                '[REDACTED_DEVICE_TOKEN]',
                $redacted
            );
        }

        return $redacted;
    }


    private function redactSensitiveProviderData(
        mixed $value,
        array $secrets
    ): mixed {
        if (is_array($value)) {
            return collect($value)
                ->map(
                    fn ($item) =>
                        $this->redactSensitiveProviderData(
                            $item,
                            $secrets
                        )
                )
                ->all();
        }

        if (! is_string($value) || $value === '') {
            return $value;
        }

        $redacted = $value;

        foreach ($secrets as $secret) {
            if (! is_string($secret) || $secret === '') {
                continue;
            }

            $redacted = str_replace(
                $secret,
                '[REDACTED]',
                $redacted
            );
        }

        return $redacted;
    }

    private function providerMessageId(
        array $response
    ): ?string {
        foreach (
            [
                'provider_message_id',
                'message_id',
                'id',
                'name',
            ]
            as $key
        ) {
            $value =
                data_get(
                    $response,
                    $key
                );

            if (
                is_scalar($value)
                && trim(
                    (string) $value
                ) !== ''
            ) {
                return mb_substr(
                    trim(
                        (string) $value
                    ),
                    0,
                    255
                );
            }
        }

        return null;
    }

    private function providerName(string $channel): string
    {
        return match ($channel) {
            NotificationChannel::Database->value => 'database',
            NotificationChannel::Email->value => 'laravel-mail',
            NotificationChannel::Sms->value => config('notifications.sms_provider', 'log'),
            NotificationChannel::Push->value => config('notifications.push_provider', 'log'),
            default => 'unknown',
        };
    }
}
