@extends('layouts.app')

@section('title', $title)

@section('main_class', 'fruit-ui')

@section('sidebar')
    @include('reports/sidebar_menu')
@endsection

@section('content')
    {{-- Drawn in the browser (js/app/reports.js): the filters at once, then the figures. --}}
    <div class="page-content rpt-report" data-app-report></div>
    <script type="application/json" class="app-report-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
