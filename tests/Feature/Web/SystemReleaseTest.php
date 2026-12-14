<?php

namespace Tests\Feature\Web;

use App\Models\NotificationLog;
use App\Models\Role;
use App\Models\SystemRelease;
use App\Models\UserRoleAssignment;
use App\Services\System\SystemReleaseService;
use Database\Seeders\RoleMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

class SystemReleaseTest extends TestCase
{
    use RefreshDatabase, CreatesBuildingDomainData;

    private function actor(string $role = 'superadmin', array $attributes = [])
    {
        $user = $this->createUser($attributes + ['email' => 'hosseindbk@gmail.com', 'mobile' => '09128119938', 'mobile_verified_at' => now()]);
        UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::where('name', $role)->value('id'), 'is_active' => true]);
        return $user;
    }

    public function test_only_designated_active_global_admin_can_access_page_and_commands(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $other = $this->actor('superadmin', ['email' => 'other@example.test']);
        $this->actingAs($other)->get('/management/system-releases')->assertForbidden();
        $this->post('/management/system-releases', ['version' => '1.2.3', 'changes' => 'Update'])->assertForbidden();
        $other->update(['email' => 'hosseindbk@gmail.com', 'mobile' => '09120000000']);
        $this->get('/management/system-releases')->assertForbidden();
        $other->update(['mobile' => '09128119938']);
        $this->get('/management/system-releases')->assertOk();
        $this->get('/management/operations')->assertSee('اعمال به‌روزرسانی سامانه');
        $other->update(['is_blocked' => true]);
        $this->assertFalse(app(\App\Services\System\ReleaseAccess::class)->allows($other));
    }

    public function test_commands_run_in_order_once_and_publish_notifications_only_on_complete_success(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor();
        $manager = $this->actor('building_manager', ['email' => 'manager@example.test', 'mobile' => '09120000001']);
        $this->actingAs($actor)->post('/management/system-releases', ['version' => '2.0.0', 'changes' => 'اصلاح امکانات ساختمان'])->assertRedirect();
        $release = SystemRelease::firstOrFail();
        $this->get('/management/system-releases?page=2')->assertOk()
            ->assertSee('id="apply-release"', false)->assertSee('data-release-step="8"', false)
            ->assertDontSee('id="release-version"', false);
        $this->postJson(route('management.releases.step', $release), ['step' => 1])->assertStatus(409);
        foreach ($release->steps as $index => $step) {
            Artisan::shouldReceive('call')->once()->with($step['command'], $step['command'] === 'migrate'
                ? ['--force' => true, '--no-interaction' => true] : ['--no-interaction' => true])->andReturn(0);
            $this->postJson(route('management.releases.step', $release), ['step' => $index])->assertOk()->assertJsonPath('steps.'.$index.'.status', 'succeeded');
            if ($index < 8) $this->assertDatabaseMissing('notification_logs', ['notification_type' => 'system.release']);
        }
        $this->postJson(route('management.releases.step', $release), ['step' => 8])->assertOk();
        $this->assertSame('succeeded', $release->fresh()->status);
        $this->assertNull($release->fresh()->active_key);
        $this->assertSame(1, NotificationLog::where('notification_type', 'system.release')->count());
        $this->assertDatabaseHas('notification_logs', ['notifiable_id' => $manager->id, 'message' => 'اصلاح امکانات ساختمان']);
        $this->actingAs($manager)->get(route('management.releases.notes', $release))->assertOk()->assertSee('اصلاح امکانات ساختمان');
        $this->get('/management/system-releases')->assertForbidden();
    }

    public function test_failure_stops_following_steps_and_does_not_publish_version(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor();
        $this->actingAs($actor);
        $service = app(SystemReleaseService::class);
        $release = $service->create($actor, '2.0.1', 'Test');
        $this->post('/management/system-releases', ['version' => '2.0.2', 'changes' => 'Other'])->assertSessionHasErrors('release');
        Artisan::shouldReceive('call')->once()->with('optimize:clear', ['--no-interaction' => true])->andReturn(1);
        $this->postJson(route('management.releases.step', $release), ['step' => 0])->assertOk()->assertJsonPath('status', 'failed');
        $this->postJson(route('management.releases.step', $release), ['step' => 1])->assertStatus(409);
        $this->assertDatabaseMissing('notification_logs', ['notification_type' => 'system.release']);
        $this->assertSame(0, SystemRelease::where('status', 'succeeded')->count());
    }

    public function test_nested_artisan_failure_is_not_reported_as_success(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor();
        $release = app(SystemReleaseService::class)->create($actor, '2.1.0', 'Test');
        Artisan::shouldReceive('call')->once()->andReturnUsing(function () {
            \Illuminate\Support\Facades\Event::dispatch(new \Illuminate\Console\Events\CommandFinished(
                'cache:clear', new \Symfony\Component\Console\Input\ArrayInput([]),
                new \Symfony\Component\Console\Output\BufferedOutput(), 1
            ));
            return 0;
        });
        $this->actingAs($actor)->postJson(route('management.releases.step', $release), ['step' => 0])
            ->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('steps.0.exit_code', 1);
    }

    public function test_claimed_step_cannot_be_executed_again_and_other_user_cannot_invoke_it(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor();
        $release = app(SystemReleaseService::class)->create($actor, '3.0.0', 'Test');
        $steps = $release->steps;
        $steps[0]['status'] = 'running';
        $release->update(['status' => 'running', 'steps' => $steps]);
        Artisan::shouldReceive('call')->never();
        $this->actingAs($actor)->postJson(route('management.releases.step', $release), ['step' => 0])->assertStatus(409);
        $other = $this->actor('superadmin', ['email' => 'other@example.test', 'mobile' => '09120000002']);
        $this->actingAs($other)->postJson(route('management.releases.step', $release), ['step' => 0])->assertForbidden();
    }
}
