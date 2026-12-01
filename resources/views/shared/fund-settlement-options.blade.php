<option value="">انتخاب صورتحساب یا دوره</option>
@foreach($statements as $statement)
    @if($statement['outstanding'] > 0)
        @php($periodId = $statement['invoices']->first()->charge_period_id)
        @if($periodId)
        <option data-unit="{{ $statement['unit']->id }}" value="period:{{ $periodId }}" @selected(old('settlement_target') === 'period:'.$periodId)>واحد {{ $statement['unit']->unit_number }} · دوره {{ $statement['title'] }} · مانده {{ number_format($statement['outstanding']) }}</option>
        @endif
        @foreach($statement['invoices'] as $invoice)
            @if($invoice->outstanding_amount > 0)
            <option data-unit="{{ $statement['unit']->id }}" value="invoice:{{ $invoice->id }}" @selected(old('settlement_target') === 'invoice:'.$invoice->id)>واحد {{ $statement['unit']->unit_number }} · صورتحساب {{ $invoice->invoice_number }} · مانده {{ number_format($invoice->outstanding_amount) }}</option>
            @endif
        @endforeach
    @endif
@endforeach
