@php
    $financeVisible = $managementUi['visible_resources'] ?? [];
    $financeGroups = collect(\App\Support\ManagementPageCatalog::FINANCE_GROUPS);
    $financeCurrentGroup = $financeGroups->first(fn ($group) => in_array($currentResource, $group['resources'], true));
    $financeTabKeys = in_array($currentResource, \App\Support\ManagementPageCatalog::CHARGE_TABS, true)
        ? \App\Support\ManagementPageCatalog::CHARGE_TABS : ($financeCurrentGroup['resources'] ?? []);
    $financeUrl = fn ($key) => route('management.operations.show', array_filter(['resource' => $key, 'building_id' => request()->integer('building_id') ?: (isset($building) ? $building?->id : null)]));
@endphp
<nav class="finance-navigation" aria-label="بخش‌های مالی" data-finance-navigation>
    <div class="finance-tabs">
        @foreach ($financeTabKeys as $key)
            @if (in_array($key, $financeVisible, true))
                <a href="{{ $financeUrl($key) }}" @if ($key === $currentResource) aria-current="page" @endif>{{ \App\Support\ManagementPageCatalog::FINANCE_TITLES[$key] ?? config("management_crud.resources.$key.title") }}</a>
            @endif
        @endforeach
    </div>

</nav>
@once
    @push('styles') @vite('resources/css/finance-workspace.css') @endpush
    @push('scripts') <script src="{{ asset('js/buildino-finance-navigation.js') }}?v={{ filemtime(public_path('js/buildino-finance-navigation.js')) }}" defer></script> @endpush
@endonce
