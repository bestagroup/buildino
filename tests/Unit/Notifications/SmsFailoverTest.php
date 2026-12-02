<?php

namespace Tests\Unit\Notifications;

use App\Contracts\Notifications\SmsSender;
use App\Data\Notifications\SmsTemplateMessage;
use App\Services\Notifications\FailoverSmsSender;
use App\Services\Notifications\SmsTransportException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsFailoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'notifications.sms_provider' => 'failover',
            'notifications.melipayamak.username' => 'test-user', 'notifications.melipayamak.password' => 'secret',
            'notifications.melipayamak.templates.auth.otp' => 123,
            'notifications.melipayamak.templates.unit.invitation' => 456,
            'notifications.ghasedak.api_key' => 'backup-key',
            'notifications.failover.primary_per_minute' => 60]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function send(): array
    {
        return app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('auth.otp', ['param1' => '001234']));
    }

    public function test_primary_uses_form_template_and_preserves_parameter_order(): void
    {
        $this->assertInstanceOf(FailoverSmsSender::class, app(SmsSender::class));
        Http::fake(['*' => Http::response(['RetStatus' => 1, 'Value' => '123456789'])]);
        $result = app(SmsSender::class)->send('09121111111', new SmsTemplateMessage('unit.invitation', [
            'param3' => 'ساختمان واحد ۱۲', 'param1' => '001234', 'param2' => 'علی',
        ]));
        $this->assertSame('melipayamak', $result['provider']);
        Http::assertSent(fn ($r) => $r['text'] === '001234;علی;ساختمان واحد ۱۲' && $r['bodyId'] === 456
            && $r->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
        Http::assertSentCount(1);
    }

    public function test_rejection_opens_circuit_and_falls_back_then_recovers(): void
    {
        Http::fake([
            'rest.payamak-panel.com/*' => Http::sequence()->push(['RetStatus' => -1, 'Value' => '0'])->push(['RetStatus' => 1, 'Value' => '123456789']),
            'api.ghasedaksms.com/*' => Http::response(['result' => 'success', 'messageids' => [123]]),
        ]);
        $this->assertSame('ghasedak', $this->send()['provider']);
        $this->assertSame('ghasedak', $this->send()['provider']);
        Http::assertSentCount(3);
        $this->travel(61)->seconds();
        $this->assertSame('melipayamak', $this->send()['provider']);
        Http::assertSentCount(4);
        $this->travelBack();
    }

    public function test_primary_volume_limit_routes_excess_to_backup(): void
    {
        config(['notifications.failover.primary_per_minute' => 1]);
        Http::fake([
            'rest.payamak-panel.com/*' => Http::response(['RetStatus' => 1, 'Value' => '123456789']),
            'api.ghasedaksms.com/*' => Http::response(['result' => 'success']),
        ]);
        $this->assertSame('melipayamak', $this->send()['provider']);
        $this->assertSame('ghasedak', $this->send()['provider']);
        Http::assertSentCount(2);
    }

    public function test_ambiguous_response_never_replays_current_message_but_opens_circuit(): void
    {
        Http::fake(['*' => Http::response('invalid', 503)]);
        try { $this->send(); $this->fail('Expected uncertain outcome'); }
        catch (SmsTransportException $e) { $this->assertFalse($e->safeToFallback); }
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has('sms:melipayamak:open'));
    }

    public function test_timeout_does_not_expose_secrets_or_send_backup(): void
    {
        Http::fake(['*' => Http::failedConnection('secret 001234 09121111111')]);
        try { $this->send(); $this->fail('Expected uncertain outcome'); }
        catch (SmsTransportException $e) {
            $this->assertFalse($e->safeToFallback);
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_explicit_timeout_fallback_option_and_backup_limit(): void
    {
        config(['notifications.failover.on_ambiguous' => true, 'notifications.failover.fallback_per_minute' => 1]);
        Http::fake([
            'rest.payamak-panel.com/*' => Http::response('unknown', 503),
            'api.ghasedaksms.com/*' => Http::response(['result' => 'success']),
        ]);
        $this->assertSame('ghasedak', $this->send()['provider']);
        try { $this->send(); $this->fail('Expected rate limit'); }
        catch (SmsTransportException $e) { $this->assertTrue($e->safeToFallback); }
        Http::assertSentCount(2);
    }

    public function test_missing_primary_config_preserves_working_ghasedak(): void
    {
        config(['notifications.melipayamak.templates.auth.otp' => null]);
        Http::fake(['api.ghasedaksms.com/*' => Http::response(['result' => 'success'])]);
        $this->assertSame('ghasedak', $this->send()['provider']);
        Http::assertSentCount(1);
    }
}
