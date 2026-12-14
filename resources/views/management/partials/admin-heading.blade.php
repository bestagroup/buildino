@push('styles')
    @foreach (['buildino-unit-ownerships', 'buildino-admin-pages'] as $sheet)
        <link rel="stylesheet" href="{{ asset("css/$sheet.css") }}?v={{ filemtime(public_path("css/$sheet.css")) }}">
    @endforeach
@endpush
<header class="ownership-hero">
    <div class="ownership-hero__icon">@include('management.partials.icon', ['name' => $icon, 'size' => 26])</div>
    <div>
        <h2>@yield('page-title')</h2>
        <p>@yield('page-subtitle')</p>
    </div>
</header>
@if(session('status'))
    <p class="ownership-alert ownership-alert--success" role="status">{{ session('status') }}</p>
@endif
@if($errors->any())
    <p class="ownership-alert ownership-alert--error" role="alert">{{ $errors->first() }}</p>
@endif
