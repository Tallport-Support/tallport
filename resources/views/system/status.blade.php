@extends('layouts.app')

@section('title', __('Status'))

{{-- Settings › Status, drawn in the browser (js/app/system.js), which asks for the checks
     (System/status) after the page: some take a while. Nothing comes with the page. --}}
@section('drilldown')
    <!-- Status -->
@endsection
