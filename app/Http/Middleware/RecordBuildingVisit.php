<?php

namespace App\Http\Middleware;

use App\Models\Building;
use App\Models\Unit;
use App\Services\Security\BuildingAccessService;
use App\Services\Security\BuildingContextResolver;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

final class RecordBuildingVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response->isSuccessful() || ! $request->user()
            || ! $request->is('management', 'management/*', 'portal/*', 'api/v1/*')
            || $request->routeIs('management.subscriptions.*')
            || ($request->isMethod('DELETE') && $request->route()?->uri() === 'api/v1/buildings/{building}')) {
            return $response;
        }

        $view = $response instanceof \Illuminate\Http\Response ? $response->getOriginalContent() : null;
        $data = $view instanceof View ? $view->getData() : [];
        if ($request->is('portal/resident') && isset($data['portalData']['units'])) {
            // These are the authenticated resident's unit cards, supplied by PortalDashboardService.
            $this->record(array_column($data['portalData']['units'], 'building_id'));

            return $response;
        }

        $building = $request->attributes->get('building_context') ?? $data['selectedBuilding'] ?? $data['building'] ?? null;
        if (! ($building instanceof Building)) {
            $unit = $data['selectedUnit'] ?? $data['unit'] ?? null;
            if (! ($unit instanceof Unit) && $request->integer('unit_id') > 0) {
                $unit = Unit::find($request->integer('unit_id'));
            }
            $building = $unit instanceof Unit ? $unit->floor?->block?->building : null;
        }
        if (! $building && ($request->route('building') || $request->route('unit') || $request->integer('building_id') > 0)) {
            $building = app(BuildingContextResolver::class)->resolve($request);
        }

        if (! $building && ! $request->hasAny(['building_id', 'unit_id'])) {
            $building = $request->attributes->get('management_header_building');
        }
        if ($building instanceof Building && app(BuildingAccessService::class)->allows($request->user(), $building)) {
            $this->record([$building->id]);
        }

        return $response;
    }

    private function record(array $ids): void
    {
        if ($ids) {
            $at = now();
            try {
                DB::table('buildings')->whereIn('id', array_unique($ids))->whereNull('deleted_at')
                    ->where(fn ($q) => $q->whereNull('last_visited_at')->orWhere('last_visited_at', '<', $at))
                    ->update(['last_visited_at' => $at]);
            } catch (QueryException $error) {
                // The web-based migration runner must remain reachable during FTP upgrades.
                if (Schema::hasColumn('buildings', 'last_visited_at')) {
                    throw $error;
                }
            }
        }
    }
}
