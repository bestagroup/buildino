<?php

namespace App\Http\Controllers\Web;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\BuildingBankAccount;
use App\Models\FundCashDocument;
use App\Models\Unit;
use App\Models\UnitInvoice;
use App\Models\WalletTopUp;
use App\Services\Funds\FundCashDocumentService;
use App\Services\InvoiceAccessService;
use App\Services\InvoicePaymentAllocationService;
use App\Services\MonthlyUnitStatementService;
use App\Services\Payments\PaymentGatewayInitiationService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Web\ManagementHeaderContextService;
use App\Services\Web\PortalAccessService;
use App\Services\Web\ResidentPortalWorkspace;
use App\Support\Authorization\PermissionChecker;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class UnitStatementController extends Controller
{
    public function index(Request $request, ?Unit $unit = null)
    {
        $manager = $request->routeIs('management.*');
        if ($manager) {
            abort_unless($unit?->exists, 404);
            $building = $unit->floor->block->building;
            abort_unless(app(PermissionChecker::class)->allows($request->user(), 'invoices.view', $building), 403);
            $units = collect([$unit]);
        } else {
            $units = app(PortalAccessService::class)->residentUnits($request->user());
            $availableUnits = $units;
            if ($request->filled('unit_id')) {
                $request->validate(['unit_id' => ['integer', 'min:1']]);
                abort_unless($units->contains('id', $request->integer('unit_id')), 403);
                $units = $units->where('id', $request->integer('unit_id'));
            }
        }
        $statements = app(MonthlyUnitStatementService::class)->statements($units->pluck('id')->all(), $manager ? null : $request->user());
        $balances = $units->mapWithKeys(function ($unit) {
            $currency = $unit->floor->block->building->currency ?: 'IRR';
            $wallet = $unit->wallets()->where('currency', $currency)->first();

            return [$unit->id => $wallet?->availableBalance() ?? 0];
        });
        $canDeposit = $manager && app(PermissionChecker::class)->allows($request->user(), 'unit-wallet-deposits.create', $building);

        return view('shared.unit-statements', [
            'resource' => 'invoices', 'statementUnits' => $availableUnits ?? $units,
            'manager' => $manager, 'units' => $units, 'statements' => $statements, 'balances' => $balances,
            'deposits' => $manager ? WalletTopUp::where('target_type', $unit->getMorphClass())->where('target_id', $unit->id)->with('payment.fileRelations.file')->latest('id')->limit(50)->get() : collect(),
            'fundDeposits' => $manager ? FundCashDocument::where('unit_id', $unit->id)->with(['file', 'chargePeriod', 'invoice'])->latest('id')->limit(50)->get() : collect(),
            'bankAccounts' => $manager ? BuildingBankAccount::where('building_id', $building->id)->where('is_active', true)->orderByDesc('is_default')->get() : collect(),
            'canDeposit' => $canDeposit, 'user' => $request->user(),
            'portalData' => $manager ? [] : [...app(ResidentPortalWorkspace::class)->context($request->user()), 'area' => 'resident', 'header' => app(ManagementHeaderContextService::class)->context($request->user())],
            'portalAreas' => ['resident' => true, 'provider' => app(PortalAccessService::class)->hasProviderAccess($request->user())],
        ]);
    }

    public function settle(Request $request, UnitInvoice $invoice)
    {
        $units = app(PortalAccessService::class)->residentUnits($request->user());
        abort_unless($units->contains('id', $invoice->unit_id), 403);
        abort_unless(app(InvoiceAccessService::class)->canPay($request->user(), $invoice), 403);
        app(MonthlyUnitStatementService::class)->settle($invoice, $request->user(), $request->user());
        if ($request->expectsJson()) {
            return response()->json(['message' => 'تسویه انجام شد.']);
        }

        return back()->with('status', 'تسویه از کیف پول واحد انجام شد و مبلغ به کیف پول ساختمان انتقال یافت.');
    }

    public function pay(Request $request, UnitInvoice $invoice)
    {
        $units = app(PortalAccessService::class)->residentUnits($request->user());
        abort_unless($units->contains('id', $invoice->unit_id), 403);
        abort_unless(app(InvoiceAccessService::class)->canPay($request->user(), $invoice), 403);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid']]);
        $gateway = (string) config('payment_gateways.default');
        // Fail before reserving debt when the gateway is not configured.
        if (! config('payment_gateways.gateways.'.$gateway.'.enabled', false)) {
            throw ValidationException::withMessages(['gateway' => 'درگاه پرداخت فعلاً فعال نیست.']);
        }
        app(PaymentGatewayManager::class)->driver($gateway);
        $selection = app(MonthlyUnitStatementService::class)->query([$invoice->unit_id], $request->user())
            ->where('building_id', $invoice->building_id)
            ->when($invoice->charge_period_id, fn ($q) => $q->where('charge_period_id', $invoice->charge_period_id), fn ($q) => $q->whereKey($invoice->id))->get();
        foreach ($selection as $item) {
            abort_unless(app(InvoiceAccessService::class)->canPay($request->user(), $item), 403);
        }
        $payment = app(InvoicePaymentAllocationService::class)->create($selection, $request->user(),
            PaymentMethod::Online, 'statement:'.$data['idempotency_key'],
            'statement:'.$invoice->unit_id.':'.($invoice->charge_period_id ? 'period:'.$invoice->charge_period_id : 'invoice:'.$invoice->id));
        if ($payment->status === PaymentStatus::Paid) {
            return back()->with('status', 'این پرداخت قبلاً تأیید شده است.');
        }
        $transaction = app(PaymentGatewayInitiationService::class)->initiate(
            $payment, $gateway, 'statement-gateway:'.$payment->uuid, $request->user());

        return redirect()->away($transaction->response_payload['redirect_url']);
    }

    public function deposit(Request $request, Unit $unit)
    {
        $building = $unit->floor->block->building;
        abort_unless(app(PermissionChecker::class)->allows($request->user(), 'unit-wallet-deposits.create', $building), 403);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'reference' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'receipt' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'idempotency_key' => ['required', 'uuid'],
            'building_bank_account_id' => ['required', 'integer', 'min:1'],
            'settlement_target' => ['required', 'regex:/^(invoice|period):[1-9][0-9]*$/'],
        ]);
        app(FundCashDocumentService::class)->post($building, $request->user(), [
            ...$data, 'uuid' => $data['idempotency_key'], 'direction' => 'receipt',
            'unit_id' => $unit->id, 'document_number' => $data['reference'],
        ], $request->file('receipt'));

        return back()->with('status', 'واریزی در صندوق ساختمان ثبت و از بدهی انتخاب‌شده کسر شد.');
    }
}
