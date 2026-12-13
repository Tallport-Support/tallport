@extends('layouts/level')

@section('page_width', 'narrow')

@section('title', __('Status'))

@section('content')
{{-- Drawn in the browser (js/app/system.js) from System/status, which follows the page. --}}
<div data-app-system-status></div>
<script type="application/json" class="app-system-data">{!! json_encode(App\Misc\BrowserApp::systemData(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
