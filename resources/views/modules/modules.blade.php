@extends('layouts.app')

@section('title', isset($module) ? $module['name'] : __('Modules'))

{{-- Settings › Modules, and a module beside them (layouts/app), drawn in the browser
     (js/app/modules.js) from Module/get, brought with the page. --}}
@section('drilldown')
    @include('modules/columns/modules')
    @isset($module)
        @include('modules/columns/module')
    @endisset
@endsection
