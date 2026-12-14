@extends('layouts.app')

@section('title', $title)

@section('main_class', 'fruit-ui')

@section('page_width', 'wide')

{{-- The reports open in place of one another, of themselves with other filters, and of the app's other pages (js/app/router.js). --}}
@section('app_routes', 'app')

@section('sidebar')
    @include('reports/sidebar_menu')
@endsection

@section('content')
    {{-- Drawn in the browser (js/app/reports.js): the filters at once, then the figures. --}}
    <script type="application/json" class="app-report-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
