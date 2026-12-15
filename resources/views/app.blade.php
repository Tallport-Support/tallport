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
    @section('content')
        @include('partials/app_loading')
    @endsection
@endif
