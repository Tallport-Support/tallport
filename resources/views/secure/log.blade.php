@extends('secure/layout_log')

@section('log_name', $log['name'])

@section('title_full', __('Logs').' - '.App\ActivityLog::getLogTitle($log['name']))

@section('content')
{{-- Drawn in the browser (js/app/logs.js) from Log/query, its first page brought with the page. --}}
<div class="page-content logs-page" data-app-log></div>
<script type="application/json" class="app-log-data">{!! json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
