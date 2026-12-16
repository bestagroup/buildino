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

    public function test_empty_building_is_removed_with_provisioned_records_only(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $other = $this->createBuildingGraph()['building'];
        $building = $other->replicate();
        $building->code = 'EMPTY';
        $building->save();
        $manager = $this->createUser();
        UserRoleAssignment::create(['user_id' => $manager->id, 'role_id' => Role::whereName('building_manager')->value('id'),
            'scope_type' => $building->getMorphClass(), 'scope_id' => $building->id, 'is_active' => true]);
        $this->actingAs($this->actor('superadmin'))->delete(route('management.subscriptions.destroy', $building))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('buildings', ['id' => $building->id]);
        $this->assertDatabaseMissing('wallets', ['owner_type' => $building->getMorphClass(), 'owner_id' => $building->id]);
        $this->assertDatabaseHas('users', ['id' => $manager->id]);
        $this->assertDatabaseHas('buildings', ['id' => $other->id]);
    }

    public function test_structure_requires_more_than_one_month_after_latest_visit_or_change(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $this->travelTo(now()->setDate(2026, 1, 31)->startOfDay());
        ['building' => $building, 'unit' => $unit] = $this->createBuildingGraph();
        $this->actingAs($this->actor('superadmin'));
        $url = route('management.subscriptions.destroy', $building);
        $this->travelTo(now()->addMonthNoOverflow());
        $this->delete($url)->assertSessionHasErrors('building');
        $this->travel(1)->day();
        $this->get('/management?building_id='.$building->id)->assertOk();
        $this->assertNotNull($building->fresh()->last_visited_at);
        $this->delete($url)->assertSessionHasErrors('building');
        $this->travel(32)->days();
        $unit->update(['area' => 130]);
        $this->delete($url)->assertSessionHasErrors('building');
        $this->travel(32)->days();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('units', ['id' => $unit->id]);
        $this->assertDatabaseMissing('buildings', ['id' => $building->id]);
    }

    public function test_archiving_hides_units_and_scopes_and_only_admin_can_restore(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        ['building' => $building, 'unit' => $unit] = $this->createBuildingGraph();
        $resident = $this->createUser(['mobile_verified_at' => now()]);
        $admin = $this->actor('superadmin');
        $assignment = UserRoleAssignment::create(['user_id' => $resident->id, 'role_id' => Role::whereName('building_manager')->value('id'),
            'scope_type' => $building->getMorphClass(), 'scope_id' => $building->id, 'is_active' => true]);
        \App\Models\UnitOwnership::create(['user_id' => $resident->id, 'unit_id' => $unit->id,
            'starts_at' => today(), 'is_active' => true, 'ownership_percentage' => 100, 'created_by' => $admin->id]);
        $url = route('management.subscriptions.destroy', $building);
        $restore = route('management.subscriptions.restore', $building->id);
        $this->actingAs($resident)->delete($url)->assertForbidden();
        $this->actingAs($admin)->delete($url)->assertSessionHasErrors('building');
        $this->travelTo(now()->addMonthsNoOverflow(3));
        $this->delete($url)->assertSessionHasErrors('building');
        $this->travel(1)->day();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($building);
        $this->assertNull(\App\Models\Unit::find($unit->id));
        $this->assertNull(UserRoleAssignment::find($assignment->id));
        $this->assertDatabaseHas('unit_ownerships', ['unit_id' => $unit->id]);
        $this->get('/management/subscriptions')->assertSee('بازگردانی ساختمان')->assertSee($building->code);
        $this->actingAs($this->actor('building_manager'))->post($restore)->assertForbidden();
        $this->actingAs($admin)->post($restore)->assertSessionHasNoErrors();
        $this->assertNotNull(\App\Models\Unit::find($unit->id));
        $this->assertNotNull(UserRoleAssignment::find($assignment->id));
        $this->delete($url)->assertSessionHasErrors('building');
    }

    public function test_an_old_unoccupied_structure_with_wallet_balance_is_preserved(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        ['building' => $building, 'unit' => $unit] = $this->createBuildingGraph();
        $unit->wallets()->update(['balance' => 50]);
        $this->travel(120)->days();
        $this->actingAs($this->actor('superadmin'))->delete(route('management.subscriptions.destroy', $building))->assertSessionHasErrors('building');
        $this->assertSame(50, $unit->wallets()->firstOrFail()->balance);
        $this->assertNotNull($building->fresh());
    }

    public function test_resident_dashboard_records_visits_only_for_its_buildings(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $resident = $this->createUser(['mobile_verified_at' => now()]);
        $outside = $this->createBuildingGraph()['building'];
        $linked = [];
        foreach (range(1, 2) as $index) {
            ['unit' => $unit, 'building' => $building] = $this->createBuildingGraph();
            $linked[] = $building;
            \App\Models\UnitOccupancy::create(['user_id' => $resident->id, 'unit_id' => $unit->id,
                'starts_at' => today(), 'is_active' => true, 'occupancy_type' => 'tenant', 'created_by' => $resident->id]);
        }
        $this->travel(100)->days();
        $this->actingAs($resident)->get('/portal/resident')->assertOk();
        $this->assertNull($outside->fresh()->last_visited_at);
        foreach ($linked as $building) {
            $this->assertNotNull($building->fresh()->last_visited_at);
            $this->actingAs($this->actor('superadmin'))->delete(route('management.subscriptions.destroy', $building))->assertSessionHasErrors('building');
        }
    }

    public function test_direct_building_api_cannot_bypass_inactivity_rules(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $building = $this->createBuildingGraph()['building'];
        \Laravel\Sanctum\Sanctum::actingAs($this->actor('superadmin'));
        $this->deleteJson('/api/v1/buildings/'.$building->id)->assertUnprocessable();
        $this->assertNotNull($building->fresh());
    }
}
