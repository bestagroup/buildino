@extends('management.layouts.app')
@section('title', 'اطلاعیه‌های ساختمان')
@section('page-title', 'اطلاعیه‌های ساختمان')
@section('content')
<section class="card p-4" data-announcement-page>
    <a href="{{ route('management.operations.show', ['resource'=>'announcements', 'editor'=>1]) }}">مدیریت و ویرایش پیش‌نویس‌ها و تنظیمات تکمیلی</a>
    <form data-announcement-form>
        <label for="notice-building">ساختمان</label><select class="form-select" name="building_id" id="notice-building" required>@foreach($buildings as $building)<option value="{{ $building->id }}">{{ $building->title }}</option>@endforeach</select>
        <label for="notice-block">مخاطبان</label><select class="form-select" name="block_id" id="notice-block"><option value="">همه واحدهای ساختمان</option>@foreach($buildings as $building)@foreach($building->blocks as $block)<option data-building="{{ $building->id }}" value="{{ $block->id }}">{{ $building->title }} ـ {{ $block->title }}</option>@endforeach @endforeach</select>
        <label for="notice-title">عنوان</label><input class="form-control" id="notice-title" name="title" required maxlength="255">
        <label for="notice-content">متن</label><textarea class="form-control" id="notice-content" name="content" required></textarea>
        <button class="btn btn-primary mt-3" type="submit">ثبت اطلاعیه</button>
    </form>
    <p role="status" data-notice-status></p>
    <div data-notice-list></div>
    <h3>گزارش خواندن واحدها</h3><div data-notice-report aria-live="polite"></div>
</section>
@endsection
@push('scripts')
<script src="{{ asset('js/buildino-announcements.js') }}?v={{ filemtime(public_path('js/buildino-announcements.js')) }}" defer></script>
@endpush
