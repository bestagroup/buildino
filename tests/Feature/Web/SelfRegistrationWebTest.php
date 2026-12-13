<?php

namespace Tests\Feature\Web;

use App\Contracts\Auth\OtpSender;
use App\Enums\InvitationChannel;
use App\Enums\InvitationStatus;
use App\Enums\OccupancyType;
use App\Models\Building;
use App\Models\Complex;
use App\Models\UnitInvitation;
use App\Models\UnitOccupancy;
use App\Models\UnitOwnership;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Web\ManagementDashboardAccessService;
use App\Services\System\IranLocations;
use Database\Seeders\RoleMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

final class SelfRegistrationWebTest extends TestCase
{
    use CreatesBuildingDomainData;
    use RefreshDatabase;

    private object $otpSender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleMatrixSeeder::class);

        $this->otpSender = new class implements OtpSender
        {
            /** @var array<string, string> */
            public array $codes = [];

            public function send(
                string $identifier,
                string $channel,
                string $code
            ): void {
                $this->codes[$identifier] = $code;
            }
        };

        $this->app->instance(
            OtpSender::class,
            $this->otpSender
        );
    }

    public function test_registration_and_resend_use_live_sms_transport_with_backup(): void
    {
        $this->app->forgetInstance(OtpSender::class);
        config([
            'notifications.sms_provider' => 'failover',
            'notifications.melipayamak.username' => 'test',
            'notifications.melipayamak.password' => 'test',
            'notifications.ghasedak.api_key' => 'test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'rest.payamak-panel.com/*' => Http::response([], 401),
            'api.ghasedaksms.com/*' => Http::sequence()
                ->push(['result' => 'success'])
                ->push(['result' => 'error'])
                ->push(['result' => 'success']),
        ]);
        $mobile = '09120000109';
        $this->post('/register', $this->managementPayload('building_manager', $mobile))
            ->assertRedirect(route('register.verify'));
        Http::assertSent(fn ($request) => ($request['to'] ?? null) === $mobile
            && $request['bodyId'] === 604158 && preg_match('/^\d{6}$/D', $request['text']));
        Http::assertSent(fn ($request) => ($request['receptor'] ?? null) === $mobile
            && $request['template'] === 'buildinoverify' && preg_match('/^\d{6}$/D', $request['param1']));
        $this->travel(61)->seconds();
        $this->from('/register/verify')->post('/register/otp/resend')
            ->assertSessionHasErrors('mobile')->assertSessionHas('buildino.pending_registration');
        $this->assertDatabaseMissing('otp_codes', ['identifier' => $mobile, 'consumed_at' => null]);
        $this->post('/register/otp/resend')->assertSessionHas('status');
        $this->assertDatabaseHas('otp_codes', ['identifier' => $mobile, 'consumed_at' => null]);
        Http::assertSentCount(5);
    }

    public function test_log_only_provider_cannot_claim_registration_success_in_production(): void
    {
        $this->app->forgetInstance(OtpSender::class);
        config(['notifications.sms_provider' => 'log']);
        $this->app->instance('env', 'production');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->from('/register')->post('/register', $this->managementPayload('building_manager', '09120000109'))
            ->assertSessionHasErrors('mobile')->assertSessionMissing('buildino.pending_registration');
        $this->assertDatabaseMissing('otp_codes', ['consumed_at' => null]);
    }

    public function test_login_pages_offer_role_aware_registration(): void
    {
        $this->get('/management/login')
            ->assertOk()
            ->assertSee('ساخت حساب جدید')
            ->assertSee(route('register', [
                'persona' => 'building_manager',
            ]), false);

        $this->get('/portal/login')
            ->assertOk()
            ->assertSee('ایجاد حساب کاربری')
            ->assertSee(route('register', [
                'persona' => 'tenant',
            ]), false);

        $this->get('/register')
            ->assertOk()
            ->assertSee('مدیر ساختمان')
            ->assertSee('مدیر مجتمع')
            ->assertDontSee('مدیر مالی')
            ->assertDontSee('اپراتور ساختمان')
            ->assertDontSee('کارشناس پشتیبانی')
            ->assertSee('ارائه‌دهنده خدمات')
            ->assertSee('مالک')
            ->assertSee('مستأجر')
            ->assertViewHas('personas', fn ($personas) => array_keys($personas) === ['complex_manager', 'building_manager', 'owner', 'tenant', 'service_provider']);
    }

    #[DataProvider('managementPersonaProvider')]
    public function test_management_personas_receive_an_isolated_workspace_after_otp(
        string $persona,
        string $expectedScopeClass
    ): void {
        $mobile = match ($persona) {
            'building_manager' => '09120000101',
            'complex_manager' => '09120000102',
            'finance_manager' => '09120000103',
            'operator' => '09120000104',
            default => '09120000105',
        };

        $this->post('/register', $this->managementPayload(
            $persona,
            $mobile
        ))
            ->assertRedirect(
                route('register.verify')
            );

        $this->assertDatabaseMissing('users', [
            'mobile' => $mobile,
        ]);
        $this->assertDatabaseCount('complexes', 0);
        $this->assertDatabaseCount('buildings', 0);

        $verification = $this->post('/register/verify', [
            'code' => $this->otpCode($mobile),
        ])->assertSessionHas('buildino.registration_success', true);
        $verification->assertRedirectContains(in_array($persona, ['building_manager', 'block_manager', 'complex_manager'], true) ? '/management/building-setup' : '/management');

        $user = User::query()
            ->where('mobile', $mobile)
            ->firstOrFail();
        $building = Building::query()
            ->firstOrFail();
        $assignment = UserRoleAssignment::query()
            ->where('user_id', $user->getKey())
            ->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(
            $user->mobile_verified_at
        );
        $this->assertSame(
            $persona === 'block_manager' ? 'building_manager' : $persona,
            $assignment->role->name
        );
        $this->assertSame(
            (new $expectedScopeClass)->getMorphClass(),
            $assignment->scope_type
        );
        $this->assertSame(
            $expectedScopeClass === Complex::class
                ? $building->complex_id
                : $building->getKey(),
            (int) $assignment->scope_id
        );

        $this->get('/management')
            ->assertOk()
            ->assertSee('حساب شما با موفقیت ساخته شد')
            ->assertSee('data-login-success', false);
        $this->get('/management')
            ->assertOk()
            ->assertDontSee('data-login-success', false);

        $foreign = $this->createBuildingGraph();
        $accessible = $this->app
            ->make(
                ManagementDashboardAccessService::class
            )
            ->accessibleBuildings($user);

        $this->assertTrue(
            $accessible->contains('id', $building->id)
        );
        $this->assertFalse(
            $accessible->contains(
                'id',
                $foreign['building']->id
            )
        );
    }

    public static function managementPersonaProvider(): array
    {
        return [
            'block manager' => ['block_manager', Building::class],
            'building manager' => [
                'building_manager',
                Building::class,
            ],
            'complex manager' => [
                'complex_manager',
                Complex::class,
            ],
            'finance manager' => [
                'finance_manager',
                Building::class,
            ],
            'operator' => [
                'operator',
                Building::class,
            ],
            'support agent' => [
                'support_agent',
                Building::class,
            ],
        ];
    }

    public function test_registered_building_manager_can_create_blocks_floors_and_units(): void
    {
        $mobile = '09120000201';

        $this->completeRegistration(
            $this->managementPayload(
                'building_manager',
                $mobile
            ),
            $mobile
        );

        $building = Building::query()
            ->firstOrFail();

        $block = $this->postJson(
            "/api/v1/buildings/{$building->id}/blocks",
            [
                'title' => 'بلوک A',
                'is_active' => true,
            ]
        )
            ->assertCreated()
            ->json('data');

        $floor = $this->postJson(
            "/api/v1/blocks/{$block['id']}/floors",
            [
                'floor_number' => 1,
                'title' => 'طبقه اول',
            ]
        )
            ->assertCreated()
            ->json('data');

        $this->postJson(
            "/api/v1/floors/{$floor['id']}/units",
            [
                'unit_number' => '101',
                'title' => 'واحد ۱۰۱',
                'area' => 95,
                'bedrooms' => 2,
                'usage_type' => 'residential',
                'is_active' => true,
            ]
        )
            ->assertCreated()
            ->assertJsonPath(
                'data.unit_number',
                '101'
            );
    }

    public function test_service_provider_registers_without_a_management_workspace(): void
    {
        $mobile = '09120000301';

        $this->completeRegistration([
            'persona' => 'service_provider',
            'first_name' => 'رضا',
            'last_name' => 'خدمت‌رسان',
            'mobile' => $mobile,
            'email' => 'provider-register@example.test',
            'password' => 'Provider123',
            'password_confirmation' => 'Provider123',
            'terms' => '1',
        ], $mobile, 'portal.provider.dashboard');

        $user = User::query()
            ->where('mobile', $mobile)
            ->firstOrFail();
        $assignment = $user
            ->userRoleAssignments()
            ->firstOrFail();

        $this->assertTrue(
            $user->hasRole('service_provider')
        );
        $this->assertNull($assignment->scope_type);
        $this->assertNull($assignment->scope_id);
        $this->assertDatabaseCount('complexes', 0);
        $this->assertDatabaseCount('buildings', 0);

        $this->get('/portal/provider')
            ->assertOk()
            ->assertSee('حساب شما با موفقیت ساخته شد')
            ->assertSee('data-login-success', false);
        $this->get('/portal/provider')
            ->assertOk()
            ->assertDontSee('data-login-success', false);
        $this->get('/management')
            ->assertRedirect('/management/login');
    }

    public function test_invited_resident_claims_existing_user_without_duplicate_profile_entry(): void
    {
        $mobile = '09120000401';
        $rawToken = Str::random(64);
        $invitationCode = '48372615';

        $inviter = $this->createUser([
            'mobile' => '09129990401',
            'email' => 'inviter-owner@example.test',
            'mobile_verified_at' => now(),
        ]);

        $existingUser = $this->createUser([
            'first_name' => 'مریم',
            'last_name' => 'مالک',
            'mobile' => $mobile,
            'email' => 'existing-owner@example.test',
            'mobile_verified_at' => null,
            'is_active' => false,
        ]);

        $structure = $this->createBuildingGraph();

        UnitOwnership::query()->create([
            'unit_id' => $structure['unit']->id,
            'user_id' => $existingUser->id,
            'ownership_percentage' => 100,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => null,
            'is_primary' => true,
            'is_active' => true,
            'created_by' => $inviter->id,
        ]);

        $invitation = UnitInvitation::query()->create([
            'unit_id' => $structure['unit']->id,
            'invited_by' => $inviter->id,
            'invited_user_id' => $existingUser->id,
            'mobile' => $mobile,
            'email' => $existingUser->email,
            'relation_type' => OccupancyType::Owner,
            'channel' => InvitationChannel::Sms,
            'token' => hash('sha256', $rawToken),
            'invitation_code_hash' =>
                hash('sha256', $invitationCode),
            'status' => InvitationStatus::Sent,
            'sent_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $userCountBefore = User::query()->count();

        $this->get(
            '/invitations/accept?token='.$rawToken
        )->assertRedirect(route('register', [
            'persona' => 'owner',
            'invitation_token' => $rawToken,
        ]));

        /*
         * Resident profile fields are deliberately omitted. The application
         * resolves name/mobile/email from the invited User record.
         */
        $this->completeRegistration([
            'persona' => 'owner',
            'password' => 'Owner1234',
            'password_confirmation' => 'Owner1234',
            'invitation_token' => '۴۸۳۷۲۶۱۵',
            'terms' => '1',
        ], $mobile, 'portal.resident.dashboard');

        $user = User::query()
            ->where('mobile', $mobile)
            ->firstOrFail();

        $this->assertSame(
            $existingUser->id,
            $user->id
        );
        $this->assertSame(
            $userCountBefore,
            User::query()->count()
        );
        $this->assertSame('مریم', $user->first_name);
        $this->assertSame('مالک', $user->last_name);
        $this->assertTrue((bool) $user->is_active);
        $this->assertNotNull(
            $user->mobile_verified_at
        );

        $assignment = $user
            ->userRoleAssignments()
            ->where('is_active', true)
            ->firstOrFail();

        $this->assertSame(
            'owner',
            $assignment->role->name
        );
        $this->assertSame(
            $structure['unit']->getMorphClass(),
            $assignment->scope_type
        );
        $this->assertSame(
            $structure['unit']->id,
            (int) $assignment->scope_id
        );

        $this->assertSame(
            InvitationStatus::Accepted,
            $invitation->fresh()->status
        );

        $this->assertDatabaseHas(
            'unit_occupancies',
            [
                'unit_id' => $structure['unit']->id,
                'user_id' => $user->id,
                'occupancy_type' =>
                    OccupancyType::Owner->value,
                'is_active' => true,
            ]
        );

        $this->get('/portal/resident')
            ->assertOk()
            ->assertSee('مالک');
    }

    public function test_resident_cannot_claim_a_unit_or_publicly_register_as_superadmin(): void
    {
        $this->post('/register', [
            'persona' => 'tenant',
            'first_name' => 'کاربر',
            'last_name' => 'بدون دعوت',
            'mobile' => '09120000501',
            'password' => 'Tenant123',
            'password_confirmation' => 'Tenant123',
            'terms' => '1',
        ])
            ->assertSessionHasErrors(
                'invitation_token'
            );

        $this->post('/register', [
            'persona' => 'superadmin',
            'first_name' => 'مدیر',
            'last_name' => 'جعلی',
            'mobile' => '09120000502',
            'password' => 'Admin1234',
            'password_confirmation' => 'Admin1234',
            'terms' => '1',
        ])->assertSessionHasErrors('persona');

        $this->assertDatabaseMissing('users', [
            'mobile' => '09120000501',
        ]);
        $this->assertDatabaseMissing('users', [
            'mobile' => '09120000502',
        ]);
        $this->assertSame([], $this->otpSender->codes);
    }

    private function completeRegistration(
        array $payload,
        string $mobile,
        string $destination = 'management.dashboard'
    ): void {
        $this->post('/register', $payload)
            ->assertRedirect(
                route('register.verify')
            );

        $verification = $this->post('/register/verify', [
            'code' => $this->otpCode($mobile),
        ]);
        if ($destination === 'management.dashboard' && in_array($payload['persona'], ['building_manager', 'block_manager', 'complex_manager'], true)) {
            $verification->assertRedirectContains('/management/building-setup');
        } else {
            $verification->assertRedirect(route($destination));
        }
    }

    public function test_location_ids_resolve_to_canonical_names_and_ignore_client_labels(): void
    {
        $locations = app(IranLocations::class);
        $province = $locations->provinceByName('گیلان');
        $city = $locations->cityByName('گیلان', 'رشت');
        $payload = $this->managementPayload('building_manager', '09120000301');
        $payload['province_id'] = (string) $province['id'];
        $payload['city_id'] = (string) $city['id'];
        $payload['province'] = 'client-provided-label';
        $payload['city'] = 'another-client-label';

        $this->post('/register', $payload)->assertRedirect(route('register.verify'));
        $this->post('/register/verify', ['code' => $this->otpCode($payload['mobile'])])->assertRedirectContains('/management/building-setup');
        $this->assertDatabaseHas('complexes', ['province' => 'گیلان', 'city' => 'رشت']);
    }

    public function test_a_city_id_from_another_province_is_rejected_before_sending_otp(): void
    {
        $locations = app(IranLocations::class);
        $payload = $this->managementPayload('building_manager', '09120000302');
        $payload['province_id'] = (string) $locations->provinceByName('تهران')['id'];
        $payload['city_id'] = (string) $locations->cityByName('فارس', 'شیراز')['id'];

        $this->post('/register', $payload)->assertSessionHasErrors('city_id');
        $this->assertArrayNotHasKey($payload['mobile'], $this->otpSender->codes);
        $this->assertDatabaseCount('complexes', 0);
    }

    public function test_unknown_location_ids_and_invalid_legacy_city_names_are_rejected(): void
    {
        $payload = $this->managementPayload('building_manager', '09120000303');
        $this->post('/register', [...$payload, 'province_id' => '999999', 'city_id' => '999999'])->assertSessionHasErrors(['province_id', 'city_id']);
        $this->post('/register', [...$payload, 'city' => 'شیراز'])->assertSessionHasErrors('city');
        $this->assertArrayNotHasKey($payload['mobile'], $this->otpSender->codes);
    }

    public function test_standalone_registration_needs_no_complex_name_and_reuses_its_building_in_setup(): void
    {
        $payload = $this->managementPayload('building_manager', '09120000901');
        unset($payload['complex_title']);
        $this->completeRegistration($payload, $payload['mobile']);
        $building = Building::query()->firstOrFail();
        $this->assertSame('standalone', $building->structure_type);
        $this->assertSame('standalone', $building->complex->workspace_type);
        $this->get('/management/building-setup?building_id='.$building->id)->assertOk()
            ->assertViewHas('setupConfig', fn ($config) => $config['initialBuildingId'] === $building->id && $config['canCreateBuilding'] && $config['canAddStandalone']);
        $this->get('/management')->assertSee('ادامه راه‌اندازی');
    }

    public function test_complex_manager_can_register_without_an_initial_block(): void
    {
        $payload = $this->managementPayload('complex_manager', '09120000902');
        unset($payload['building_title']);
        $this->completeRegistration($payload, $payload['mobile']);
        $this->assertDatabaseCount('buildings', 0);
        $complex = Complex::query()->firstOrFail();
        $this->assertSame('complex', $complex->workspace_type);
        $this->get('/management/building-setup?complex_id='.$complex->id)->assertOk()
            ->assertViewHas('setupConfig', fn ($config) => $config['canCreateBuilding'] && $config['complexes']->pluck('id')->all() === [$complex->id]);
        $this->get('/management')->assertOk()->assertSee('ادامه راه‌اندازی');
    }

    public function test_block_manager_receives_only_its_block_and_cannot_attach_by_posting_a_complex_id(): void
    {
        $foreign = $this->createBuildingGraph();
        $payload = $this->managementPayload('block_manager', '09120000903');
        $this->completeRegistration($payload, $payload['mobile']);
        $building = Building::query()->where('id', '!=', $foreign['building']->id)->firstOrFail();
        $this->assertSame('complex_block', $building->structure_type);
        $this->assertSame('unlinked', $building->complex->workspace_type);
        $this->patchJson('/api/v1/buildings/'.$building->id, ['complex_id' => $foreign['complex']->id])->assertUnprocessable();
        $this->get('/management/building-setup')->assertOk()->assertSee('ارسال درخواست اتصال')
            ->assertViewHas('setupConfig', fn ($config) => $config['buildings']->pluck('id')->all() === [$building->id] && $config['complexes']->isEmpty());
    }

    private function managementPayload(
        string $persona,
        string $mobile
    ): array {
        return [
            'persona' => $persona,
            'first_name' => 'علی',
            'last_name' => 'مدیر',
            'mobile' => $mobile,
            'email' => $persona.'@register.example.test',
            'password' => 'Manager123',
            'password_confirmation' => 'Manager123',
            'complex_title' => 'مجتمع آزمایشی',
            'building_title' => 'ساختمان اول',
            'province' => 'تهران',
            'city' => 'تهران',
            'address' => 'تهران، خیابان آزمایش',
            'postal_code' => '1234567890',
            'terms' => '1',
        ];
    }

    private function otpCode(string $mobile): string
    {
        $this->assertArrayHasKey(
            $mobile,
            $this->otpSender->codes
        );

        return $this->otpSender->codes[$mobile];
    }
}
