@extends('layouts.app')

@section('title', __('Logs'))

@section('title_full', __('Logs').' - '.App\ActivityLog::getLogTitle($log_name))

{{-- Manage › Logs and a log beside them, drawn in the browser (js/app/logs.js) from the logs and
     the log's page it comes with. --}}
@section('drilldown')
    <script type="application/json" class="app-log-data">{!! json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
