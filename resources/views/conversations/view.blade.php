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
    {{-- Printed, or embedded (without the app around it): the conversation alone, drawn by the router
         (public/js/app/inboxpage.js) from the API's answers given here (App\Misc\BrowserApp::paneData()). --}}
    @section('app_routes', 'app')
    @section('content')
        <script type="application/json" class="app-pane-data">{!! json_encode(App\Misc\BrowserApp::paneData(Auth::user(), $conversation), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endsection
@endif
