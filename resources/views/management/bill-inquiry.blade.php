@extends('management.layouts.app')
@section('title', 'استعلام قبوض')
@section('page-title', 'استعلام قبوض')
@section('content')
<section class="card p-4" data-bill-inquiry>
    <form data-inquiry-form>
        <div class="row g-3">
            <div class="col-md-4"><label for="inquiry-building">ساختمان</label><select id="inquiry-building" class="form-select" name="building" required>@if($buildings->count() !== 1 || request()->filled('building_id'))<option value="">انتخاب ساختمان</option>@endif @foreach($buildings as $building)<option value="{{ $building->id }}" @selected((string) request()->query('building_id') === (string) $building->id)>{{ $building->title }}</option>@endforeach</select></div>
            <div class="col-md-4"><label for="inquiry-type">نوع قبض</label><select id="inquiry-type" class="form-select" name="bill_type"><option value="water">آب</option><option value="electricity">برق</option><option value="gas">گاز</option></select></div>
            <div class="col-md-4"><label for="inquiry-id">شناسه قبض</label><input id="inquiry-id" class="form-control" name="bill_identifier" inputmode="numeric" dir="ltr" pattern="[0-9]{6,30}" required></div>
        </div>
        <button class="btn btn-primary mt-3" type="submit" @disabled($buildings->isEmpty())>استعلام قبض</button>
    </form>
    <p data-inquiry-message role="status" class="mt-3"></p>
    <dl data-inquiry-result hidden></dl>
    <button data-inquiry-payment class="btn btn-primary" type="button" hidden>ثبت درخواست پرداخت قبض</button>
    <p class="mt-3">استعلام برداشت مالی ندارد. ثبت درخواست پرداخت، مبلغ را در کیف پول ساختمان مسدود می‌کند و به معنی پرداخت نهایی قبض نیست.</p>
</section>
@endsection
@push('scripts')
<script src="{{ asset('js/buildino-bill-inquiry.js') }}?v={{ filemtime(public_path('js/buildino-bill-inquiry.js')) }}" defer></script>
@endpush
