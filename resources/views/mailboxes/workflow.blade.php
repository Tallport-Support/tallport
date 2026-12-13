@extends('mailboxes/layout_page')

@section('title_full', ($workflow ? $workflow->name : __('New Workflow')).' - '.$mailbox->name)

@section('page_width', 'medium')

{{-- A workflow of the mailbox, or a new one: its type, conditions and actions; drawn in the browser
     (js/app/workflows.js), saved with its button. --}}
@section('content')
    <div class="mailbox-settings-host" data-app-workflow></div>
@endsection
