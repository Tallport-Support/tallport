@extends('layouts.app')

@section('page_width', 'medium')

@section('title_full', ($workflow ? $workflow->name : __('New Workflow')).' - '.__('All Mailboxes'))

@section('main_class', 'fruit-ui')

@section('sidebar')
    @include('workflows/sidebar_menu')
@endsection

{{-- A workflow of all mailboxes, or a new one: its type, conditions and actions; drawn in the browser
     (js/app/workflows.js), saved with its button. --}}
@section('content')
    <div class="page-content" data-app-workflow></div>
    <script type="application/json" class="app-workflows-data">{!! json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
