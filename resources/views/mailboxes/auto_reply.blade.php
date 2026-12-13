@extends('mailboxes/layout_page')

@section('page_width', 'narrow')

@section('title_full', __('Auto Reply').' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Auto Reply, the mailbox's and each channel's; drawn in the browser
     (js/app/mailboxmessages.js), saved with its button. --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-auto-reply></div>
@endsection
