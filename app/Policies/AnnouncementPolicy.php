<?php

namespace App\Policies;

use App\Models\Building;
use App\Models\User;
use App\Services\Security\BuildingPermissionScopeService;
use Illuminate\Database\Eloquent\Model;

class AnnouncementPolicy extends BasePolicy
{
    protected function permissionPrefix(): string
    {
        return 'announcements';
    }

    public function viewAny(User $user): bool
    {
        return $this->permissions->allowsAnyScope($user, 'announcements.view');
    }

    public function create(User $user, ?Building $building = null): bool
    {
        return $this->allowsBuilding($user, 'create', $building?->getKey());
    }

    public function view(User $user, Model $model): bool
    {
        return $this->allowsBuilding($user, 'view', $model->building_id);
    }

    public function update(User $user, Model $model): bool
    {
        return $this->allowsBuilding($user, 'update', $model->building_id);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->allowsBuilding($user, 'delete', $model->building_id);
    }

    private function allowsBuilding(User $user, string $action, ?int $buildingId): bool
    {
        $ids = app(BuildingPermissionScopeService::class)->buildingIds($user, $this->permission($action));

        return $ids === null || ($buildingId !== null && in_array($buildingId, $ids, true));
    }
}
