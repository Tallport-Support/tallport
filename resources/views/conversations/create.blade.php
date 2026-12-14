@extends('layouts.app')

@section('title', __('New Conversation'))

{{-- A new conversation, drawn by the router (public/js/app/new.js) in place of the app's other pages
     too; a draft one continued (its conversation's page) drawn by the browser here. From the API's
     answers given here (App\Misc\BrowserApp::newData()). The customer it goes to shows in the
     inspector once known. --}}
@if (!$conversation->id)
    @section('app_routes', 'app')
@endif
@section('split_class', 'app-workspace--empty')
@section('inspector_label', __('Customer'))
@section('inspector_toolbar')
    <button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" x-data x-on:click="$el.closest('.app-workspace').dataset.view = ''" aria-label="{{ __('Back') }}" title="{{ __('Back') }}"><x-icon.chevron-left class="f-icon" aria-hidden="true" /></button>
    <h2 class="app-inspector-title">{{ __('Customer') }}</h2>
@endsection

@section('inspector')
    <div class="conv-inspector-host" @if ($conversation->id) data-app-new-customer @endif></div>
@endsection

@section('content')
    @if ($conversation->id)
        @include('partials/flash_messages')
        <div class="conv-app-new" data-app-new></div>
    @endif
    <script type="application/json" class="app-new-data">{!! json_encode(App\Misc\BrowserApp::newData(Auth::user(), $mailbox, $conversation->id ? $conversation : null, $prefill ?? [], $back ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
