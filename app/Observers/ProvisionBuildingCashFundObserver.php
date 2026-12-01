<?php

namespace App\Observers;

use App\Models\Building;
use App\Services\Funds\BuildingCashFundService;

final class ProvisionBuildingCashFundObserver
{
    public function created(Building $building): void
    {
        app(BuildingCashFundService::class)->forBuilding($building);
    }
}
