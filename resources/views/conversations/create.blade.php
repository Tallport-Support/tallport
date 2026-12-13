@extends('layouts.app')

@section('title', __('New Conversation'))
@section('body_class', 'body-conv')
@if (!empty($conversation->id))
    @section('body_attrs')@parent data-conversation_id="{{ $conversation->id }}" data-mailbox_id="{{ $conversation->mailbox_id }}"@endsection
@endif

{{-- The customer it goes to, once known (public/js/app/new.js). --}}
@section('split_class', 'app-workspace--empty')
@section('inspector_label', __('Customer'))
@section('inspector_toolbar')
    <button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" x-data x-on:click="$el.closest('.app-workspace').dataset.view = ''" aria-label="{{ __('Back') }}" title="{{ __('Back') }}"><x-icon.chevron-left class="f-icon" aria-hidden="true" /></button>
    <h2 class="app-inspector-title">{{ __('Customer') }}</h2>
@endsection

@section('inspector')
    <div class="conv-inspector-host" data-app-new-customer></div>
@endsection

@section('content')
    @include('partials/flash_messages')

    {{-- A new conversation (or a draft one), drawn by the browser (public/js/app/new.js) from the
         API's answers given here (App\Misc\BrowserApp::newData()). --}}
    <div class="conv-app-new" data-app-new></div>
    <script type="application/json" class="app-new-data">{!! json_encode(App\Misc\BrowserApp::newData(Auth::user(), $mailbox, $conversation->id ? $conversation : null, $prefill ?? [], $back ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
