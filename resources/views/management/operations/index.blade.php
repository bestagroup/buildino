@extends('management.layouts.app')

@section('title', 'مرکز عملیات Buildino')
@section('page-title', 'عملیات و فرم‌های سامانه')
@section('page-subtitle', 'مدیریت اطلاعات و کارهای روزمره ساختمان')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/buildino-crud.css') }}?v={{ filemtime(public_path('css/buildino-crud.css')) }}">
@endpush

@section('content')
<section class="crud-hero">
    <div>
        <span class="eyebrow">مرکز عملیات سامانه</span>
        <h2>مرکز عملیات Buildino</h2>
        <p>
            از این بخش می‌توانید اطلاعات پایه و فرآیندهای عملیاتی سامانه را
            با فرم‌های ساده و متناسب با محدوده دسترسی خود مدیریت کنید.
        </p>

        <div class="crud-access-badge">
            @include(
                'management.partials.icon',
                [
                    'name' => 'shield',
                    'size' => 15,
                ]
            )
            <span>
                {{
                    $managementUi['access_label']
                    ?? 'دسترسی مدیریتی'
                }}
            </span>
        </div>
    </div>

    <div class="crud-hero__stats">
        <div>
            <strong>{{ number_format($resourceCount) }}</strong>
            <span>صفحه عملیاتی</span>
        </div>
        <div>
            <strong>{{ number_format($groups->count()) }}</strong>
            <span>حوزه مدیریتی</span>
        </div>
    </div>
</section>

<div class="crud-groups">
    @foreach ($groups as $groupKey => $group)
        <section class="crud-group">
            <div class="crud-group__heading">
                <div class="crud-group__icon">
                    @include(
                        'management.partials.icon',
                        [
                            'name' => $group['icon'] ?? 'tools',
                            'size' => 22,
                        ]
                    )
                </div>

                <div>
                    <h3>{{ $group['title'] }}</h3>
                    <p>{{ $group['description'] ?? '' }}</p>
                </div>
            </div>

            <div class="crud-resource-grid {{ $groupKey === 'access' ? 'crud-resource-grid--access' : '' }}">
                @foreach ($group['resources'] as $resource)
                    <x-management.operation-card
                        :title="$resource['title']"
                        :description="$resource['description'] ?? ''"
                        :url="route('management.operations.show', ['resource' => $resource['key']] + request()->only('building_id'))"
                    />
                @endforeach
            </div>
        </section>
    @endforeach
</div>
@endsection
