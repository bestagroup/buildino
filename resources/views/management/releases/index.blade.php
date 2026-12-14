@extends('management.layouts.app')
@section('title', 'اعمال به‌روزرسانی سامانه')
@section('page-title', 'اعمال به‌روزرسانی سامانه')
@section('page-subtitle', 'ثبت نسخه، اجرای مراحل و بررسی نتیجه به‌روزرسانی')

@section('content')
<div class="ownership-page admin-page">
    @include('management.partials.admin-heading', ['icon' => 'tools'])
    <section class="ownership-card">
        <header class="ownership-card__heading ownership-card__heading--split">
            <div><h3>{{ $active ? 'اجرای نسخه' : 'ثبت نسخه جدید' }}</h3></div>
            <span class="admin-state">نسخه فعلی <bdi dir="ltr">{{ \App\Models\SystemRelease::displayedVersion() }}</bdi></span>
        </header>
        @unless($active)
            <p class="admin-hint">ابتدا فایل‌های نسخه جدید را روی سرور بارگذاری و از بانک اطلاعاتی پشتیبان تهیه کنید. این صفحه فایل‌ها را از گیت دریافت نمی‌کند.</p>
            <form method="POST" action="{{ route('management.releases.store') }}" class="ownership-form-grid">
                @csrf
                <label class="ownership-field">
                    <span>شماره نسخه</span>
                    <input id="release-version" name="version" dir="ltr" value="{{ old('version') }}" placeholder="1.2.3" required maxlength="50">
                </label>
                <label class="ownership-field ownership-field--wide">
                    <span>شرح تغییرات برای مدیران ساختمان</span>
                    <textarea id="release-changes" name="changes" rows="5" required maxlength="5000">{{ old('changes') }}</textarea>
                    <small>اعلان تغییرات پس از موفقیت همه مراحل برای مدیران ثبت می‌شود.</small>
                </label>
                <div class="admin-actions ownership-field--wide">
                    <button class="ownership-button ownership-button--primary" type="submit">ثبت نسخه و آماده‌سازی اجرا</button>
                </div>
            </form>
        @else
            @php($steps = collect($active->steps))
            <h4>نسخه <bdi dir="ltr">{{ $active->version }}</bdi></h4>
            <p class="admin-changes">{{ $active->changes }}</p>
            <p id="release-progress" class="admin-hint" role="status" aria-live="polite">{{ $steps->contains('status', 'running') ? 'یک مرحله در حال اجراست. پیش از تلاش مجدد وضعیت پردازش سرور را بررسی کنید.' : 'پس از تأیید، مراحل به‌ترتیب اجرا می‌شوند.' }}</p>
            @include('management.releases.steps', ['release' => $active])
            <div class="admin-actions">
                <button class="ownership-button ownership-button--primary" type="button" id="apply-release"
                    data-url="{{ route('management.releases.step', $active) }}"
                    data-step="{{ $steps->search(fn ($step) => $step['status'] !== 'succeeded') }}"
                    @disabled($steps->contains('status', 'running'))>اعمال / ادامه به‌روزرسانی</button>
            </div>
        @endunless
    </section>
    <section class="ownership-card">
        <header class="ownership-card__heading"><h3>سوابق به‌روزرسانی</h3></header>
        @forelse($releases->reject(fn ($item) => $item->id === $active?->id) as $release)
            <details class="admin-row">
                <summary>
                    <span>نسخه <bdi dir="ltr">{{ $release->version }}</bdi></span>
                    <bdi dir="ltr">{{ $release->created_at ? \Morilog\Jalali\Jalalian::fromCarbon($release->created_at)->format('Y/m/d H:i') : '—' }}</bdi>
                    <span class="admin-state" data-state="{{ $release->status }}">{{ ['pending'=>'آماده اجرا','running'=>'در حال اجرا','failed'=>'ناموفق','succeeded'=>'موفق'][$release->status] ?? $release->status }}</span>
                    <span class="admin-link">جزئیات</span>
                </summary>
                <p class="admin-changes">{{ $release->changes }}</p>
                @include('management.releases.steps', ['release' => $release])
            </details>
        @empty
            <p class="ownership-empty">هنوز سابقه‌ای برای نمایش وجود ندارد.</p>
        @endforelse
        {{ $releases->links() }}
    </section>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/buildino-system-releases.js') }}?v={{ filemtime(public_path('js/buildino-system-releases.js')) }}" defer></script>
@endpush
