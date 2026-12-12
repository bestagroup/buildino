<?php

namespace Tests\Feature\Web;

use App\Models\Permission;
use App\Models\Role;
use App\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

class ManagementUiUxAccessTest extends TestCase
{
    use RefreshDatabase;
    use CreatesBuildingDomainData;

    public function test_management_processes_have_separate_sidebar_links(): void
    {
        $graph = $this->createBuildingGraph();
        $manager = $this->createUser();
        $resources = ['ownerships', 'occupancies', 'invitations', 'guest-visits', 'facilities', 'reservations', 'charge-formulas', 'charge-periods'];
        $permissions = array_map(fn (string $key): string => config("management_crud.resources.$key.permission"), $resources);
        $this->grant($manager->id, ['reports.dashboard.view', ...$permissions], $graph['building']);

        $response = $this->actingAs($manager, 'web')->get('/management')->assertOk();
        foreach ($resources as $resource) {
            $response->assertSee('data-nav-key="'.$resource.'"', false);
            $response->assertSee(route('management.operations.show', $resource), false);
        }
    }

    #[DataProvider('limitedNavigationResources')]
    public function test_sidebar_links_match_the_accessible_process(string $resource): void
    {
        $graph = $this->createBuildingGraph();
        $manager = $this->createUser();
        $this->grant($manager->id, [
            'reports.dashboard.view', config("management_crud.resources.$resource.permission"),
        ], $graph['building']);

        $response = $this->actingAs($manager, 'web')->get('/management')->assertOk();
        $response->assertSee('data-nav-key="'.$resource.'"', false);
        foreach (['ownerships', 'occupancies', 'invitations', 'guest-visits', 'facilities', 'reservations', 'charge-formulas', 'charge-periods'] as $other) {
            if ($other !== $resource) {
                $response->assertDontSee('data-nav-key="'.$other.'"', false);
            }
        }
        $response->assertDontSee('data-nav-key="finance"', false);
    }

    public static function limitedNavigationResources(): array
    {
        return [['ownerships'], ['invitations'], ['reservations'], ['charge-formulas'], ['charge-periods']];
    }

    public function test_invitation_page_reuses_crud_with_a_separate_inline_editor(): void
    {
        $graph = $this->createBuildingGraph();
        $manager = $this->createUser();
        $this->grant($manager->id, ['reports.dashboard.view', 'unit-invitations.view', 'unit-invitations.create'], $graph['building']);

        $this->actingAs($manager, 'web')->get('/management/operations/invitations')
            ->assertOk()
            ->assertSee('data-invitation-location', false)
            ->assertSee('data-invitation-directory', false)
            ->assertSee('data-inline-editor', false)
            ->assertSee('buildino-invitations.js', false)
            ->assertSee('دعوت جدید')
            ->assertDontSee('crud-sibling-nav', false);
    }

    public function test_structure_pages_share_the_new_interface_and_scope_contexts_and_actions(): void
    {
        // Simulate a server whose cached rollout list predates blocks/floors/units.
        config(['management_ui.inertia_resources' => ['complexes', 'buildings']]);
        $inside = $this->createBuildingGraph();
        $outside = $this->createBuildingGraph();
        $manager = $this->createUser();
        $this->grant($manager->id, ['reports.dashboard.view', 'buildings.view', 'buildings.update', 'blocks.view', 'blocks.create', 'floors.view', 'units.view'], $inside['building']);
        $this->actingAs($manager, 'web');
        $this->get('/management/operations/buildings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('management/operations/Resource')
            ->where('structureUi.abilities.'.$inside['building']->id.'.update', true)
            ->missing('structureUi.abilities.'.$outside['building']->id)
            ->where('structureUi.canCreate', false));
        foreach (['blocks', 'floors', 'units'] as $resource) {
            $this->get('/management/operations/'.$resource)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('management/operations/Resource')
                ->where('resourceKey', $resource)
                ->has('structureUi.hierarchy.buildings', 1)
                ->where('structureUi.hierarchy.buildings.0.id', $inside['building']->id)
                ->has('structureUi.contexts', 1)
                ->where('structureUi.contexts.0.building_id', $inside['building']->id)
                ->where('structureUi.contexts.0.create', $resource === 'blocks')
                ->where('structureUi.contexts.0.delete', false));
        }
        $emptyBlock = $inside['building']->blocks()->create(['title' => 'بلوک بدون طبقه', 'sort_order' => 1, 'is_active' => true]);
        $this->get('/management/operations/units?building_id='.$inside['building']->id.'&block_id='.$emptyBlock->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('management/operations/Resource')
                ->has('structureUi.contexts', 1)
                ->has('structureUi.hierarchy.blocks', 2)
                ->where('structureUi.hierarchy.blocks.1.id', $emptyBlock->id));
    }

    public function test_scoped_building_manager_sees_building_navigation_but_not_global_user_admin(): void
    {
        $graph =
            $this->createBuildingGraph();

        $manager =
            $this->createUser();

        $this->grant(
            $manager->id,
            [
                'reports.dashboard.view',
                'buildings.view',
                'blocks.view',
                'floors.view',
                'units.view',
                'facility-reservations.view',
                'invoices.view',
            ],
            $graph['building']
        );

        $this->actingAs(
            $manager,
            'web'
        );

        $this->get(
            '/management'
        )
            ->assertOk()
            ->assertSee(
                'ساختار ساختمان'
            )
            ->assertSee(
                'مالی و کیف پول'
            )
            ->assertDontSee(
                'کاربران و دسترسی'
            )
            ->assertSee(
                'ساختمان '
                . $graph[
                    'building'
                ]->title
            );

        $this->get(
            '/management/operations/buildings'
        )
            ->assertOk();

        $this->get(
            '/management/operations/users'
        )
            ->assertForbidden();
    }

    public function test_global_administrator_sees_user_access_navigation_and_role_scope_identity(): void
    {
        $this->createBuildingGraph();

        $admin =
            $this->createUser();

        $this->grant(
            $admin->id,
            [
                'reports.platform.view',
                'users.view',
                'users.create',
                'users.update',
                'users.delete',
                'complexes.view',
                'buildings.view',
                'system.health.view',
            ],
            null
        );

        $this->actingAs(
            $admin,
            'web'
        );

        $this->get(
            '/management/operations'
        )
            ->assertOk()
            ->assertSee(
                'کاربران و دسترسی'
            )
            ->assertSee(
                'دسترسی سراسری'
            )
            ->assertSee(
                'کاربران'
            );

        $this->get(
            '/management/operations/users'
        )
            ->assertOk();
    }

    public function test_building_manager_sidebar_shows_only_general_links_without_revoking_operations(): void
    {
        $graph = $this->createBuildingGraph();
        $manager = $this->createUser();
        $this->grant($manager->id, [
            'reports.dashboard.view', 'reports.financial.view',
            'buildings.view', 'units.view', 'users.view',
            'invoices.view', 'unit-occupancies.view',
        ], $graph['building']);
        UserRoleAssignment::query()->where('user_id', $manager->id)
            ->firstOrFail()->role->update(['name' => 'building_manager']);

        $response = $this->actingAs($manager, 'web')->get('/management')->assertOk();
        preg_match('/<nav class="sidebar__nav">(.*?)<\/nav>/s', $response->getContent(), $match);
        $this->assertNotEmpty($match);
        preg_match_all('/data-nav-key="([^"]+)"/', $match[1], $keys);
        $this->assertEqualsCanonicalizing(['dashboard', 'operations', 'at-a-glance'], $keys[1]);
        $this->assertStringNotContainsString('data-nav-group="building"', $match[1]);
        $this->get('/management/operations')->assertOk();
        $this->get('/management/operations/occupancies')->assertOk();
        $this->get('/management/operations/users')->assertOk();
    }

    public function test_content_workspace_shares_navigation_and_limits_buildings_and_actions(): void
    {
        $graph = $this->createBuildingGraph();
        $outside = $this->createBuildingGraph();
        $manager = $this->createUser();
        $keys = ['announcements', 'documents', 'meeting-minutes', 'notification-preferences'];
        $this->grant($manager->id, ['reports.dashboard.view', 'announcements.view', 'announcements.create',
            'documents.view', 'documents.create', 'meeting-minutes.view', 'meeting-minutes.create'], $graph['building']);
        $this->actingAs($manager, 'web');
        foreach ($keys as $key) {
            $response = $this->get("/management/operations/$key")->assertOk();
            $response->assertInertia(fn (Assert $page) => $page->component('management/content/Workspace')
                ->where('resourceKey', $key)->has('workspace.navigation', 4)
                ->has('workspace.buildings', $key === 'notification-preferences' ? 0 : 1)
                ->has('workspace.units', $key === 'documents' ? 1 : 0));
            if ($key !== 'notification-preferences') {
                $response->assertInertia(fn (Assert $page) => $page
                    ->where('workspace.buildings.0.id', $graph['building']->id)
                    ->where('workspace.buildings.0.abilities.create', true)
                    ->where('workspace.buildings.0.abilities.update', false));
                $this->getJson("/api/v1/$key?building_id=".$outside['building']->id)->assertOk()->assertJsonCount(0, 'data');
            }
        }
    }

    public function test_announcement_navigation_supports_scoped_api_permission(): void
    {
        $graph = $this->createBuildingGraph();
        $manager = $this->createUser();
        $this->grant($manager->id, ['reports.dashboard.view', 'announcements.view'], $graph['building']);

        $this->actingAs($manager, 'web')->get('/management/operations')
            ->assertOk()->assertViewHas('groups', fn ($groups) => collect($groups)->pluck('resources')->flatten(1)->contains('key', 'announcements'));
        $this->get('/management/operations/announcements')->assertOk();
        $this->getJson('/api/v1/announcements')->assertOk();

    }

    public function test_global_announcement_permission_keeps_page_and_api_available(): void
    {
        $administrator = $this->createUser();
        $this->grant($administrator->id, ['reports.dashboard.view', 'announcements.view'], null);
        $this->actingAs($administrator, 'web')->get('/management/operations')
            ->assertOk()->assertSee(route('management.operations.show', 'announcements'), false);
        $this->get('/management/operations/announcements')->assertOk();
        $this->getJson('/api/v1/announcements')->assertOk();
    }

    public function test_announcements_are_isolated_and_cannot_be_moved_between_buildings(): void
    {
        $building = $this->createBuildingGraph()['building'];
        $other = $this->createBuildingGraph()['building'];
        $manager = $this->createUser();
        $this->grant($manager->id, ['announcements.view', 'announcements.create', 'announcements.update', 'announcements.delete'], $building);
        $foreign = \App\Models\Announcement::query()->create(['building_id' => $other->id, 'title' => 'Private', 'content' => 'Other building']);
        $global = \App\Models\Announcement::query()->create(['title' => 'Global', 'content' => 'Platform']);
        $this->actingAs($manager, 'web');
        $payload = ['title' => 'Notice', 'content' => 'Building notice'];
        $this->postJson('/api/v1/announcements', $payload)->assertForbidden();
        $this->postJson('/api/v1/announcements', $payload + ['building_id' => $other->id])->assertForbidden();
        $id = $this->postJson('/api/v1/announcements', $payload + ['building_id' => $building->id])
            ->assertCreated()->assertJsonPath('data.created_by', $manager->id)->json('data.id');
        $this->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        foreach ([$foreign, $global] as $notice) {
            $this->getJson("/api/v1/announcements/{$notice->id}")->assertForbidden();
            $this->patchJson("/api/v1/announcements/{$notice->id}", ['title' => 'Changed'])->assertForbidden();
            $this->deleteJson("/api/v1/announcements/{$notice->id}")->assertForbidden();
        }
        $this->getJson("/api/v1/announcements/{$id}")->assertOk()->assertJsonPath('data.id', $id);
        $this->patchJson("/api/v1/announcements/{$id}", ['building_id' => $other->id])->assertUnprocessable();
        $this->patchJson("/api/v1/announcements/{$id}", ['building_id' => null])->assertUnprocessable();
        $this->patchJson("/api/v1/announcements/{$id}", ['title' => 'Updated'])->assertOk()->assertJsonPath('data.title', 'Updated');
        $this->deleteJson("/api/v1/announcements/{$id}")->assertNoContent();
        $this->assertDatabaseCount('announcements', 2);
    }

    public function test_bill_inquiry_page_shows_only_authorized_buildings(): void
    {
        $building = $this->createBuildingGraph()['building'];
        $this->createBuildingGraph();
        $actor = $this->createUser();
        $this->grant($actor->id, ['reports.dashboard.view', 'building-bills.create'], $building);
        $this->actingAs($actor)->get('/management/operations/bill-inquiry')->assertOk()
            ->assertViewHas('buildings', fn ($items) => $items->count() === 1 && $items->first()->id === $building->id);
        $denied = $this->createUser();
        $this->grant($denied->id, ['reports.dashboard.view'], $building);
        $this->actingAs($denied)->get('/management/operations/bill-inquiry')->assertForbidden();
    }

    public function test_block_publication_is_idempotent_and_reports_unit_reads(): void
    {
        $graph = $this->createBuildingGraph();
        $other = $this->createBuildingGraph();
        $manager = $this->createUser();
        $resident = $this->createUser();
        $this->grant($manager->id, ['announcements.view', 'announcements.update'], $graph['building']);
        \App\Models\UnitOwnership::create(['unit_id'=>$graph['unit']->id,'user_id'=>$resident->id,'ownership_percentage'=>100,'is_active'=>true,'starts_at'=>today()]);
        $notice = \App\Models\Announcement::create(['building_id'=>$graph['building']->id,'title'=>'Water','content'=>'Water outage','is_active'=>true]);
        $this->actingAs($manager)->postJson("/api/v1/announcements/{$notice->id}/publish", ['block_id'=>$other['block']->id])->assertForbidden();
        $this->postJson("/api/v1/announcements/{$notice->id}/publish", ['block_id'=>$graph['block']->id])->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/announcements/{$notice->id}/publish", ['block_id'=>$graph['block']->id])->assertOk();
        $this->assertDatabaseCount('announcement_deliveries', 1);
        $delivery = \Illuminate\Support\Facades\DB::table('announcement_deliveries')->first();
        $this->assertNotNull($delivery->notification_log_id);
        $this->actingAs($resident)->postJson("/api/v1/notifications/{$delivery->notification_log_id}/read")->assertOk();
        $response = $this->actingAs($manager)->getJson("/api/v1/announcements/{$notice->id}/deliveries")->assertOk();
        $this->assertNotNull($response->json('data.0.read_at'));
        $this->patchJson("/api/v1/announcements/{$notice->id}", ['title'=>'Changed'])->assertUnprocessable();
    }

    public function test_departure_warning_returns_unit_debt_and_is_scoped(): void
    {
        $graph = $this->createBuildingGraph();
        $actor = $this->createUser();
        $resident = $this->createUser();
        $this->grant($actor->id, ['unit-occupancies.update'], $graph['building']);
        $occupancy = \App\Models\UnitOccupancy::create(['unit_id'=>$graph['unit']->id,'user_id'=>$resident->id,'occupancy_type'=>'resident','starts_at'=>today(),'is_active'=>true]);
        $period = \App\Models\ChargePeriod::create(['building_id'=>$graph['building']->id,'title'=>'Current','due_date'=>today()->endOfMonth(),'period_start'=>today()->startOfMonth(),'period_end'=>today()->endOfMonth(),'status'=>'issued']);
        $period->unitInvoices()->create(['building_id'=>$graph['building']->id,'unit_id'=>$graph['unit']->id,'invoice_number'=>'DEPARTURE-1','due_date'=>today()->endOfMonth(),'issue_date'=>today(),'total_amount'=>500,'outstanding_amount'=>500,'status'=>'issued']);
        $this->actingAs($actor)->getJson("/api/v1/unit-occupancies/{$occupancy->id}/departure-debt?ends_at=".today()->toDateString())->assertOk()->assertJsonPath('data.periods.0.amount',500);
        $this->assertTrue($occupancy->fresh()->is_active);
        $this->actingAs($resident)->getJson("/api/v1/unit-occupancies/{$occupancy->id}/departure-debt?ends_at=".today()->toDateString())->assertForbidden();
    }

    private function grant(
        int $userId,
        array $permissionNames,
        $scope
    ): void {
        $role =
            Role::query()
                ->create([
                    'name' =>
                        'ui-role-'
                        . uniqid(),
                    'display_name' =>
                        $scope
                            ? 'مدیر ساختمان'
                            : 'مدیر سراسری',
                    'is_system' =>
                        false,
                ]);

        $permissionIds =
            collect(
                $permissionNames
            )
                ->map(
                    function (
                        string $name
                    ): int {
                        return Permission::query()
                            ->firstOrCreate(
                                [
                                    'name' =>
                                        $name,
                                ],
                                [
                                    'display_name' =>
                                        $name,
                                    'module' =>
                                        str(
                                            $name
                                        )
                                            ->before('.')
                                            ->toString(),
                                ]
                            )
                            ->getKey();
                    }
                )
                ->all();

        $role
            ->permissions()
            ->sync(
                $permissionIds
            );

        UserRoleAssignment::query()
            ->create([
                'user_id' =>
                    $userId,
                'role_id' =>
                    $role->getKey(),
                'scope_type' =>
                    $scope
                        ? $scope
                            ->getMorphClass()
                        : null,
                'scope_id' =>
                    $scope
                        ? $scope
                            ->getKey()
                        : null,
                'starts_at' =>
                    now()
                        ->subMinute(),
                'ends_at' =>
                    null,
                'is_active' =>
                    true,
                'assigned_by' =>
                    null,
            ]);
    }
}
