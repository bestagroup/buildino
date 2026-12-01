@extends('management.layouts.app')
@section('title', 'دریافت و پرداخت | Buildino')
@section('page-title', 'دریافت و پرداخت')
@push('styles')<link rel="stylesheet" href="{{ asset('css/buildino-unit-ownerships.css') }}">@endpush
@section('content')
@php($money = fn ($v) => number_format((int) $v))
<div class="ownership-page">
@include('management.partials.finance-navigation', ['currentResource' => 'wallet-cash'])
<h2>دریافت و پرداخت صندوق ساختمان</h2>
@if(session('status'))<p role="status" class="alert alert-success">{{ session('status') }}</p>@endif
@if($errors->any())<div role="alert" class="alert alert-danger">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if($buildings->count() > 1)
<form method="GET" action="{{ route('management.wallet-cash.index') }}" class="ownership-card"><label class="ownership-field"><span>ساختمان</span><select name="building_id" required><option value="">انتخاب ساختمان</option>@foreach($buildings as $item)<option value="{{ $item->id }}" @selected($building?->id === $item->id)>{{ $item->title }}</option>@endforeach</select></label><button class="ownership-button" type="submit">نمایش</button></form>
@endif
@if($building)
<section class="ownership-card"><h3>{{ $building->title }}</h3>
@php($currency = $building->currency === 'IRT' ? 'تومان' : 'ریال')
<p>مانده ثبت‌شده صندوق ساختمان: {{ $money($fundBalance) }} {{ $currency }}</p>
<p>موجودی کیف پول آنلاین ساختمان: {{ $money($wallet?->balance ?? 0) }} {{ $currency }}</p>
<p>این فرم برای ثبت دریافت نقدی، کارت‌به‌کارت و پرداخت انجام‌شده از حساب ساختمان است. مانده صندوق برای پرداخت آنلاین قابل استفاده نیست. دریافت مربوط به واحد از بدهی صورتحساب یا دوره انتخاب‌شده کسر می‌شود.</p>
@if($bankAccounts->isEmpty())
<p class="alert alert-warning">ابتدا حساب بانکی ساختمان را ثبت کنید.</p>
<a class="ownership-button" href="{{ route('management.operations.show', ['resource' => 'bank-accounts', 'building_id' => $building->id]) }}">حساب‌های بانکی ساختمان</a>
@else
<form method="POST" enctype="multipart/form-data" action="{{ route('management.wallet-cash.store', $building) }}" data-fund-document>@csrf
<input type="hidden" name="uuid" value="{{ old('uuid', (string) \Illuminate\Support\Str::uuid()) }}">
<div class="row g-3">
<div class="col-md-6"><label class="ownership-field"><span>نوع سند</span><select name="direction" required><option value="receipt" @selected(old('direction') === 'receipt')>دریافت خارج از سامانه</option><option value="payment" @selected(old('direction') === 'payment')>پرداخت انجام‌شده از حساب ساختمان</option></select></label></div>
<div class="col-md-6"><label class="ownership-field"><span>حساب بانکی ساختمان</span><select name="building_bank_account_id" required>@foreach($bankAccounts as $account)<option value="{{ $account->id }}" @selected((int) old('building_bank_account_id', $fund?->building_bank_account_id ?: $bankAccounts->first()->id) === $account->id)>{{ $account->bank_name }} · {{ $account->account_holder_name }} · {{ $account->account_number ?: $account->iban }}</option>@endforeach</select></label></div>
<div class="col-md-6"><label class="ownership-field"><span>واحد مرتبط</span><select name="unit_id"><option value="">سند عمومی ساختمان</option>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected((string) old('unit_id') === (string) $unit->id)>واحد {{ $unit->unit_number }} · طبقه {{ $unit->floor->floor_number }}</option>@endforeach</select></label></div>
<div class="col-md-6"><label class="ownership-field"><span>بدهی موردنظر برای کسر واریزی واحد</span><select name="settlement_target">@include('shared.fund-settlement-options')</select></label></div>
<div class="col-md-6"><label class="ownership-field"><span>مبلغ ({{ $currency }})</span><input name="amount" inputmode="numeric" data-number-input value="{{ old('amount') }}" required></label></div>
<div class="col-md-6"><label class="ownership-field"><span>شماره سند دریافت / پرداخت</span><input name="document_number" maxlength="100" value="{{ old('document_number') }}" required></label></div>
<div class="col-md-6"><label class="ownership-field"><span>سند (اختیاری؛ تصویر یا PDF تا ۵ مگابایت)</span><input type="file" name="image" accept=".jpg,.jpeg,.png,.pdf"></label></div>
<div class="col-md-6"><label class="ownership-field"><span>شرح دریافت / پرداخت</span><textarea name="description" maxlength="2000">{{ old('description') }}</textarea></label></div>
</div><button type="submit" class="ownership-button ownership-button--primary">ثبت سند صندوق</button>
</form>
@endif
</section>
<section class="ownership-card"><h3>سوابق صندوق</h3><div class="table-responsive"><table class="table"><thead><tr><th>تاریخ</th><th>سند</th><th>نوع</th><th>واحد</th><th>بدهی انتخاب‌شده</th><th>مبلغ</th><th>شرح</th><th>ثبت‌کننده</th><th>پیوست</th></tr></thead><tbody>
@forelse($documents as $document)<tr><td>{{ \Morilog\Jalali\Jalalian::fromCarbon($document->created_at)->format('Y/m/d H:i') }}</td><td>{{ $document->document_number }}</td><td>{{ $document->direction === 'receipt' ? 'دریافت' : 'پرداخت' }}</td><td>{{ $document->unit ? 'واحد '.$document->unit->unit_number : 'ساختمان' }}</td><td>{{ $document->chargePeriod?->title ?: $document->invoice?->invoice_number ?: '—' }}</td><td>{{ $money($document->amount) }} {{ $document->currency === 'IRT' ? 'تومان' : 'ریال' }}</td><td>{{ $document->description }}</td><td>{{ $document->createdBy?->first_name }} {{ $document->createdBy?->last_name }}</td><td>@if($document->file_id)<a href="{{ route('management.fund-cash.image', $document) }}" target="_blank" rel="noopener">دریافت سند</a>@else — @endif</td></tr>@empty<tr><td colspan="9">سندی در صندوق ثبت نشده است.</td></tr>@endforelse
</tbody></table></div>{{ $documents->links() }}</section>
@if($legacyDocuments->isNotEmpty())
<section class="ownership-card"><h3>سوابق قدیمی ثبت در کیف پول</h3><p>این اسناد پیش از تفکیک صندوق ثبت شده‌اند و در مانده صندوق بالا منظور نشده‌اند.</p><div class="table-responsive"><table class="table"><thead><tr><th>سند</th><th>نوع</th><th>کیف پول</th><th>مبلغ</th><th>پیوست</th></tr></thead><tbody>
@foreach($legacyDocuments as $document)<tr><td>{{ $document->document_number }}</td><td>{{ $document->direction === 'receipt' ? 'دریافت' : 'پرداخت' }}</td><td>{{ $document->unit ? 'واحد '.$document->unit->unit_number : 'ساختمان' }}</td><td>{{ $money($document->amount) }}</td><td>@if($document->file_id)<a href="{{ route('management.wallet-cash.image', $document) }}">دریافت سند</a>@endif</td></tr>@endforeach
</tbody></table></div>{{ $legacyDocuments->links() }}</section>
@endif
@elseif($buildings->isEmpty())<p>ساختمانی با دسترسی دریافت و پرداخت در اختیار شما نیست.</p>@else<p>ابتدا ساختمان را انتخاب کنید.</p>@endif
</div>
@endsection
@push('scripts')<script src="{{ asset('js/buildino-fund-documents.js') }}" defer></script>@endpush
