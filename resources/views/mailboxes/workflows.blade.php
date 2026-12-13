@extends('mailboxes/layout_page')

@section('title_full', __('Workflows').' - '.$mailbox->name)

{{-- A mailbox's workflows, automatic and manual, in their order (dragged, or moved up and down);
     drawn in the browser (js/app/workflows.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-workflows></div>
@endsection
