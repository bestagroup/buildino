@extends('management.layouts.app')
@section('title', 'اعمال به‌روزرسانی سامانه')
@section('page-title', 'اعمال به‌روزرسانی سامانه')
@section('content')
<div class="card p-3 mb-3">
    <p>نسخه فعلی: {{ \App\Models\SystemRelease::displayedVersion() }}</p>
    <p>ابتدا سورس جدید را روی سرور دریافت و از بانک اطلاعاتی پشتیبان تهیه کنید. این صفحه دریافت سورس از گیت را انجام نمی‌دهد. اعلان تغییرات فقط پس از موفقیت همه مراحل ثبت می‌شود.</p>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @unless($active)
    <form method="POST" action="{{ route('management.releases.store') }}">
        @csrf
        <label class="form-label" for="release-version">شماره نسخه (مثلاً 1.2.3)</label>
        <input class="form-control mb-3" id="release-version" name="version" dir="ltr" value="{{ old('version') }}" required maxlength="50">
        <label class="form-label" for="release-changes">تغییرات قابل نمایش برای مدیران ساختمان</label>
        <textarea class="form-control mb-3" id="release-changes" name="changes" rows="5" required maxlength="5000">{{ old('changes') }}</textarea>
        <button class="btn btn-primary" type="submit">ثبت نسخه و آماده‌سازی اجرا</button>
    </form>
    @else
        <p>نسخه {{ $active->version }} آماده اجرا / در حال بررسی است.</p>
        <button class="btn btn-primary" type="button" id="apply-release" data-url="{{ route('management.releases.step', $active) }}" data-step="{{ collect($active->steps)->search(fn ($step) => $step['status'] !== 'succeeded') }}" @disabled(collect($active->steps)->contains('status', 'running'))>اعمال / ادامه به‌روزرسانی</button>
        <p id="release-progress" role="status" aria-live="polite">اگر مرحله‌ای در حالت اجرا باقی مانده، قبل از هر تلاش مجدد وضعیت پردازش سرور بررسی شود.</p>
    @endunless
</div>
@foreach($releases as $release)
<article class="card p-3 mb-3">
    <h2>نسخه {{ $release->version }} — {{ ['pending'=>'آماده اجرا','running'=>'در حال اجرا / نیازمند بررسی','failed'=>'ناموفق','succeeded'=>'موفق'][$release->status] ?? $release->status }}</h2>
    <p class="text-break">{{ $release->changes }}</p>
    <div class="table-responsive"><table class="table">
        <thead><tr><th>دستور</th><th>نتیجه</th><th>توضیحات</th></tr></thead>
        <tbody>@foreach($release->steps as $step)
        <tr @if($active?->id === $release->id) data-release-step="{{ $loop->index }}" @endif>
            <td><code>{{ $step['command'] }}</code></td>
            <td data-step-status>{{ ['pending'=>'منتظر','running'=>'در حال اجرا','succeeded'=>'✓ موفق','failed'=>'✕ ناموفق'][$step['status']] }}</td>
            <td data-step-output>{{ $step['output'] }}</td>
        </tr>
        @endforeach</tbody>
    </table></div>
</article>
@endforeach
{{ $releases->links() }}
@endsection
@push('scripts')
<script src="{{ asset('js/buildino-system-releases.js') }}?v={{ filemtime(public_path('js/buildino-system-releases.js')) }}" defer></script>
@endpush
