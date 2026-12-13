<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\BuildingComplexRequest;
use App\Models\Floor;
use App\Models\Unit;
use App\Services\Web\BuildingComplexConnectionService;
use App\Services\Web\BuildingUserImportService;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

final class BuildingSetupActionsController extends Controller
{
    public function standalone(Request $request, \App\Services\Web\SelfRegistrationService $registration,
        \App\Services\System\IranLocations $locations, PermissionChecker $permissions): JsonResponse
    {
        abort_unless($permissions->allowsAnyScope($request->user(), 'blocks.create'), 403);
        $data = $request->validate([
            'token' => 'required|uuid',
            'building_title' => 'required|string|max:255',
            'province' => 'required|string|max:100',
            'city' => 'required|string|max:100',
            'address' => 'nullable|string|max:2000',
            'postal_code' => 'nullable|string|max:20',
            'parking_count' => 'required|integer|min:0|max:65535',
            'storage_count' => 'required|integer|min:0|max:65535',
            'floors_count' => 'required|integer|min:1|max:65535',
            'units_count' => 'required|integer|min:1|max:65535',
        ]);
        abort_unless($locations->cityByName($data['province'], $data['city']), 422);
        $building = $registration->addStandalone($request->user(), $data);

        return response()->json(['data' => $building->only('id', 'complex_id')]);
    }

    public function complete(Request $request, Building $building, PermissionChecker $permissions, BuildingUserImportService $people): JsonResponse
    {
        foreach (['blocks.create', 'floors.create', 'units.create'] as $permission) {
            abort_unless($permissions->allows($request->user(), $permission, $building), 403);
        }
        $data = $request->validate([
            'people' => ['sometimes', 'array', 'list', 'max:4000'],
            'people.*.unit_id' => ['required', 'integer', 'min:1'],
            'people.*.unit_number' => ['required', 'string', 'max:100'],
            'people.*.first_name' => ['required', 'string', 'max:100'],
            'people.*.last_name' => ['required', 'string', 'max:100'],
            'people.*.mobile' => ['required', 'string', 'regex:/^09[0-9]{9}$/'],
            'people.*.relation' => ['required', 'in:owner,resident,owner_resident'],
            'people.*.resident_count' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        DB::transaction(function () use ($building, $request, $data, $people): void {
            $building = Building::query()->lockForUpdate()->findOrFail($building->id);
            $floors = Floor::query()->whereHas('block', fn ($q) => $q->where('building_id', $building->id))->count();
            $units = Unit::query()->whereHas('floor.block', fn ($q) => $q->where('building_id', $building->id))->count();
            abort_unless($floors > 0 && $units > 0, 422, 'ابتدا طبقات و حداقل یک واحد را ثبت کنید.');
            if ($data['people'] ?? []) {
                $rows = array_map(fn (array $row): array => [
                    ...$row, 'resident_count' => $row['resident_count'] ?? '',
                    'starts_at' => today()->toDateString(),
                ], $data['people']);
                $people->commit($building, $request->user(), $rows);
            }
            $building->forceFill(['floors_count' => $floors, 'units_count' => $units, 'setup_completed_at' => now()])->save();
        });
        return response()->json(['completed' => true]);
    }

    public function connect(Request $request, Building $building, BuildingComplexConnectionService $connections): RedirectResponse
    {
        $data = $request->validate(['complex_code' => ['required', 'string', 'max:100']]);
        $connections->request($request->user(), $building, $data['complex_code']);
        return back()->with('status', 'درخواست اتصال ارسال شد؛ تا تأیید مدیر مجتمع، دسترسی شما فقط به بلوک خودتان است.');
    }

    public function review(Request $request, BuildingComplexRequest $connection, BuildingComplexConnectionService $connections): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected,cancelled']]);
        $connections->review($request->user(), $connection, $data['decision']);
        return back()->with('status', 'وضعیت درخواست به‌روزرسانی شد.');
    }
}
