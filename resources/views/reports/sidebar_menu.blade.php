@php
    $report_filters = request()->only(['period', 'from', 'to', 'mailbox', 'type']);
    // Drawn anew by js/app/reports.js (the page's tabs), keeping the filters as they change.
@endphp
<x-page-nav :label="__('Reports')">
    <x-slot:title><h1>{{ __('Reports') }}</h1></x-slot:title>
    <a wire:navigate href="{{ route('reports.conversations', $report_filters) }}" @if (Route::is('reports.conversations')) aria-current="page" @endif>{{ __('Conversations') }}</a>
    <a wire:navigate href="{{ route('reports.productivity', $report_filters) }}" @if (Route::is('reports.productivity')) aria-current="page" @endif>{{ __('Productivity') }}</a>
</x-page-nav>
