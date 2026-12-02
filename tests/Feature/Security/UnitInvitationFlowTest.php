<?php

namespace Tests\Feature\Security;

use App\Contracts\Notifications\SmsSender;
use App\Enums\InvitationChannel;
use App\Enums\InvitationStatus;
use App\Enums\OccupancyType;
use App\Enums\UnitUsageType;
use App\Mail\UnitInvitationMail;
use App\Models\Block;
use App\Models\Building;
use App\Models\Complex;
use App\Models\Floor;
use App\Models\ManagedUserScope;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Unit;
use App\Models\UnitInvitation;
use App\Models\UnitOccupancy;
use App\Models\UnitOwnership;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UnitInvitationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_occupancy_invitation_activates_only_after_acceptance(): void
    {
        $manager = $this->createUser('09121160001', 'manager-p08@example.test');
        $resident = $this->createUser('09121160002', 'resident-p08@example.test');
        $resident->forceFill(['mobile_verified_at' => null, 'email_verified_at' => null])->save();
        $other = $this->createUser('09121160003', 'other-p08@example.test');
        $building = $this->createStructure('P08');
        $foreign = $this->createStructure('P08-OTHER');
        $role = $this->createRoleWithPermissions('p08-manager', [
            'unit-invitations.view', 'unit-invitations.create',
            'unit-occupancies.view', 'unit-occupancies.create',
        ]);
        $this->assignRole($manager, $role, $building['building']);
        $this->app->instance(SmsSender::class, new class implements SmsSender {
            public function send(string $mobile, string|\App\Data\Notifications\SmsTemplateMessage $message): array { return ['accepted' => true]; }
        });

        Sanctum::actingAs($manager);
        $payload = [
            'user_ids' => [$resident->id],
            'occupancy' => [
                'occupancy_type' => 'tenant',
                'starts_at' => now()->toDateString(),
                'ends_at' => now()->addMonth()->toDateString(),
                'is_primary' => true,
                'notes' => 'P08 planned occupancy',
            ],
        ];
        $this->postJson("/api/v1/units/{$foreign['unit']->id}/invitations", $payload)->assertForbidden();
        $this->postJson("/api/v1/units/{$building['unit']->id}/invitations", [
            ...$payload, 'occupancy' => [...$payload['occupancy'], 'occupancy_type' => 'owner'],
        ])->assertUnprocessable();
        $created = $this->postJson("/api/v1/units/{$building['unit']->id}/invitations", $payload)
            ->assertCreated()
            ->assertJsonPath('data.0.planned_occupancy.occupancy_type', 'tenant');
        $this->assertDatabaseMissing('unit_occupancies', [
            'unit_id' => $building['unit']->id, 'user_id' => $resident->id,
        ]);
        $this->getJson("/api/v1/units/{$building['unit']->id}/invitations")
            ->assertOk()->assertJsonPath('data.0.invited_user.identity_verified', false);
        $this->postJson("/api/v1/units/{$building['unit']->id}/invitations", $payload)->assertUnprocessable();
        $token = $created->json("meta.accept_tokens.{$resident->id}");
        $code = $created->json("meta.invitation_codes.{$resident->id}");
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/unit-invitations/accept', ['token' => $token])->assertForbidden();
        Sanctum::actingAs($resident);
        $this->postJson('/api/v1/unit-invitations/accept', ['token' => $token])->assertForbidden();
        $resident->forceFill(['mobile_verified_at' => now()])->save();
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $this->post('/portal/login', ['login' => $resident->mobile, 'password' => 'TestPassword123!'])
            ->assertRedirect(route('portal.dashboard'));
        $this->actingAs($resident, 'web')->get('/portal/resident')->assertOk()->assertSee('data-invitation-code-form', false);
        Sanctum::actingAs($resident);
        $this->postJson('/api/v1/unit-invitations/resolve', ['token' => $code])
            ->assertOk()->assertJsonPath('data.invited_user_id', $resident->id);
        $this->postJson('/api/v1/unit-invitations/accept', ['token' => $code])
            ->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertDatabaseHas('unit_occupancies', [
            'unit_id' => $building['unit']->id,
            'user_id' => $resident->id,
            'occupancy_type' => 'tenant',
            'is_primary' => true,
            'is_active' => true,
            'notes' => 'P08 planned occupancy',
        ]);
        $occupancy = UnitOccupancy::query()->where('unit_id', $building['unit']->id)
            ->where('user_id', $resident->id)->firstOrFail();
        $this->assertSame(app(\App\Services\Charge\OccupancyRegistrationDate::class)->monthStart($occupancy->created_at), $occupancy->starts_at->toDateString());
        $this->assertSame($payload['occupancy']['ends_at'], $occupancy->ends_at->toDateString());
        $this->postJson('/api/v1/unit-invitations/accept', ['token' => $token])->assertOk();
        $this->assertSame(1, UnitOccupancy::query()->where('unit_id', $building['unit']->id)
            ->where('user_id', $resident->id)->count());

        Sanctum::actingAs($manager);
        $this->getJson("/api/v1/units/{$building['unit']->id}/occupancies")
            ->assertOk()
            ->assertJsonPath('data.0.user.account_active', true)
            ->assertJsonPath('data.0.user.mobile_verified', true);
        $resident->forceFill(['is_blocked' => true])->save();
        $this->getJson("/api/v1/units/{$building['unit']->id}/occupancies")
            ->assertOk()->assertJsonPath('data.0.user.account_active', false);
    }

    public function test_invitation_uses_existing_unit_user_data_without_duplicate_form_fields(): void
    {
        config([
            'unit_invitations.message' =>
                'دعوت ثابت بیلدینو برای عضویت در واحد.',
            'unit_invitations.code_digits' => 8,
        ]);

        $manager = $this->createUser(
            '09121100001',
            'manager-existing-data@example.test'
        );
        $first = $this->createUser(
            '09121100002',
            'tenant-existing@example.test'
        );
        $second = $this->createUser(
            '09121100003',
            'family-existing@example.test'
        );
        $outsider = $this->createUser(
            '09121100004',
            'outsider-existing@example.test'
        );

        $inside = $this->createStructure('EXISTING-IN');
        $outside = $this->createStructure('EXISTING-OUT');

        $role = $this->createRoleWithPermissions(
            'existing-data-invitation-manager',
            [
                'reports.dashboard.view',
                'unit-invitations.view',
                'unit-invitations.create',
                'unit-invitations.update',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $inside['building']
        );

        $this->attachOccupancy(
            $first,
            $inside['unit'],
            OccupancyType::Tenant,
            $manager
        );
        $this->attachOccupancy(
            $second,
            $inside['unit'],
            OccupancyType::FamilyMember,
            $manager
        );
        $this->attachOccupancy(
            $outsider,
            $outside['unit'],
            OccupancyType::Resident,
            $manager
        );

        $sms = new class implements SmsSender
        {
            public array $messages = [];

            public function send(
                string $mobile,
                string|\App\Data\Notifications\SmsTemplateMessage $message
            ): array {
                $this->messages[$mobile] = $message;

                return ['accepted' => true];
            }
        };

        $this->app->instance(
            SmsSender::class,
            $sms
        );

        $this->actingAs($manager, 'web')
            ->getJson(
                "/management/lookups/invitable_users?unit_id={$inside['unit']->id}"
            )
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment([
                'id' => $first->id,
            ])
            ->assertJsonFragment([
                'id' => $second->id,
            ])
            ->assertJsonMissing([
                'id' => $outsider->id,
            ]);

        Sanctum::actingAs($manager);

        $response = $this->postJson(
            "/api/v1/units/{$inside['unit']->id}/invitations",
            [
                'user_id' => $first->id,
                'expires_in_hours' => 48,
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath('meta.sent_count', 1)
            ->assertJsonPath(
                'data.0.invited_user_id',
                $first->id
            )
            ->assertJsonPath(
                'data.0.mobile',
                $first->mobile
            )
            ->assertJsonPath(
                'data.0.relation_type',
                OccupancyType::Tenant->value
            )
            ->assertJsonPath(
                'data.0.channel',
                InvitationChannel::Sms->value
            )
            ->assertJsonPath(
                'data.0.message',
                'دعوت ثابت بیلدینو برای عضویت در واحد.'
            );

        $this->assertMatchesRegularExpression(
            '/^\\d{8}$/',
            $sms->messages[$first->mobile]->parameters['param1']
        );

        $this->assertSame('unit.invitation', $sms->messages[$first->mobile]->purpose);
        $this->assertSame(trim($first->first_name.' '.$first->last_name), $sms->messages[$first->mobile]->parameters['param2']);
        $this->assertSame($inside['building']->title.'، واحد '.$inside['unit']->unit_number, $sms->messages[$first->mobile]->parameters['param3']);

        /*
         * Duplicate contact / relationship fields are rejected. The server
         * owns these values and resolves them from User + Unit relations.
         */
        $this->postJson(
            "/api/v1/units/{$inside['unit']->id}/invitations",
            [
                'user_id' => $second->id,
                'mobile' => '09129999999',
                'relation_type' =>
                    OccupancyType::Owner->value,
                'channel' =>
                    InvitationChannel::Email->value,
                'message' => 'متن تکراری',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'mobile',
                'relation_type',
                'channel',
                'message',
            ]);
    }

    public function test_single_user_is_implicit_but_multiple_users_require_selection(): void
    {
        $manager = $this->createUser(
            '09121101001',
            'manager-unit-selection@example.test'
        );
        $first = $this->createUser(
            '09121101002',
            'first-unit-selection@example.test'
        );
        $second = $this->createUser(
            '09121101003',
            'second-unit-selection@example.test'
        );

        $single = $this->createStructure('UNIT-SINGLE');
        $multiple = $this->createStructure('UNIT-MULTI');

        $role = $this->createRoleWithPermissions(
            'unit-selection-invitation-manager',
            [
                'unit-invitations.create',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $single['building']
        );
        $this->assignRole(
            $manager,
            $role,
            $multiple['building']
        );

        $this->attachOccupancy(
            $first,
            $single['unit'],
            OccupancyType::Tenant,
            $manager
        );
        $this->attachOccupancy(
            $first,
            $multiple['unit'],
            OccupancyType::Tenant,
            $manager
        );
        $this->attachOccupancy(
            $second,
            $multiple['unit'],
            OccupancyType::Resident,
            $manager
        );

        $sms = new class implements SmsSender
        {
            public array $messages = [];

            public function send(
                string $mobile,
                string|\App\Data\Notifications\SmsTemplateMessage $message
            ): array {
                $this->messages[$mobile] = $message;

                return ['accepted' => true];
            }
        };

        $this->app->instance(
            SmsSender::class,
            $sms
        );

        Sanctum::actingAs($manager);

        $this->postJson(
            "/api/v1/units/{$single['unit']->id}/invitations",
            [
                'expires_in_hours' => 72,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('meta.sent_count', 1)
            ->assertJsonPath(
                'data.0.invited_user_id',
                $first->id
            );

        $this->postJson(
            "/api/v1/units/{$multiple['unit']->id}/invitations",
            [
                'expires_in_hours' => 72,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->postJson(
            "/api/v1/units/{$multiple['unit']->id}/invitations",
            [
                'user_id' => $second->id,
                'expires_in_hours' => 72,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('meta.sent_count', 1)
            ->assertJsonPath(
                'data.0.invited_user_id',
                $second->id
            );
    }

    public function test_manager_can_invite_only_inside_assigned_building(): void
    {
        $manager = $this->createUser(
            '09121110001',
            'manager-invite@example.test'
        );

        $invitee = $this->createUser(
            '09121110002',
            'invitee@example.test'
        );

        $structureA = $this->createStructure('INV-A');
        $structureB = $this->createStructure('INV-B');

        $role = $this->createRoleWithPermissions(
            'unit-invitation-manager',
            [
                'users.view',
                'unit-invitations.view',
                'unit-invitations.create',
                'unit-invitations.update',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $structureA['building']
        );
        $this->attachManagedUser(
            $invitee,
            $structureA['building'],
            $manager
        );
        $this->attachOccupancy(
            $invitee,
            $structureA['unit'],
            OccupancyType::Tenant,
            $manager
        );

        Sanctum::actingAs($manager);

        $response = $this->postJson(
            "/api/v1/units/{$structureA['unit']->id}/invitations",
            [
                'user_id' => $invitee->id,
                'expires_in_hours' => 72,

                // Must be ignored because unit comes from route.
                'unit_id' => $structureB['unit']->id,
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'data.0.unit_id',
                $structureA['unit']->id
            )
            ->assertJsonPath(
                'data.0.status',
                InvitationStatus::Sent->value
            );

        $this->assertNotEmpty(
            $response->json(
                "meta.accept_tokens.{$invitee->id}"
            )
        );

        $this->postJson(
            "/api/v1/units/{$structureB['unit']->id}/invitations",
            [
                'user_id' => $invitee->id,
            ]
        )->assertForbidden();
    }

    public function test_matching_linked_user_can_accept_invitation_without_duplicate_occupancy(): void
    {
        $manager = $this->createUser(
            '09121120001',
            'manager-accept@example.test'
        );

        $invitee = $this->createUser(
            '09121120002',
            'invitee-accept@example.test'
        );

        $structure = $this->createStructure('ACCEPT');

        $role = $this->createRoleWithPermissions(
            'invitation-creator',
            [
                'users.view',
                'unit-invitations.create',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $structure['building']
        );
        $this->attachManagedUser(
            $invitee,
            $structure['building'],
            $manager
        );
        $this->attachOccupancy(
            $invitee,
            $structure['unit'],
            OccupancyType::Tenant,
            $manager
        );

        Sanctum::actingAs($manager);

        $create = $this->postJson(
            "/api/v1/units/{$structure['unit']->id}/invitations",
            [
                'user_id' => $invitee->id,
            ]
        )->assertCreated();

        $token = $create->json(
            "meta.accept_tokens.{$invitee->id}"
        );

        Sanctum::actingAs($invitee);

        $this->postJson(
            '/api/v1/unit-invitations/accept',
            [
                'token' => $token,
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'data.status',
                InvitationStatus::Accepted->value
            )
            ->assertJsonPath(
                'data.accepted_user_id',
                $invitee->id
            );

        $this->assertDatabaseHas(
            'unit_occupancies',
            [
                'unit_id' => $structure['unit']->id,
                'user_id' => $invitee->id,
                'occupancy_type' => OccupancyType::Tenant->value,
                'is_active' => true,
            ]
        );

        $this->assertSame(
            1,
            UnitOccupancy::query()
                ->where(
                    'unit_id',
                    $structure['unit']->id
                )
                ->where(
                    'user_id',
                    $invitee->id
                )
                ->where('is_active', true)
                ->count()
        );
    }

    public function test_user_with_different_identity_cannot_accept_invitation(): void
    {
        $manager = $this->createUser(
            '09121130001',
            'manager-security@example.test'
        );

        $invitee = $this->createUser(
            '09121130002',
            'real-invitee@example.test'
        );

        $attacker = $this->createUser(
            '09121130003',
            'attacker@example.test'
        );

        $structure = $this->createStructure('SECURITY');

        $role = $this->createRoleWithPermissions(
            'invitation-security-manager',
            [
                'users.view',
                'unit-invitations.create',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $structure['building']
        );
        $this->attachManagedUser(
            $invitee,
            $structure['building'],
            $manager
        );
        $this->attachOccupancy(
            $invitee,
            $structure['unit'],
            OccupancyType::Resident,
            $manager
        );

        Sanctum::actingAs($manager);

        $create = $this->postJson(
            "/api/v1/units/{$structure['unit']->id}/invitations",
            [
                'user_id' => $invitee->id,
            ]
        )->assertCreated();

        $token = $create->json(
            "meta.accept_tokens.{$invitee->id}"
        );

        Sanctum::actingAs($attacker);

        $this->postJson(
            '/api/v1/unit-invitations/accept',
            [
                'token' => $token,
            ]
        )->assertForbidden();

        $this->assertDatabaseMissing(
            'unit_occupancies',
            [
                'unit_id' => $structure['unit']->id,
                'user_id' => $attacker->id,
            ]
        );
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $manager = $this->createUser(
            '09121140001',
            'manager-expire@example.test'
        );

        $invitee = $this->createUser(
            '09121140002',
            'invitee-expire@example.test'
        );

        $structure = $this->createStructure('EXPIRE');

        $rawToken = str_repeat(
            'x',
            64
        );

        $invitation = UnitInvitation::query()->create([
            'unit_id' => $structure['unit']->id,
            'invited_by' => $manager->id,
            'mobile' => $invitee->mobile,
            'relation_type' =>
                OccupancyType::Resident->value,
            'channel' =>
                InvitationChannel::Sms->value,
            'token' => hash('sha256', $rawToken),
            'status' => InvitationStatus::Sent->value,
            'sent_at' => now()->subDays(2),
            'expires_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($invitee);

        $this->postJson(
            '/api/v1/unit-invitations/accept',
            [
                'token' => $rawToken,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');

        $this->assertDatabaseHas(
            'unit_invitations',
            [
                'id' => $invitation->id,
                'status' => InvitationStatus::Expired->value,
            ]
        );
    }

    public function test_resend_rotates_token_and_cancel_prevents_acceptance(): void
    {
        $manager = $this->createUser(
            '09121150001',
            'manager-resend@example.test'
        );

        $invitee = $this->createUser(
            '09121150002',
            'invitee-resend@example.test'
        );

        $structure = $this->createStructure('RESEND');

        $role = $this->createRoleWithPermissions(
            'invitation-resend-manager',
            [
                'users.view',
                'unit-invitations.create',
                'unit-invitations.update',
            ]
        );

        $this->assignRole(
            $manager,
            $role,
            $structure['building']
        );
        $this->attachManagedUser(
            $invitee,
            $structure['building'],
            $manager
        );
        $this->attachOccupancy(
            $invitee,
            $structure['unit'],
            OccupancyType::FamilyMember,
            $manager
        );

        Sanctum::actingAs($manager);

        $create = $this->postJson(
            "/api/v1/units/{$structure['unit']->id}/invitations",
            [
                'user_id' => $invitee->id,
            ]
        )->assertCreated();

        $invitationId = $create->json(
            'data.0.id'
        );

        $oldToken = $create->json(
            "meta.accept_tokens.{$invitee->id}"
        );

        $resend = $this->postJson(
            "/api/v1/unit-invitations/{$invitationId}/resend"
        )->assertOk();

        $newToken = $resend->json(
            'meta.accept_token'
        );

        $this->assertNotSame(
            $oldToken,
            $newToken
        );

        Sanctum::actingAs($invitee);

        $this->postJson(
            '/api/v1/unit-invitations/accept',
            [
                'token' => $oldToken,
            ]
        )->assertNotFound();

        Sanctum::actingAs($manager);

        $this->postJson(
            "/api/v1/unit-invitations/{$invitationId}/cancel"
        )
            ->assertOk()
            ->assertJsonPath(
                'data.status',
                InvitationStatus::Cancelled->value
            );

        Sanctum::actingAs($invitee);

        $this->postJson(
            '/api/v1/unit-invitations/accept',
            [
                'token' => $newToken,
            ]
        )->assertUnprocessable();

        $this->assertDatabaseHas(
            'unit_occupancies',
            [
                'unit_id' => $structure['unit']->id,
                'user_id' => $invitee->id,
                'occupancy_type' =>
                    OccupancyType::FamilyMember->value,
                'is_active' => true,
            ]
        );
    }

    private function createUser(
        string $mobile,
        string $email
    ): User {
        return User::query()->create([
            'first_name' => 'Invitation',
            'last_name' => 'User',
            'mobile' => $mobile,
            'email' => $email,
            'mobile_verified_at' => now(),
            'email_verified_at' => now(),
            'password' => 'TestPassword123!',
            'is_active' => true,
            'is_blocked' => false,
        ]);
    }

    public function test_ghasedak_invitation_and_resend_use_current_recipient_and_unit_data(): void
    {
        config(['notifications.sms_provider' => 'ghasedak', 'notifications.ghasedak.api_key' => 'test-key', 'notifications.sms_templates.unit.invitation.template' => 'BuildinoInvitation']);
        $this->app->instance(SmsSender::class, new \App\Services\Notifications\GhasedakSmsSender());
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['result' => 'success', 'status' => 200, 'messageids' => [123]], 200)]);
        $manager = $this->createUser('09121162221', 'sms-manager@example.test');
        $resident = $this->createUser('09121162222', 'sms-resident@example.test');
        $resident->update(['first_name' => 'محمد', 'last_name' => 'رضایی']);
        $structure = $this->createStructure('SMS');
        $service = app(\App\Services\UnitInvitationService::class);
        $first = $service->createForUsers($structure['unit'], $manager, collect([$resident]), [
            'channel' => 'sms', 'relation_type' => OccupancyType::Tenant->value,
        ])[0];
        $this->assertSame(InvitationStatus::Sent, $first['invitation']->status);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['template'] === 'BuildinoInvitation'
            && $request['receptor'] === $resident->mobile && $request['param1'] === $first['invitation_code']
            && $request['param2'] === 'محمد رضایی'
            && $request['param3'] === $structure['building']->title.'، واحد '.$structure['unit']->unit_number);
        $resident->update(['first_name' => 'علی']);
        $second = $service->resend($first['invitation']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['param1'] === $second['invitation_code']
            && $request['param2'] === 'علی رضایی' && $request['template'] === 'BuildinoInvitation');
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->assertSame(InvitationStatus::Sent, $second['invitation']->status);
    }

    private function createStructure(
        string $suffix
    ): array {
        $complex = Complex::query()->create([
            'code' => "CMP-{$suffix}",
            'title' => "Complex {$suffix}",
            'province' => 'Tehran',
            'city' => 'Tehran',
            'is_active' => true,
        ]);

        $building = Building::query()->create([
            'complex_id' => $complex->id,
            'code' => "BLD-{$suffix}",
            'title' => "Building {$suffix}",
            'is_active' => true,
        ]);

        $block = Block::query()->create([
            'building_id' => $building->id,
            'title' => "Block {$suffix}",
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $floor = Floor::query()->create([
            'block_id' => $block->id,
            'floor_number' => 1,
            'title' => "Floor {$suffix}",
            'sort_order' => 1,
        ]);

        $unit = Unit::query()->create([
            'floor_id' => $floor->id,
            'unit_number' => "101-{$suffix}",
            'title' => "Unit {$suffix}",
            'area' => 100,
            'bedrooms' => 2,
            'usage_type' => UnitUsageType::cases()[0]->value,
            'is_active' => true,
        ]);

        return compact(
            'complex',
            'building',
            'block',
            'floor',
            'unit'
        );
    }

    private function createRoleWithPermissions(
        string $name,
        array $permissionNames
    ): Role {
        $role = Role::query()->create([
            'name' => $name,
            'display_name' => $name,
            'is_system' => true,
        ]);

        foreach ($permissionNames as $permissionName) {
            $module = explode('.', $permissionName)[0];

            $permission = Permission::query()->firstOrCreate(
                [
                    'name' => $permissionName,
                ],
                [
                    'display_name' => $permissionName,
                    'module' => $module,
                ]
            );

            $role->permissions()->syncWithoutDetaching([
                $permission->id,
            ]);
        }

        return $role;
    }

    private function attachOccupancy(
        User $user,
        Unit $unit,
        OccupancyType $type,
        User $actor
    ): UnitOccupancy {
        return UnitOccupancy::query()->create([
            'unit_id' => $unit->id,
            'user_id' => $user->id,
            'occupancy_type' => $type->value,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => null,
            'is_primary' => false,
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
    }

    private function attachManagedUser(
        User $user,
        mixed $scope,
        User $actor
    ): ManagedUserScope {
        return ManagedUserScope::query()->create([
            'user_id' => $user->id,
            'scope_type' => $scope->getMorphClass(),
            'scope_id' => $scope->getKey(),
            'assigned_by' => $actor->id,
        ]);
    }

    private function assignRole(
        User $user,
        Role $role,
        mixed $scope
    ): UserRoleAssignment {
        return UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => $scope->getMorphClass(),
            'scope_id' => $scope->getKey(),
            'starts_at' => now()->subDay(),
            'ends_at' => null,
            'is_active' => true,
            'assigned_by' => null,
        ]);
    }
}
