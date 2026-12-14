@extends('layouts.app')

@section('title', isset($module) ? $module['name'] : __('Modules'))

{{-- Settings › Modules, and a module beside them, drawn in the browser (js/app/modules.js) from
     the modules (Module/get) it comes with. --}}
@section('drilldown')
    <script type="application/json" class="app-modules-data">{!! json_encode($modules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
