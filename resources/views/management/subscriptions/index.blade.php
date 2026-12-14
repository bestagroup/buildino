@extends('management.layouts.app')
@section('title', 'مدیریت اشتراک ساختمان‌ها')
@section('page-title', 'مدیریت اشتراک ساختمان‌ها')
@section('page-subtitle', 'برای فعال‌سازی، تمدید یا تغییر وضعیت اشتراک، ردیف ساختمان را باز کنید.')

@section('content')
@php
    $date = fn ($value) => $value ? \Morilog\Jalali\Jalalian::fromCarbon($value)->format('Y/m/d H:i') : '—';
@endphp
<div class="ownership-page admin-page">
    @include('management.partials.admin-heading', ['icon' => 'building'])
    <section class="ownership-card">
        <header class="ownership-card__heading ownership-card__heading--split">
            <div><h3>فهرست ساختمان‌ها</h3></div>
            <span class="admin-state">{{ $buildings->count() }} ساختمان</span>
        </header>
        @forelse ($buildings as $building)
            @php
                $subscription = $building->buildingSubscriptions->first(fn ($item) => $item->isUsable())
                    ?? $building->buildingSubscriptions->first();
                $usable = $subscription?->isUsable() ?? false;
                $label = $usable ? ($subscription->isInGracePeriod() ? 'فعال در مهلت تمدید' : 'فعال') : match ($subscription?->status?->value) {
                    'active' => $subscription->starts_at?->isFuture() ? 'شروع در آینده' : 'پایان اعتبار',
                    'suspended' => 'غیرفعال (تعلیق)', 'cancelled' => 'لغوشده',
                    'expired' => 'منقضی', 'pending' => 'در انتظار', default => 'بدون اشتراک',
                };
                $retry = $errors->any() && (int) old('form_building_id') === $building->id;
            @endphp
            <details class="admin-row" @if($retry) open @endif>
                <summary>
                    <span>{{ $building->title }}<small><bdi>{{ $building->code }}</bdi> {{ $building->complex?->title }}</small></span>
                    <span>{{ $subscription?->plan?->title ?? '—' }}<small>پایان اعتبار <bdi dir="ltr">{{ $subscription ? ($subscription->expires_at ? $date($subscription->expires_at) : 'نامحدود') : '—' }}</bdi></small></span>
                    <span class="admin-state" data-state="{{ $usable ? 'succeeded' : 'inactive' }}">{{ $label }}</span>
                    <span class="admin-link">مدیریت</span>
                </summary>
                @if($subscription)
                    <dl class="admin-meta">
                        @foreach(['شروع اشتراک' => $subscription->starts_at, 'پایان مهلت تنفس' => $subscription->grace_ends_at, 'آخرین تمدید' => $subscription->renewed_at] as $title => $value)
                            <div><dt>{{ $title }}</dt><dd><bdi dir="ltr">{{ $date($value) }}</bdi></dd></div>
                        @endforeach
                    </dl>
                    <div class="admin-actions">
                        @foreach(['renew' => 'تمدید طبق پلن', 'suspend' => 'غیرفعال‌سازی (تعلیق)', 'cancel' => 'لغو اشتراک'] as $action => $text)
                            <form method="POST" action="{{ route('management.subscriptions.'.$action, $subscription) }}" data-buildino-submit>
                                @csrf
                                @if($action === 'renew')
                                    <input type="hidden" name="grace_days" value="7">
                                @endif
                                <button class="ownership-button {{ $action === 'cancel' ? 'admin-danger' : 'ownership-button--soft' }}" type="submit">{{ $text }}</button>
                            </form>
                        @endforeach
                    </div>
                @endif
                <h4>فعال‌سازی یا تغییر پلن</h4>
                <form class="ownership-form-grid" method="POST" action="{{ route('management.subscriptions.activate', $building) }}" data-buildino-submit>
                    @csrf
                    <input type="hidden" name="form_building_id" value="{{ $building->id }}">
                    <div class="ownership-field">
                        <label for="plan-{{ $building->id }}">پلن اشتراک</label>
                        <select id="plan-{{ $building->id }}" name="plan_id" required>
                            <option value="">انتخاب پلن</option>
                            @foreach ($plans as $plan)
                                <option value="{{ $plan->id }}" @selected($retry && (int) old('plan_id') === $plan->id)>{{ $plan->title }} {{ $plan->duration_days ? '· '.$plan->duration_days.' روز' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label class="ownership-field">
                        <span>تاریخ شروع اعتبار</span>
                        <input type="date" name="starts_at" value="{{ $retry ? old('starts_at') : now()->toDateString() }}" required>
                    </label>
                    <label class="ownership-field">
                        <span>مدت اعتبار (روز)</span>
                        <input type="number" name="duration_days" min="1" max="3660" value="{{ $retry ? old('duration_days') : '' }}" placeholder="طبق پلن">
                    </label>
                    <label class="ownership-field">
                        <span>مهلت تنفس (روز)</span>
                        <input type="number" name="grace_days" min="0" max="90" value="{{ $retry ? old('grace_days') : 7 }}">
                    </label>
                    <div class="admin-actions ownership-field--wide">
                        <button class="ownership-button ownership-button--primary" type="submit">فعال‌سازی اشتراک</button>
                    </div>
                </form>
            </details>
        @empty
            <p class="ownership-empty">ساختمانی در محدوده دسترسی شما وجود ندارد.</p>
        @endforelse
    </section>
</div>
@endsection
