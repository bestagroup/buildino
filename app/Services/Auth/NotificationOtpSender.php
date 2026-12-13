<?php

namespace App\Services\Auth;

use App\Contracts\Auth\OtpSender;
use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\SmsTemplateMessage;
use App\Services\Notifications\LogSmsSender;
use App\Services\Notifications\SmsTransportException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class NotificationOtpSender implements OtpSender
{
    public function __construct(
        private readonly SmsSender $sms
    ) {}

    public function send(
        string $identifier,
        string $channel,
        string $code
    ): void {
        $message = sprintf(
            'کد تأیید Buildino: %s',
            $code
        );

        if ($channel === 'sms') {
            if ($this->sms instanceof LogSmsSender && ! app()->environment('testing')
                && ! (app()->environment('local') && config('auth_otp.log_codes'))) {
                throw new SmsTransportException(true, 'OTP delivery requires a live SMS provider.');
            }

            try {
                $result = $this->sms->send(
                    $identifier,
                    new SmsTemplateMessage('auth.otp', ['param1' => $code])
                );
            } catch (SmsTransportException $exception) {
                throw $exception;
            } catch (HttpClientException|\RuntimeException|\InvalidArgumentException $exception) {
                throw new SmsTransportException(false, 'OTP SMS submission failed: '.$exception::class);
            }

            if (($result['accepted'] ?? false) !== true) {
                throw new SmsTransportException(false, 'OTP submission was not confirmed.');
            }

            if (isset($result['provider']) && $result['provider'] !== 'log') {
                Log::info('OTP SMS accepted', [
                    'provider' => $result['provider'],
                    'recipient_suffix' => substr($identifier, -4),
                ]);
            }

            app(LogOtpSender::class)->send($identifier, $channel, $code);

            return;
        }

        Mail::raw(
            $message,
            fn ($mail) => $mail
                ->to($identifier)
                ->subject('کد تأیید Buildino')
        );

        app(LogOtpSender::class)->send($identifier, $channel, $code);
    }
}
