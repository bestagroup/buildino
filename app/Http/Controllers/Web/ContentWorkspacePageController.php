<?php

namespace App\Http\Controllers\Web;

use App\Models\Building;
use App\Models\Unit;
use App\Services\Security\BuildingPermissionScopeService;
use App\Services\Web\ManagementUiContextService;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ContentWorkspacePageController
{
    public function __invoke(Request $request, string $key, array $resource, ManagementUiContextService $ui, PermissionChecker $permissions): Response
    {
        $user = $request->user();
        $visible = $ui->visibleResourceKeys($user);
        $links = collect(config('management_crud.resources'))
            ->filter(fn ($item, $name) => $item['group'] === 'content' && in_array($name, $visible, true))
            ->map(fn ($item, $name) => ['key' => $name, 'title' => $item['title'], 'url' => route('management.operations.show', $name)])
            ->values();

        $buildings = collect();
        if ($key !== 'notification-preferences') {
            $ids = app(BuildingPermissionScopeService::class)->buildingIds($user, $resource['permission']);
            $buildings = Building::query()->when($ids !== null, fn ($query) => $query->whereKey($ids))
                ->when($key === 'announcements', fn ($query) => $query->with('blocks:id,building_id,title'))
                ->orderBy('title')->get(['id', 'title', 'complex_id'])
                ->map(fn ($building) => [
                    'id' => $building->id,
                    'title' => $building->title,
                    'blocks' => $key === 'announcements' ? $building->blocks : [],
                    'abilities' => collect(['create', 'update', 'delete'])->mapWithKeys(fn ($action) => [
                        $action => isset($resource[$action]) && $permissions->allows($user, "$key.$action", $building),
                    ]),
                ]);
        }
        $units = $key !== 'documents' ? [] : Unit::query()
            ->whereHas('floor.block', fn ($query) => $query->whereIn('building_id', $buildings->pluck('id')))
            ->with('floor.block')->orderBy('unit_number')->get(['id', 'floor_id', 'unit_number'])
            ->map(fn ($unit) => [
                'value' => $unit->id, 'building_id' => $unit->floor->block->building_id,
                'label' => $unit->floor->block->title.' / طبقه '.$unit->floor->floor_number.' / واحد '.$unit->unit_number,
            ]);

        return Inertia::render('management/content/Workspace', [
            'resourceKey' => $key, 'resource' => $resource, 'csrfToken' => csrf_token(),
            'workspace' => [
                'navigation' => $links, 'buildings' => $buildings, 'units' => $units,
                'initial' => $request->integer('building_id'), 'timezone' => config('app.timezone'),
                'groups' => [['title' => $resource['description'], 'resources' => $links->pluck('key')]],
            ],
        ]);
    }
}
