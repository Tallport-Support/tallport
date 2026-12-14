@extends('layouts.app')

@section('title_full', '#'.$conversation->number.' '.$conversation->getSubject().($customer ? ' - '.$customer->getFullName(true) : ''))

@if (!empty($list) && $folder->id && empty(app('request')->x_embed))
    {{-- The conversation beside its folder's list, drawn by the router (public/js/app/inboxpage.js) in
         place of the app's other pages too, from the API's answers given here
         (App\Misc\BrowserApp::inboxData()), at its address beside the folder shown (App\Misc\Addresses),
         whatever address opened it. Its parts are there from the start, for the page not to move as
         it's drawn. --}}
    @section('app_routes', 'app')
    @section('split_class', 'split-view--open')
    @section('list_toolbar')
        <div class="conv-list-toolbar-host"></div>
    @endsection
    @section('list')
        <div class="conv-list-host"></div>
    @endsection
    @section('toolbar')
        <div class="conv-toolbar-host"></div>
    @endsection
    @section('inspector_label', __('Customer'))
    @section('inspector')
        <div class="conv-inspector-host"></div>
    @endsection

    @section('content')
        <script type="application/json" class="app-inbox-data">{!! json_encode(App\Misc\BrowserApp::inboxData(Auth::user(), $folder, $conversation, request()->attributes->get('focus_thread_id')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endsection
@else
    {{-- Printed, or embedded (without the app around it): the conversation alone, drawn by the browser
         (public/js/app/pane.js, toolbar.js, inspector.js) from the API's answers given here
         (App\Misc\BrowserApp::paneData()). --}}
    @if (app('request')->input('print'))
        @section('body_class', 'body-conv print')
    @else
        @section('body_class', 'body-conv')
    @endif

    @section('body_attrs')@parent data-conversation_id="{{ $conversation->id }}" data-mailbox_id="{{ $conversation->mailbox_id }}" data-folder_id="{{ $folder->id }}"@endsection

    @section('toolbar')
        <div class="conv-toolbar-host" data-app-toolbar></div>
    @endsection

    @section('inspector_label', __('Customer'))
    @section('inspector_toolbar')
        <button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" x-data x-on:click="$el.closest('.app-workspace').dataset.view = ''" aria-label="{{ __('Back') }}" title="{{ __('Back') }}"><x-icon.chevron-left class="f-icon" aria-hidden="true" /></button>
        <h2 class="app-inspector-title">{{ __('Customer') }}</h2>
    @endsection

    @section('inspector')
        <div class="conv-inspector-host" data-app-inspector></div>
    @endsection

    @section('content')
        @include('partials/flash_messages')
        <div class="conv-app-pane" data-app-pane></div>
        <script type="application/json" class="app-pane-data">{!! json_encode(App\Misc\BrowserApp::paneData(Auth::user(), $conversation), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endsection
@endif
