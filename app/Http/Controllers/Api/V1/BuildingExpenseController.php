<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\BuildingExpense\CreateBuildingExpense;
use App\Actions\BuildingExpense\UpdateBuildingExpense;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBuildingExpenseRequest;
use App\Http\Requests\UpdateBuildingExpenseRequest;
use App\Models\Building;
use App\Models\BuildingExpense;
use App\Models\Block;
use App\Models\User;
use App\Services\Security\BuildingExpenseScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BuildingExpenseController extends Controller
{
    public function index(
        Request $request,
        BuildingExpenseScopeService $scope
    ): JsonResponse {
        $this->authorize('viewAny', BuildingExpense::class);
        $request->validate(['building_id' => ['nullable', 'integer', 'min:1']]);

        /** @var User $user */
        $user = $request->user();

        if ($request->boolean('group_by_period')) {
            $request->validate(['building_id' => ['required', 'integer', 'min:1']]);
            $base = $scope->apply(BuildingExpense::query(), $user, 'expenses.view')
                ->where('building_expenses.building_id', $request->integer('building_id'));
            $groups = BuildingExpense::whereIn('building_expenses.id', (clone $base)->select('building_expenses.id'))->leftJoin('expense_period_allocations as allocation', 'allocation.building_expense_id', '=', 'building_expenses.id')
                ->leftJoin('charge_periods as period', 'period.id', '=', 'allocation.charge_period_id')
                ->selectRaw('allocation.charge_period_id as id, period.title, period.period_start, COUNT(*) as document_count, SUM(COALESCE(allocation.amount, building_expenses.amount)) as amount')
                ->groupBy('allocation.charge_period_id', 'period.title', 'period.period_start')
                ->orderByDesc('period.period_start')->paginate(20);
            $groups->setCollection($groups->getCollection()->map(function ($group) use ($base) {
                $records = (clone $base)->with('periodAllocations.chargePeriod:id,title,status')
                    ->when($group->id !== null, fn ($q) => $q->whereHas('periodAllocations', fn ($a) => $a->where('charge_period_id', $group->id)), fn ($q) => $q->doesntHave('periodAllocations'))
                    ->orderBy('id')->get()->map(function ($expense) use ($group) {
                        $expense->setAttribute('period_amount', $group->id === null ? $expense->amount : (int) $expense->periodAllocations->where('charge_period_id', $group->id)->sum('amount'));
                        return $expense;
                    });
                return ['id' => $group->id ?? 'unassigned', 'building_id' => request()->integer('building_id'),
                    'title' => $group->title ?: 'صورتحساب‌های بدون دوره', 'amount' => (int) $group->amount,
                    'document_count' => (int) $group->document_count, 'records' => $records];
            }));
            return response()->json($groups);
        }

        $items = $scope->apply(
            BuildingExpense::query()->with('periodAllocations.chargePeriod:id,title,status'),
            $user,
            'expenses.view'
        )->when($request->filled('building_id'), fn ($query) => $query->where('building_id', $request->integer('building_id')))
            ->latest('id')
            ->paginate(min(max((int) $request->integer('per_page', 20), 1), 100));

        return response()->json($items);
    }

    public function store(StoreBuildingExpenseRequest $request, CreateBuildingExpense $action): JsonResponse
    {
        $data = $request->validated();
        $building = Building::query()->findOrFail(
            $data['building_id']
        );
        $block = isset($data['block_id'])
            ? Block::query()->findOrFail($data['block_id'])
            : null;

        $this->authorize(
            'create',
            [BuildingExpense::class, $building, $block]
        );

        /** @var User $user */
        $user = $request->user();
        $expense = $action->execute($data, $user);

        return response()->json(['data' => $expense], 201);
    }

    public function show(BuildingExpense $expense): JsonResponse
    {
        $this->authorize('view', $expense);
        return response()->json(['data' => $expense]);
    }

    public function update(UpdateBuildingExpenseRequest $request, BuildingExpense $expense, UpdateBuildingExpense $action): JsonResponse
    {
        $this->authorize('update', $expense);
        $data = $request->validated();

        if (array_key_exists('block_id', $data)) {
            $expense->loadMissing('building');
            $targetBlock = $data['block_id'] !== null
                ? Block::query()->findOrFail($data['block_id'])
                : null;

            $this->authorize(
                'create',
                [
                    BuildingExpense::class,
                    $expense->building,
                    $targetBlock,
                ]
            );
        }

        return response()->json([
            'data' => $action->execute(
                $expense,
                $data,
                $request->user()
            ),
        ]);
    }

    public function destroy(BuildingExpense $expense): JsonResponse
    {
        $this->authorize('delete', $expense);
        \Illuminate\Support\Facades\DB::transaction(function () use ($expense): void {
            Building::whereKey($expense->building_id)->lockForUpdate()->firstOrFail();
            $expense = BuildingExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $schedules = app(\App\Services\Charge\BuildingBillScheduleService::class);
            $schedules->assertEditable($expense);
            $schedules->invalidate($expense->periodAllocations()->pluck('charge_period_id'));
            $expense->delete();
        });
        return response()->json(status: 204);
    }
}
