<?php

namespace App\Jobs\Notifications;

use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\SmsTemplateMessage;
use App\Models\ChargeSmsNotice;
use App\Services\Notifications\SmsTransportException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendChargeSmsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;
    public int $timeout = 60;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $noticeId)
    {
        $this->onQueue(config('notifications.queue', 'notifications'));
    }

    public function backoff(): array
    {
        return [60, 120, 300, 600];
    }

    public function handle(SmsSender $sender): void
    {
        $notice = ChargeSmsNotice::find($this->noticeId);
        if (! $notice || $notice->status !== 'queued') {
            return;
        }
        if ($notice->created_at->lt(now()->subDay())) {
            ChargeSmsNotice::whereKey($notice->id)->where('status', 'queued')->update(['status' => 'expired']);
            return;
        }
        // A durable compare-and-set claim prevents duplicate workers from sending twice.
        if (! ChargeSmsNotice::whereKey($notice->id)->where('status', 'queued')->update(['status' => 'processing'])) {
            return;
        }
        try {
            $result = $sender->send($notice->mobile, new SmsTemplateMessage('charge.notice', $notice->parameters));
            if (($result['accepted'] ?? false) !== true) {
                throw new SmsTransportException(false, 'SMS acceptance not confirmed.');
            }
            $notice->update(['status' => 'accepted', 'template' => $result['provider_template'] ?? $notice->template, 'provider_message_id' => $result['provider_message_id'] ?? null, 'sent_at' => now()]);
        } catch (Throwable $exception) {
            $safe = $exception instanceof SmsTransportException && $exception->safeToFallback;
            $notice->update(['status' => $safe ? 'queued' : 'unknown']);
            Log::warning('Charge SMS delivery interrupted', ['notice_id' => $notice->id, 'safe_to_retry' => $safe]);
            if ($safe) {
                throw $exception;
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        ChargeSmsNotice::whereKey($this->noticeId)->where('status', 'queued')->update(['status' => 'failed']);
        ChargeSmsNotice::whereKey($this->noticeId)->where('status', 'processing')->update(['status' => 'unknown']);
    }
}
