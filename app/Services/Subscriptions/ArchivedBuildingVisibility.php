<?php

namespace App\Services\Subscriptions;

use App\Models\Block;
use App\Models\Building;
use App\Models\BuildingSubscription;
use App\Models\Floor;
use App\Models\ManagedUserScope;
use App\Models\Unit;
use App\Models\UnitInvitation;
use App\Models\UnitOccupancy;
use App\Models\UnitOwnership;
use App\Models\UserRoleAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ArchivedBuildingVisibility
{
    // Hide the archived structure without mutating its children's own soft-delete state.
    public static function register(): void
    {
        $buildings = fn () => DB::table('buildings')->select('id')->whereNotNull('deleted_at');
        $blocks = fn () => DB::table('blocks')->select('id')->whereIn('building_id', $buildings());
        $floors = fn () => DB::table('floors')->select('id')->whereIn('block_id', $blocks());
        $units = fn () => DB::table('units')->select('id')->whereIn('floor_id', $floors());

        foreach ([
            Block::class => ['building_id', $buildings],
            BuildingSubscription::class => ['building_id', $buildings],
            Floor::class => ['block_id', $blocks],
            Unit::class => ['floor_id', $floors],
            UnitOwnership::class => ['unit_id', $units],
            UnitOccupancy::class => ['unit_id', $units],
            UnitInvitation::class => ['unit_id', $units],
        ] as $model => [$column, $hidden]) {
            $model::addGlobalScope('visibleBuilding', fn (Builder $query) => $query->whereNotIn($query->qualifyColumn($column), $hidden()));
        }

        foreach ([UserRoleAssignment::class, ManagedUserScope::class] as $model) {
            $model::addGlobalScope('visibleBuilding', function (Builder $query) use ($buildings, $blocks) {
                foreach ([Building::class => $buildings, Block::class => $blocks] as $type => $hidden) {
                    $query->where(fn ($q) => $q->whereNull($q->qualifyColumn('scope_type'))
                        ->orWhere($q->qualifyColumn('scope_type'), '!=', (new $type)->getMorphClass())
                        ->orWhereNotIn($q->qualifyColumn('scope_id'), $hidden()));
                }
            });
        }
    }
}
