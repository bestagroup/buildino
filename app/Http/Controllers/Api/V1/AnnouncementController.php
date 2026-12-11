<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Announcement\CreateAnnouncement;
use App\Actions\Announcement\UpdateAnnouncement;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAnnouncementRequest;
use App\Http\Requests\UpdateAnnouncementRequest;
use App\Models\Announcement;
use App\Models\Building;
use App\Services\Security\BuildingPermissionScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementController extends Controller
{
    public function index(Request $request, BuildingPermissionScopeService $scopes): JsonResponse
    {
        $this->authorize('viewAny', Announcement::class);

        $filters = $request->validate(['building_id' => ['nullable', 'integer', 'exists:buildings,id']]);
        $ids = $scopes->buildingIds($request->user(), 'announcements.view');
        $items = Announcement::query()
            ->with('building:id,title')
            ->when($ids !== null, fn ($query) => $query->whereIn('building_id', $ids ?? []))
            ->when($filters['building_id'] ?? null, fn ($query, $id) => $query->where('building_id', $id))
            ->latest('id')
            ->paginate(min(max((int) $request->integer('per_page', 20), 1), 100));

        return response()->json($items);
    }

    public function store(StoreAnnouncementRequest $request, CreateAnnouncement $action): JsonResponse
    {
        $data = $request->validated();
        $building = isset($data['building_id']) ? Building::query()->findOrFail($data['building_id']) : null;
        $this->authorize('create', [Announcement::class, $building]);
        $model = $action->execute($data + ['created_by' => $request->user()->getKey()]);

        return response()->json(['data' => $model], 201);
    }

    public function show(Announcement $announcement): JsonResponse
    {
        $this->authorize('view', $announcement);
        return response()->json(['data' => $announcement]);
    }

    public function update(UpdateAnnouncementRequest $request, Announcement $announcement, UpdateAnnouncement $action): JsonResponse
    {
        $this->authorize('update', $announcement);
        return response()->json(['data' => $action->execute($announcement, $request->validated())]);
    }

    public function publish(Request $request, Announcement $announcement, \App\Services\Announcements\PublishAnnouncement $publisher): JsonResponse
    {
        $this->authorize('update', $announcement);
        $data = $request->validate(['block_id' => ['nullable', 'integer']]);
        $publisher->execute($announcement, $data['block_id'] ?? null);
        return $this->deliveryReport($announcement);
    }

    public function deliveryReport(Announcement $announcement): JsonResponse
    {
        $this->authorize('view', $announcement);
        $rows = \Illuminate\Support\Facades\DB::table('announcement_deliveries as d')
            ->join('units as u', 'u.id', '=', 'd.unit_id')->leftJoin('notification_logs as n', 'n.id', '=', 'd.notification_log_id')
            ->where('d.announcement_id', $announcement->id)->select('u.id', 'u.unit_number')
            ->selectRaw('COUNT(d.user_id) as recipients, COUNT(n.id) as delivered, MIN(n.read_at) as read_at')->groupBy('u.id', 'u.unit_number')->get();
        return response()->json(['data' => $rows]);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        $this->authorize('delete', $announcement);
        \Illuminate\Support\Facades\DB::transaction(function () use ($announcement): void {
            $announcement = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            if (\Illuminate\Support\Facades\DB::table('announcement_deliveries')->where('announcement_id', $announcement->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['announcement' => ['سوابق اطلاعیه منتشرشده قابل حذف نیست.']]);
            }
            $announcement->delete();
        });
        return response()->json(status: 204);
    }
}
