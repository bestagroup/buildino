<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\SmsTemplateMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class MelipayamakSmsSender implements SmsSender
{
    public function send(string $mobile, string|SmsTemplateMessage $message): array
    {
        if (! $message instanceof SmsTemplateMessage) {
            throw new InvalidArgumentException('Melipayamak requires an explicit template message.');
        }
        $registry = app(SmsTemplateRegistry::class);
        $registry->validate($message);
        $bodyId = config('notifications.melipayamak.templates.'.$message->purpose);
        $username = (string) config('notifications.melipayamak.username');
        $password = (string) config('notifications.melipayamak.password');
        if (! ctype_digit((string) $bodyId) || (int) $bodyId < 1 || $username === '' || $password === '') {
            throw new SmsTransportException(true, 'Melipayamak credentials or bodyId are not configured.');
        }
        $parameters = [];
        foreach (config('notifications.sms_templates.'.$message->purpose.'.parameters') as $key) {
            $value = $message->parameters[$key];
            if (str_contains($value, ';')) {
                throw new InvalidArgumentException('SMS template parameters cannot contain the provider delimiter.');
            }
            $parameters[] = $value;
        }
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(3)
                ->timeout(10)->withoutRedirecting()
                ->post('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber', [
                    'username' => $username, 'password' => $password,
                    'to' => $mobile, 'bodyId' => (int) $bodyId,
                    'text' => implode(';', $parameters),
                ]);
        } catch (ConnectionException $exception) {
            // A read timeout can occur AFTER acceptance. Do not send again automatically.
            $previous = $exception->getPrevious();
            $errno = $previous instanceof \GuzzleHttp\Exception\ConnectException
                ? ($previous->getHandlerContext()['errno'] ?? null) : null;
            throw new SmsTransportException(in_array($errno, [5, 6, 7], true), 'Melipayamak connection failed; delivery may be unknown.');
        }
        $body = $response->json();
        $value = is_array($body) ? ($body['Value'] ?? null) : null;
        $status = is_array($body) ? ($body['RetStatus'] ?? null) : null;
        $value = is_int($value) || is_string($value) ? $value : null;
        $status = is_int($status) || is_string($status) ? $status : null;
        if ($response->successful() && (string) $status === '1'
            && preg_match('/^[0-9]+$/D', (string) $value) && (int) $value > 100) {
            return ['accepted' => true, 'provider' => 'melipayamak', 'provider_template' => (string) $bodyId, 'provider_message_id' => (string) $value];
        }
        // Explicit rejection/rate limit is safe to route elsewhere; malformed/5xx is ambiguous.
        $rejected = in_array($response->status(), [401, 403, 429], true) || ($response->successful()
            && is_numeric($status) && ((string) $status !== '1'
                || (is_numeric($value) && (int) $value <= 100)));
        Log::warning('Melipayamak SMS request failed', [
            'purpose' => $message->purpose,
            'http_status' => $response->status(),
            'provider_status' => preg_match('/^-?\d{1,3}$/D', (string) $status) ? $status : null,
            'safe_to_fallback' => $rejected,
        ]);
        throw new SmsTransportException($rejected, $rejected
            ? 'Melipayamak rejected the SMS request.' : 'Melipayamak returned an ambiguous response.');
    }
}
