<?php

namespace Tests\Feature\Web;

use App\Models\Role;
use App\Models\UserRoleAssignment;
use App\Services\Subscriptions\SubscriptionService;
use Database\Seeders\RoleMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

class ManagementSubscriptionPageTest extends TestCase
{
    use RefreshDatabase, CreatesBuildingDomainData;

    private function actor(string $role)
    {
        $user = $this->createUser(['mobile_verified_at' => now()]);
        UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::where('name', $role)->value('id'), 'is_active' => true]);
        return $user;
    }

    public function test_admin_can_discover_activate_suspend_and_reactivate_building_subscription(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $building = $this->createBuildingGraph()['building'];
        $this->actingAs($this->actor('superadmin'));
        $this->get('/management/operations')->assertOk()->assertSee('مدیریت اشتراک ساختمان‌ها');
        $this->get('/management/operations/subscriptions')->assertRedirect(route('management.subscriptions.index'));
        $this->get('/management/subscriptions')->assertOk()->assertSee('name="starts_at"', false);
        $service = app(SubscriptionService::class);
        $plan = $service->current($building)->plan;
        $data = ['plan_id' => $plan->id, 'starts_at' => today()->toDateString(), 'duration_days' => 60, 'grace_days' => 0];
        $this->post(route('management.subscriptions.activate', $building), $data)->assertSessionHasNoErrors()->assertRedirect();
        $subscription = $service->usable($building);
        $this->assertNotNull($subscription);
        $this->assertTrue($subscription->expires_at->equalTo(today()->addDays(60)));
        $this->post(route('management.subscriptions.suspend', $subscription))->assertRedirect();
        $this->assertNull($service->usable($building));
        $this->post(route('management.subscriptions.activate', $building), $data)->assertSessionHasNoErrors();
        $this->assertNotNull($service->usable($building));
        $this->post(route('management.subscriptions.activate', $building), [...$data, 'duration_days' => -1])->assertSessionHasErrors('duration_days');
    }

    public function test_building_manager_cannot_view_or_modify_subscription_even_via_direct_urls(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $building = $this->createBuildingGraph()['building'];
        $subscription = app(SubscriptionService::class)->current($building);
        $this->actingAs($this->actor('building_manager'));
        $this->get('/management/operations')->assertOk()->assertDontSee('مدیریت اشتراک ساختمان‌ها');
        $this->get('/management/subscriptions')->assertForbidden();
        $this->get('/management/operations/subscriptions')->assertForbidden();
        $this->post(route('management.subscriptions.activate', $building), ['plan_id' => $subscription->plan_id])->assertForbidden();
        foreach (['renew', 'suspend', 'cancel'] as $action) {
            $this->post(route('management.subscriptions.'.$action, $subscription))->assertForbidden();
        }
        $this->assertTrue($subscription->fresh()->isUsable());
    }
}
