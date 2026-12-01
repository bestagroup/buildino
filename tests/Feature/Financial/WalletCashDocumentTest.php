<?php

namespace Tests\Feature\Financial;

use App\Contracts\FileScanner;
use App\Enums\FileScanStatus;
use App\Models\BuildingBankAccount;
use App\Models\FundCashDocument;
use App\Models\Unit;
use App\Models\UnitInvoice;
use App\Models\UnitOwnership;
use App\Models\User;
use App\Services\Funds\BuildingCashFundService;
use App\Services\Wallet\WalletService;
use Database\Seeders\AccessScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletCashDocumentTest extends TestCase
{
    use RefreshDatabase;

    private int $accountId;

    private function scenario(): array
    {
        $this->seed(AccessScenarioSeeder::class);
        $manager = User::where('email', 'role.building@buildino.local')->firstOrFail();
        $owner = User::where('email', 'role.owner@buildino.local')->firstOrFail();
        $unit = UnitOwnership::where('user_id', $owner->id)->firstOrFail()->unit;
        $building = $unit->floor->block->building;
        $this->accountId = BuildingBankAccount::create(['building_id' => $building->id, 'account_holder_name' => 'ساختمان', 'iban' => 'IR'.str_repeat('1', 24), 'is_active' => true])->id;
        $this->actingAs($manager);

        return [$manager, $owner, $unit, $building];
    }

    private function data(string $direction, int $amount, string $number, ?int $unit = null): array
    {
        return ['uuid' => (string) Str::uuid(), 'direction' => $direction, 'amount' => $amount, 'document_number' => $number, 'unit_id' => $unit, 'building_bank_account_id' => $this->accountId];
    }

    private function balance($building): int
    {
        $service = app(BuildingCashFundService::class);

        return $service->balance($service->forBuilding($building));
    }

    private function invoice($unit, $building, int $amount): UnitInvoice
    {
        return UnitInvoice::create(['unit_id' => $unit->id, 'building_id' => $building->id,
            'invoice_number' => 'CASH-'.Str::uuid(), 'total_amount' => $amount, 'outstanding_amount' => $amount,
            'paid_amount' => 0, 'issue_date' => today(), 'due_date' => today(), 'status' => 'issued']);
    }

    public function test_building_receipts_and_external_payments_change_only_the_fund_once(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        $this->get(route('management.wallet-cash.index'))->assertOk()->assertSee('صندوق ساختمان');
        $url = route('management.wallet-cash.store', $building);
        $data = $this->data('receipt', 5000, 'R-1');
        $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, $data)->assertSessionHasNoErrors();
        $data['uuid'] = (string) Str::uuid();
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, $this->data('payment', 1200, 'P-1'))->assertSessionHasNoErrors();
        $this->assertSame(3800, $this->balance($building));
        $this->assertSame(0, app(WalletService::class)->walletFor($building)->balance);
        $this->assertSame(0, app(WalletService::class)->walletFor($unit)->balance);
        $this->assertSame(2, FundCashDocument::count());
        $this->assertDatabaseCount('wallet_transfers', 0);
        $this->get(route('management.wallet-cash.index', ['building_id' => $building->id]))->assertOk()->assertSee('P-1');
    }

    public function test_only_selected_invoice_is_reduced_and_changed_replays_are_rejected(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        $selected = $this->invoice($unit, $building, 3000);
        $other = $this->invoice($unit, $building, 4000);
        $url = route('management.wallet-cash.store', $building);
        $data = $this->data('receipt', 1000, 'U-1', $unit->id) + ['settlement_target' => 'invoice:'.$selected->id];
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasNoErrors();
        $data['amount'] = 2000;
        $this->post($url, $data)->assertSessionHasErrors('document_number');
        $this->assertSame(2000, $selected->fresh()->outstanding_amount);
        $this->assertSame(4000, $other->fresh()->outstanding_amount);
        $this->assertSame(1000, $this->balance($building));
        $this->assertSame(0, app(WalletService::class)->walletFor($unit)->balance);
        $this->assertSame(0, app(WalletService::class)->walletFor($building)->balance);
        $this->assertDatabaseCount('wallet_topups', 0);
    }

    public function test_overpayment_and_unit_receipt_without_target_are_rejected(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        $invoice = $this->invoice($unit, $building, 1000);
        $url = route('management.wallet-cash.store', $building);
        $data = $this->data('receipt', 1500, 'OVER', $unit->id);
        $this->post($url, $data)->assertSessionHasErrors('settlement_target');
        $data['settlement_target'] = 'invoice:'.$invoice->id;
        $this->post($url, $data)->assertSessionHasErrors('amount');
        $this->assertSame(0, FundCashDocument::count());
        $this->assertSame(1000, $invoice->fresh()->outstanding_amount);
    }

    public function test_fund_balance_cannot_be_spent_as_wallet_money(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        $invoice = $this->invoice($unit, $building, 1000);
        $url = route('management.wallet-cash.store', $building);
        $this->post($url, $this->data('receipt', 5000, 'R-1'))->assertSessionHasNoErrors();
        $this->actingAs($owner)->postJson(route('portal.resident.statements.settle', $invoice))->assertUnprocessable();
        $this->assertSame(1000, $invoice->fresh()->outstanding_amount);
        $this->assertSame(5000, $this->balance($building));
        $this->actingAs($manager)->post($url, $this->data('payment', 6000, 'TOO-MUCH'))->assertSessionHasErrors('balance');
        $this->assertSame(1, FundCashDocument::count());
    }

    public function test_optional_image_is_private_and_scanner_failure_rolls_back_document(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        Storage::fake('private');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jN1cAAAAASUVORK5CYII=');
        $url = route('management.wallet-cash.store', $building);
        $data = $this->data('receipt', 1000, 'IMAGE');
        $data['image'] = UploadedFile::fake()->createWithContent('receipt.png', $png);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $document = FundCashDocument::firstOrFail();
        $this->get(route('management.fund-cash.image', $document))->assertOk()->assertDownload('receipt.png');
        $this->actingAs($owner)->get(route('management.fund-cash.image', $document))->assertRedirect();
        $this->actingAs($manager);
        $this->mock(FileScanner::class, fn ($mock) => $mock->shouldReceive('scan')->once()->andReturn(FileScanStatus::Infected));
        $data = $this->data('payment', 500, 'INFECTED');
        $data['image'] = UploadedFile::fake()->createWithContent('receipt.png', $png);
        $this->post($url, $data)->assertSessionHasErrors('file');
        $this->assertSame(1000, $this->balance($building));
        $this->assertSame(1, FundCashDocument::count());
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    public function test_scope_bank_account_and_file_validation_are_enforced(): void
    {
        [$manager, $owner, $unit, $building] = $this->scenario();
        $foreign = Unit::whereHas('floor.block', fn ($q) => $q->where('building_id', '!=', $building->id))->firstOrFail();
        $url = route('management.wallet-cash.store', $building);
        $this->post($url, $this->data('receipt', 100, 'OTHER', $foreign->id))->assertNotFound();
        $this->get(route('management.wallet-cash.index', ['building_id' => $foreign->floor->block->building_id]))->assertForbidden();
        BuildingBankAccount::whereKey($this->accountId)->update(['building_id' => $foreign->floor->block->building_id]);
        $this->post($url, $this->data('receipt', 100, 'BANK'))->assertSessionHasErrors('building_bank_account_id');
        $data = $this->data('receipt', 100, 'FILE');
        $data['image'] = UploadedFile::fake()->createWithContent('bad.php', '<?php echo 1;');
        $this->post($url, $data)->assertSessionHasErrors('image');
        $this->actingAs($owner)->post($url, $this->data('receipt', 100, 'OWNER'))->assertRedirect();
        $this->assertSame(0, FundCashDocument::count());
    }
}
