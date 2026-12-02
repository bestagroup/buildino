<?php

namespace Tests\Unit\Notifications;

use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\NotificationMessage;
use App\Data\Notifications\SmsTemplateMessage;
use App\Models\User;
use App\Services\Auth\NotificationOtpSender;
use App\Services\Notifications\GhasedakSmsSender;
use App\Services\Notifications\LogSmsSender;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SmsTemplateContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['notifications.sms_provider' => 'ghasedak', 'notifications.ghasedak.api_key' => 'test-key', 'notifications.sms_templates.unit.invitation.template' => 'BuildinoInvitation']);
        $this->app->instance(SmsSender::class, new GhasedakSmsSender);
        Http::preventStrayRequests();
    }

    public function test_charge_notice_uses_the_same_verify_transport(): void
    {
        config(['notifications.sms_templates.charge.notice.template' => 'buildinodebit']);
        Http::fake(['*' => Http::response(['result' => 'success', 'messageids' => [789]])]);
        app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('charge.notice', [
            'param1' => 'محمد رضایی', 'param2' => 'مهر ۱۴۰۵', 'param3' => '3,000 ریال',
        ]));
        Http::assertSent(fn ($request) => $request->data() === [
            'type' => 1, 'receptor' => '09121111111', 'template' => 'buildinodebit',
            'param1' => 'محمد رضایی', 'param2' => 'مهر ۱۴۰۵', 'param3' => '3,000 ریال',
        ] && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
        Http::assertSentCount(1);
    }

    public function test_login_sends_only_the_explicit_otp_and_preserves_leading_zeroes(): void
    {
        Http::fake(['*' => Http::response(['result' => 'success', 'messageids' => [123]], 200)]);
        app(NotificationOtpSender::class)->send('09121111111', 'sms', '001234');
        Http::assertSent(fn ($request) => $request->data() === [
            'type' => 1, 'receptor' => '09121111111', 'template' => 'buildinoverify', 'param1' => '001234',
        ]);
        Http::assertSentCount(1);
    }

    public function test_invitation_sends_all_three_parameters_without_extracting_numbers(): void
    {
        Http::fake(['*' => Http::response(['result' => ['code' => 200], 'items' => [456]], 200)]);
        $result = app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('unit.invitation', [
            'param1' => '00123456', 'param2' => 'محمد رضایی', 'param3' => 'ساختمان ۱۴۰۵، واحد ۱۰۱',
        ]));
        $this->assertSame(456, $result['provider_message_id']);
        Http::assertSent(fn ($request) => $request->data() === [
            'type' => 1, 'receptor' => '09121111111', 'template' => 'BuildinoInvitation',
            'param1' => '00123456', 'param2' => 'محمد رضایی', 'param3' => 'ساختمان ۱۴۰۵، واحد ۱۰۱',
        ]);
    }

    public function test_login_and_invitation_use_identical_http_transport(): void
    {
        Http::fake(['*' => Http::response(['result' => 'success'])]);
        app(NotificationOtpSender::class)->send('09121111111', 'sms', '001234');
        app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('unit.invitation', [
            'param1' => '00123456', 'param2' => 'محمد رضایی', 'param3' => 'نیلوفر 46، واحد 12',
        ]));
        $requests = Http::recorded()->pluck(0);
        $this->assertCount(2, $requests);
        foreach ($requests as $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(config('notifications.ghasedak.endpoint'), $request->url());
            $this->assertTrue($request->hasHeader('apikey', 'test-key'));
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
            parse_str($request->body(), $decoded);
            $this->assertEquals($request->data(), $decoded);
        }
    }

    public function test_known_provider_message_is_classified_without_exposing_values(): void
    {
        Http::fake(['*' => Http::response(['result' => 'error', 'message' => 'invalid parameter'])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('detail=invalid_parameter');
        app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('unit.invitation', [
            'param1' => '00123456', 'param2' => 'محمد رضایی', 'param3' => 'نیلوفر، واحد 12',
        ]));
    }

    public static function invalidMessages(): array
    {
        return [
            'raw text' => ['code 123456', null],
            'unknown purpose' => ['invoice.issued', ['param1' => '1234']],
            'missing name and unit' => ['unit.invitation', ['param1' => '12345678']],
            'extra login parameter' => ['auth.otp', ['param1' => '123456', 'param2' => 'name']],
            'empty parameter' => ['auth.otp', ['param1' => '']],
            'unsupported parameter' => ['auth.otp', ['param4' => '123456']],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_messages_never_reach_gateway(string $purpose, ?array $parameters): void
    {
        Http::fake();
        try {
            app(SmsSender::class)->send('09121111111', $parameters === null ? $purpose : new SmsTemplateMessage($purpose, $parameters));
            $this->fail('Invalid message was accepted.');
        } catch (\InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_provider_error_with_http_success_is_not_reported_as_sent(): void
    {
        Http::fake(['*' => Http::response(['result' => ['code' => 400, 'message' => 'private provider detail']], 200)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP=200; code=400; reason=provider_rejection');
        app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('auth.otp', ['param1' => '123456']));
    }

    public static function flatResponses(): array
    {
        return [
            'success without numeric status' => [['result' => 'success', 'messageids' => ['12345']], true],
            'success with status' => [['result' => 'success', 'status' => 200, 'messageids' => ['12345']], true],
            'live unauthenticated response' => [['result' => 'error', 'message' => 'invalid parameter'], false],
            'error with HTTP-like success status' => [['result' => 'error', 'status' => 200, 'message' => 'invalid template'], false],
            'conflicting status' => [['result' => 'success', 'status' => 9], false],
            'malformed status' => [['result' => 'success', 'status' => '200invalid'], false],
            'unknown result' => [['result' => 'unknown'], false],
        ];
    }

    #[DataProvider('flatResponses')]
    public function test_flat_gateway_contract(array $body, bool $accepted): void
    {
        Http::fake(['*' => Http::response($body, 200)]);
        if (! $accepted) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Ghasedak SMS failed');
        }
        $response = app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('auth.otp', ['param1' => '001234']));
        $this->assertTrue($response['accepted']);
        $this->assertSame('12345', $response['provider_message_id']);
        Http::assertSentCount(1);
    }

    public static function diagnosticResponses(): array
    {
        return [
            'flat template error' => [['result' => 'error', 'status' => 400, 'message' => 'template invalid; receptor 09121111111; param1 123456; apikey test-key'], 200, 'code=400; reason=provider_rejection; fields=template,apikey,receptor,param1'],
            'template error' => [['result' => ['code' => 400, 'message' => 'template invalid; receptor 09121111111; param1 123456; apikey test-key']], 200, 'code=400; reason=provider_rejection; fields=template,apikey,receptor,param1'],
            'HTTP rejection' => [['result' => ['code' => 401, 'message' => 'apikey test-key invalid']], 401, 'HTTP=401; code=401'],
            'HTML response' => ['<html>test-key 09121111111 123456</html>', 200, 'reason=non_json_response'],
            'unknown schema' => [['status' => 200, 'message' => '123456'], 200, 'code=missing; reason=unexpected_response_schema'],
            'malformed success code' => [['result' => ['code' => '200invalid']], 200, 'code=invalid; reason=unexpected_response_schema'],
        ];
    }

    #[DataProvider('diagnosticResponses')]
    public function test_diagnostics_are_actionable_without_exposing_secrets(array|string $body, int $httpStatus, string $expected): void
    {
        Log::spy();
        Http::fake(['*' => Http::response($body, $httpStatus)]);
        try {
            app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('auth.otp', ['param1' => '123456']));
            $this->fail('Rejected response was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
            foreach (['09121111111', '123456', 'test-key'] as $secret) {
                $this->assertStringNotContainsString($secret, $exception->getMessage());
            }
        }
        Log::shouldHaveReceived('warning')->once()->with('Ghasedak SMS request failed', \Mockery::on(function (array $context): bool {
            $encoded = json_encode($context);

            return ! str_contains($encoded, '09121111111') && ! str_contains($encoded, '123456') && ! str_contains($encoded, 'test-key');
        }));
        Http::assertSentCount(1);
    }

    public function test_unconfigured_notification_is_skipped_without_a_sent_log_and_database_channel_still_works(): void
    {
        Http::fake();
        $user = User::factory()->create(['mobile' => '09121111111', 'is_active' => true, 'is_blocked' => false]);
        $message = new NotificationMessage('invoice.issued', 'صورتحساب', 'مبلغ 123456');
        $service = app(UserNotificationService::class);
        $this->assertNull($service->send($user, $message, 'sms', 'unconfigured-sms'));
        $this->assertDatabaseMissing('notification_logs', ['idempotency_key' => 'unconfigured-sms']);
        $this->assertNotNull($service->send($user, $message, 'database', 'unconfigured-database'));
        Http::assertNothingSent();
    }

    public function test_future_notification_requires_configured_template_and_explicit_parameters(): void
    {
        config(['notifications.sms_templates.invoice.issued' => ['template' => 'future-template', 'parameters' => ['param1', 'param2']]]);
        Http::fake(['*' => Http::response(['result' => ['code' => 200], 'items' => [789]], 200)]);
        $user = User::factory()->create(['mobile' => '09121111111', 'is_active' => true, 'is_blocked' => false]);
        $message = new NotificationMessage('invoice.issued', 'صورتحساب', 'متن اعلان', ['sms_parameters' => ['param1' => 'INV-1234', 'param2' => '250000']]);
        app(UserNotificationService::class)->send($user, $message, 'sms', 'future-sms');
        Http::assertSent(fn ($request) => $request['template'] === 'future-template' && $request['param1'] === 'INV-1234' && $request['param2'] === '250000');
    }

    public function test_uncertain_sms_is_not_replayed_for_the_same_notification(): void
    {
        $this->mock(SmsSender::class, fn ($mock) => $mock->shouldReceive('send')->once()
            ->andThrow(new \App\Services\Notifications\SmsTransportException(false, 'Unknown outcome')));
        $user = User::factory()->create(['mobile' => '09121111111', 'is_active' => true, 'is_blocked' => false]);
        $message = new NotificationMessage('auth.otp', 'OTP', 'Verification', ['sms_parameters' => ['param1' => '001234']]);
        $service = app(UserNotificationService::class);
        try { $service->send($user, $message, 'sms', 'uncertain-sms'); $this->fail('Expected uncertain outcome'); }
        catch (\App\Services\Notifications\SmsTransportException) {}
        $this->assertDatabaseHas('notification_logs', ['idempotency_key' => 'uncertain-sms', 'status' => 'unknown']);
        $log = $service->send($user, $message, 'sms', 'uncertain-sms');
        $this->assertSame(\App\Enums\NotificationStatus::Unknown, $log->status);
    }

    public function test_log_provider_does_not_record_codes_or_personal_parameters(): void
    {
        Log::spy();
        (new LogSmsSender)->send('09121111111', new SmsTemplateMessage('unit.invitation', [
            'param1' => '12345678', 'param2' => 'نام خصوصی', 'param3' => 'ساختمان خصوصی',
        ]));
        Log::shouldHaveReceived('info')->once()->with('SMS notification (log provider)', [
            'recipient' => '*******1111', 'purpose' => 'unit.invitation',
        ]);
    }
}
