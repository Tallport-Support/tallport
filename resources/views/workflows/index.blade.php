@extends('layouts.app')

@section('title_full', __('Workflows').' - '.__('All Mailboxes'))

@section('main_class', 'fruit-ui')

@section('page_width', 'narrow')

{{-- Its pages open in place of one another and of the app's others (Reports, Knowledge Base, Search; js/app/router.js). --}}
@section('app_routes', 'app')

@section('sidebar')
    @include('workflows/sidebar_menu')
@endsection

{{-- All mailboxes' workflows, automatic and manual, in their order; drawn in the browser
     (js/app/workflows.js). --}}
@section('content')
    <script type="application/json" class="app-workflows-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
