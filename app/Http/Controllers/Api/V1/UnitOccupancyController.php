<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\UnitOccupancy\AssignUnitOccupancy;
use App\Actions\UnitOccupancy\EndUnitOccupancy;
use App\Http\Controllers\Controller;
use App\Http\Requests\EndUnitOccupancyRequest;
use App\Http\Requests\StoreUnitOccupancyRequest;
use App\Http\Requests\UpdateUnitOccupancyRequest;
use App\Http\Resources\V1\UnitOccupancyResource;
use App\Models\Unit;
use App\Models\UnitOccupancy;
use App\Services\OccupancyService;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UnitOccupancyController extends Controller
{
    public function index(
        Request $request,
        Unit $unit,
        PermissionChecker $permissions
    ): AnonymousResourceCollection {
        $building = $this->resolveBuilding($unit);

        abort_unless(
            $building
            && $permissions->allows(
                $request->user(),
                'unit-occupancies.view',
                $building
            ),
            403
        );

        $query = $unit->unitOccupancies()
            ->with([
                'user:id,first_name,last_name,mobile,email,is_active,is_blocked,mobile_verified_at,email_verified_at',
                'unit:id,floor_id,unit_number,title,resident_count',
                'unit.unitOwnerships:id,unit_id,user_id,is_active,starts_at,ends_at',
            ]);

        if ($request->has('is_active')) {
            $query->where(
                'is_active',
                $request->boolean('is_active')
            );
        }

        if ($type = $request->query('occupancy_type')) {
            $query->where(
                'occupancy_type',
                $type
            );
        }

        $perPage = min(
            max($request->integer('per_page', 20), 1),
            100
        );

        return UnitOccupancyResource::collection(
            $query
                ->orderByDesc('is_active')
                ->orderByDesc('is_primary')
                ->latest('id')
                ->paginate($perPage)
                ->withQueryString()
        );
    }

    public function store(
        StoreUnitOccupancyRequest $request,
        Unit $unit,
        AssignUnitOccupancy $action,
        PermissionChecker $permissions
    ) {
        $building = $this->resolveBuilding($unit);

        abort_unless(
            $building
            && $permissions->allows(
                $request->user(),
                'unit-occupancies.create',
                $building
            ),
            403
        );

        $occupancy = $action->execute(
            [
                ...$request->validated(),
                'unit_id' => $unit->getKey(),
            ],
            $request->user()
        );

        $occupancy->load([
            'user:id,first_name,last_name,mobile,email,is_active,is_blocked,mobile_verified_at,email_verified_at',
            'unit:id,floor_id,unit_number,title,resident_count',
            'unit.unitOwnerships:id,unit_id,user_id,is_active,starts_at,ends_at',
        ]);

        return (new UnitOccupancyResource($occupancy))
            ->response()
            ->setStatusCode(201);
    }

    public function show(
        UnitOccupancy $unitOccupancy
    ): UnitOccupancyResource {
        $this->authorize(
            'view',
            $unitOccupancy
        );

        $unitOccupancy->load([
            'user:id,first_name,last_name,mobile,email,is_active,is_blocked,mobile_verified_at,email_verified_at',
            'unit:id,floor_id,unit_number,title,resident_count',
            'unit.unitOwnerships:id,unit_id,user_id,is_active,starts_at,ends_at',
        ]);

        return new UnitOccupancyResource(
            $unitOccupancy
        );
    }

    public function update(
        UpdateUnitOccupancyRequest $request,
        UnitOccupancy $unitOccupancy,
        OccupancyService $service
    ): UnitOccupancyResource {
        $this->authorize(
            'update',
            $unitOccupancy
        );

        $unitOccupancy = $service->update(
            $unitOccupancy,
            $request->validated()
        );

        $unitOccupancy->load([
            'user:id,first_name,last_name,mobile,email,is_active,is_blocked,mobile_verified_at,email_verified_at',
            'unit:id,floor_id,unit_number,title,resident_count',
            'unit.unitOwnerships:id,unit_id,user_id,is_active,starts_at,ends_at',
        ]);

        return new UnitOccupancyResource(
            $unitOccupancy
        );
    }

    public function departureDebt(\Illuminate\Http\Request $request, UnitOccupancy $unitOccupancy): \Illuminate\Http\JsonResponse
    {
        $this->authorize('update', $unitOccupancy);
        $data = $request->validate(['ends_at' => ['required', 'date']]);
        $date = \Carbon\CarbonImmutable::parse($data['ends_at'])->toDateString();
        $building = $unitOccupancy->unit->floor->block->building;
        $periods = \App\Models\ChargePeriod::query()->where('building_id', $building->id)
            ->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->where('status', '!=', 'cancelled')->get();
        $rows = $periods->map(function ($period) use ($unitOccupancy) {
            $issued = in_array($period->status->value, ['issued', 'closed'], true);
            $amount = $issued
                ? $period->unitInvoices()->where('unit_id', $unitOccupancy->unit_id)->whereIn('status', ['issued', 'partial', 'overdue'])->sum('outstanding_amount')
                : $period->chargeCalculations()->where('unit_id', $unitOccupancy->unit_id)->sum('calculated_amount');
            return ['title' => $period->title, 'amount' => (int) $amount, 'is_final' => $issued];
        });
        return response()->json(['data' => ['periods' => $rows, 'currency' => $building->currency,
            'message' => 'بدهی به واحد تعلق دارد؛ ثبت پایان سکونت به معنی تسویه حساب نیست.']]);
    }

    public function end(
        EndUnitOccupancyRequest $request,
        UnitOccupancy $unitOccupancy,
        EndUnitOccupancy $action
    ): UnitOccupancyResource {
        $this->authorize(
            'update',
            $unitOccupancy
        );

        $unitOccupancy = $action->execute(
            $unitOccupancy,
            $request->user(),
            $request->validated('ends_at')
        );

        $unitOccupancy->load([
            'user:id,first_name,last_name,mobile,email,is_active,is_blocked,mobile_verified_at,email_verified_at',
            'unit:id,floor_id,unit_number,title,resident_count',
            'unit.unitOwnerships:id,unit_id,user_id,is_active,starts_at,ends_at',
        ]);

        return new UnitOccupancyResource(
            $unitOccupancy
        );
    }

    private function resolveBuilding(Unit $unit)
    {
        $unit->loadMissing(
            'floor.block.building'
        );

        return $unit->floor?->block?->building;
    }
}
