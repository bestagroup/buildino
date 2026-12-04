@extends('management.layouts.app')
@section('title', 'تغییرات سامانه')
@section('page-title', 'تغییرات سامانه')
@section('content')
<article class="card p-3">
    <h2>نسخه {{ $release->version }}</h2>
    @foreach(explode("\n", $release->changes) as $line)
        <p class="text-break">{{ $line }}</p>
    @endforeach
</article>
@endsection
