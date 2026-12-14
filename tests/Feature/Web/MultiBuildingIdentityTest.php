<?php

namespace Tests\Feature\Web;

use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Web\BuildingUserImportService;
use App\Support\Authorization\PermissionChecker;
use Database\Seeders\RoleMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

final class MultiBuildingIdentityTest extends TestCase
{
    use CreatesBuildingDomainData, RefreshDatabase;

    private function manager(array $buildings): User
    {
        $manager = $this->createUser(['mobile_verified_at' => now()]);
        foreach ($buildings as $building) {
            UserRoleAssignment::create([
                'user_id' => $manager->id, 'role_id' => Role::where('name', 'building_manager')->value('id'),
                'scope_type' => $building->getMorphClass(), 'scope_id' => $building->id, 'is_active' => true,
            ]);
        }

        return $manager;
    }

    public function test_admin_assigns_the_same_manager_independently_to_two_buildings(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $admin = $this->createUser(['mobile_verified_at' => now()]);
        UserRoleAssignment::create(['user_id' => $admin->id, 'role_id' => Role::whereName('superadmin')->value('id'), 'is_active' => true]);
        $manager = $this->createUser();
        $role = Role::whereName('building_manager')->value('id');
        $this->actingAs($admin);
        foreach (range(1, 2) as $index) {
            $building = $this->createBuildingGraph()['building'];
            $this->postJson('/management/data/role-assignments', [
                'user_id' => $manager->id, 'role_id' => $role, 'scope_type' => 'building',
                'scope_id' => $building->id, 'is_active' => true,
            ])->assertCreated();
        }
        $this->assertSame(2, $manager->userRoleAssignments()->active()->where('role_id', $role)->distinct()->count('scope_id'));
    }

    public function test_one_login_manages_two_buildings_and_can_own_and_rent_multiple_units(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $a = $this->createBuildingGraph();
        $b = $this->createBuildingGraph();
        $outside = $this->createBuildingGraph();
        $manager = $this->manager([$a['building'], $b['building']]);
        $permissions = app(PermissionChecker::class);
        $this->assertFalse($permissions->allows($manager, 'units.create', $outside['building']));
        $identity = ['first_name' => 'علی', 'last_name' => 'رضایی', 'mobile' => '09123456789'];
        $person = $this->createUser($identity + ['is_active' => true, 'is_blocked' => false]);
        $before = $person->fresh()->getAttributes();
        $extra = $a['unit']->replicate();
        $extra->unit_number = 'A2';
        $extra->save();
        $this->actingAs($manager);
        $this->postJson('/management/data/users', $identity + ['unit_id' => $outside['unit']->id, 'purpose' => 'ownership'])->assertForbidden();
        $this->postJson('/management/data/users', array_replace($identity, ['first_name' => 'اشتباه', 'unit_id' => $a['unit']->id, 'purpose' => 'ownership']))->assertUnprocessable();
        $this->postJson('/management/data/users', $identity)->assertUnprocessable();
        foreach ([$a['unit'], $extra, $b['unit']] as $unit) {
            $this->assertTrue($permissions->allows($manager, 'units.create', $unit->floor->block->building));
            foreach (['ownership', 'occupancy'] as $purpose) {
                $this->actingAs($manager, 'web')->postJson('/management/data/users', array_replace($identity, [
                    'unit_id' => $unit->id, 'purpose' => $purpose, 'mobile' => '+989123456789',
                ]))->assertOk()->assertJsonPath('data.id', $person->id)->assertJsonPath('data.reused', true)
                    ->assertJsonMissingPath('data.email');
                Sanctum::actingAs($manager);
                $owner = $purpose === 'ownership';
                $url = '/api/v1/units/'.$unit->id.($owner ? '/ownerships' : '/occupancies');
                $this->postJson($url, ['user_id' => $person->id, 'starts_at' => today()->toDateString()]
                    + ($owner ? ['ownership_percentage' => 50] : ['occupancy_type' => 'tenant', 'resident_count' => 2]))->assertCreated();
            }
        }
        $this->postJson('/api/v1/units/'.$b['unit']->id.'/ownerships', [
            'user_id' => $person->id, 'ownership_percentage' => 10, 'starts_at' => today()->toDateString(),
        ])->assertUnprocessable();
        $this->assertSame(3, $person->unitOwnershipsAsUser()->count());
        $this->assertSame(3, $person->unitOccupanciesAsUser()->where('occupancy_type', 'tenant')->count());
        $this->assertSame($before, $person->fresh()->getAttributes());
        $this->assertSame(1, User::whereIn('mobile', [$identity['mobile'], '+989123456789'])->count());
        $local = $this->manager([$a['building']]);
        $this->actingAs($local, 'web')->patchJson('/management/data/users/'.$person->id, ['mobile' => '09120007777'])->assertForbidden();
    }

    public function test_import_reuses_same_mobile_across_buildings_and_keeps_each_tenancy(): void
    {
        $this->seed(RoleMatrixSeeder::class);
        $a = $this->createBuildingGraph();
        $b = $this->createBuildingGraph();
        $manager = $this->manager([$a['building'], $b['building']]);
        $import = app(BuildingUserImportService::class);
        foreach ([$a, $b] as $i => $graph) {
            $row = array_combine(BuildingUserImportService::HEADERS, [
                (string) $graph['unit']->id, $graph['unit']->unit_number, 'سارا', 'کریمی',
                $i ? '۰۰۹۸۹۱۲۳۴۵۶۷۸۹' : '09123456789', 'tenant', '2', today()->toDateString(),
            ]);
            $import->commit($graph['building'], $manager, [$row]);
            $import->commit($graph['building'], $manager, [$row]);
        }
        $this->assertSame(2, User::whereMobile('09123456789')->sole()->unitOccupanciesAsUser()->count());
    }
}
