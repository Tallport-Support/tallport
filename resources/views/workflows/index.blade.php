@extends('layouts.app')

@section('title_full', __('Workflows').' - '.__('All Mailboxes'))

@section('main_class', 'fruit-ui')

@section('sidebar')
    @include('workflows/sidebar_menu')
@endsection

{{-- All mailboxes' workflows, automatic and manual, in their order; drawn in the browser
     (js/app/workflows.js). --}}
@section('content')
    <div class="page-content" data-app-workflows></div>
    <script type="application/json" class="app-workflows-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
