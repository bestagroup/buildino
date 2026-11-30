<?php

namespace Tests\Feature\Web;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Web\ManagementUiContextService;
use Database\Seeders\RoleMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

class OperationsIndexVisibilityTest extends TestCase
{
    use RefreshDatabase, CreatesBuildingDomainData;

    private function actor(string $roleName): User
    {
        $user = $this->createUser(['mobile_verified_at' => now()]);
        UserRoleAssignment::create([
            'user_id' => $user->id,
            'role_id' => Role::where('name', $roleName)->value('id'),
            'scope_type' => null, 'scope_id' => null, 'is_active' => true,
        ]);

        return $user;
    }

    public function test_manager_cards_are_hidden_without_changing_permissions_or_direct_pages(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $managerRole = Role::where('name', 'building_manager')->firstOrFail();
        // Include grants normally absent, so every requested presentation rule is exercised.
        $names = collect(config('management_crud.resources'))->pluck('permission')->filter();
        $managerRole->permissions()->syncWithoutDetaching(Permission::whereIn('name', $names)->pluck('id'));
        $before = $managerRole->permissions()->pluck('permissions.id')->all();
        $manager = $this->actor('building_manager');
        $ui = app(ManagementUiContextService::class);
        $response = $this->actingAs($manager)->get('/management/operations')->assertOk();
        $groups = $response->viewData('groups');
        $keys = $groups->flatMap(fn ($group) => collect($group['resources'])->pluck('key'));
        $this->assertFalse($groups->has('structure'));
        $this->assertFalse($groups->has('reports'));
        foreach (config('role_matrix.roles.building_manager.operations_hidden_resources') as $key) {
            $this->assertFalse($keys->contains($key), $key);
            $this->assertTrue($ui->canSeeResource($manager, config("management_crud.resources.$key")), $key.' authorization retained');
        }
        foreach (['facilities', 'reservations', 'support-tickets', 'expenses', 'charge-periods', 'user-import', 'building-staff'] as $key) {
            $this->assertTrue($keys->contains($key), $key);
        }
        $this->assertSame($keys->count(), $response->viewData('resourceCount'));
        foreach (['users', 'units', 'invoice-installments', 'facility-schedules'] as $key) {
            $this->get('/management/operations/'.$key)->assertOk();
        }
        $this->getJson('/management/data/users')->assertOk();
        $this->assertEqualsCanonicalizing($before, $managerRole->permissions()->pluck('permissions.id')->all());
    }

    public function test_superadmin_with_manager_role_keeps_full_operations_index(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor('superadmin');
        UserRoleAssignment::create(['user_id' => $actor->id, 'role_id' => Role::where('name', 'building_manager')->value('id'), 'is_active' => true]);
        $response = $this->actingAs($actor)->get('/management/operations')->assertOk();
        $keys = $response->viewData('groups')->flatMap(fn ($group) => collect($group['resources'])->pluck('key'));
        $ui = app(ManagementUiContextService::class);
        foreach (config('management_crud.resources') as $key => $resource) {
            if (! ($resource['hidden'] ?? false) && $ui->canSeeResource($actor, $resource)) {
                $this->assertTrue($keys->contains($key), $key);
            }
        }
    }

    public function test_inactive_manager_assignment_does_not_hide_another_roles_cards(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $actor = $this->actor('finance_manager');
        UserRoleAssignment::create(['user_id' => $actor->id, 'role_id' => Role::where('name', 'building_manager')->value('id'), 'is_active' => false]);
        $response = $this->actingAs($actor)->get('/management/operations')->assertOk();
        $keys = $response->viewData('groups')->flatMap(fn ($group) => collect($group['resources'])->pluck('key'));
        $this->assertTrue($keys->contains('invoice-installments'));
        $this->assertTrue($keys->contains('loyalty-rewards'));
    }
}
