<?php

namespace App\Services\Wallet;

use App\Models\Building;
use App\Models\User;
use App\Models\WalletCashDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Historical wallet adjustments remain readable; new cash records belong to the fund. */
final class WalletCashDocumentService
{
    public function post(Building $building, User $actor, array $data, ?UploadedFile $image = null): WalletCashDocument
    {
        throw ValidationException::withMessages(['cash_document' => 'واریزی نقدی و کارت‌به‌کارت را در صندوق ساختمان ثبت کنید.']);
    }
}
