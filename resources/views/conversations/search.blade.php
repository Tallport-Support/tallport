@extends('layouts.app')

@section('title', ($q ? $q.' - ' : '').__('Search'))
@section('body_class', 'body-search')

@section('content')
    {{-- The search, its filters and results, drawn by the browser (public/js/app/search.js) from the
         API's answers given here (App\Misc\BrowserApp::searchData()). --}}
    <div class="app-search" data-app-search></div>
    <script type="application/json" class="app-search-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
