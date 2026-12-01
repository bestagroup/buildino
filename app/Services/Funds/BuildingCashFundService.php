<?php

namespace App\Services\Funds;

use App\Models\Building;
use App\Models\Fund;
use App\Models\FundCashDocument;

final class BuildingCashFundService
{
    public function forBuilding(Building $building): Fund
    {
        return Fund::firstOrCreate([
            'building_id' => $building->id, 'system_key' => 'building_cash',
        ], ['title' => 'صندوق ساختمان', 'is_active' => true]);
    }

    public function balance(Fund $fund): int
    {
        return (int) FundCashDocument::where('fund_id', $fund->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'receipt' THEN amount ELSE -CAST(amount AS SIGNED) END), 0) AS balance")
            ->value('balance');
    }
}
