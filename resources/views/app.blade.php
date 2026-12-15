@extends('layouts.app')

{{-- A page the browser draws (js/app/router.js), whatever its address: the window around it, loading
     until the page is there. What it shows comes from the API, its title with it. The controllers
     return it for what's there and the user's to see. --}}
@section('app_routes', 'app')

@if (App\Misc\Sidebar::isSettings())
    @section('drilldown')
        <div class="f-drilldown__column">@include('partials/app_loading')</div>
    @endsection
@else
    @if (!empty($folder) && !(isset($conversation) && $conversation->isDraft()))
        {{-- The inbox (js/app/inboxpage.js): its parts there from the start, for the page not to move as
             it's drawn. In a narrow window a folder's list shows, a conversation in place of it. --}}
        @section('split_class', empty($conversation) ? '' : 'split-view--open')
        @section('list_toolbar')
            <div class="conv-list-toolbar-host"></div>
        @endsection
        @section('list')
            <div class="conv-list-host">@include('partials/app_loading')</div>
        @endsection
        @section('toolbar')
            <div class="conv-toolbar-host"></div>
        @endsection
        @section('inspector_label', __('Customer'))
        @section('inspector')
            <div class="conv-inspector-host"></div>
        @endsection
    @endif
    @section('content')
        @include('partials/app_loading')
    @endsection
@endif
