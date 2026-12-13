@extends('mailboxes/layout_page')

@section('page_width', 'medium')

@section('title_full', __('Documentation').' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- The mailbox's AI documentation: pages added, indexed and removed with their buttons, a
     GitHub folder's files listed after it; drawn in the browser (js/app/mailboxai.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-documentation></div>
@endsection
