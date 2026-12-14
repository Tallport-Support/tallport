@extends('layouts.app')

@section('page_width', 'medium')

@section('title_full', ($workflow ? $workflow->name : __('New Workflow')).' - '.__('All Mailboxes'))

@section('main_class', 'fruit-ui')

{{-- Its pages open in place of one another and of the app's others (Reports, Knowledge Base, Search; js/app/router.js). --}}
@section('app_routes', 'app')

@section('sidebar')
    @include('workflows/sidebar_menu')
@endsection

{{-- A workflow of all mailboxes, or a new one: its type, conditions and actions; drawn in the browser
     (js/app/workflows.js), saved with its button. --}}
@section('content')
    <script type="application/json" class="app-workflows-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
