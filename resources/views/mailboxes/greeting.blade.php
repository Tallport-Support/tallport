@extends('mailboxes/layout_page')

@section('page_width', 'narrow')

@section('title_full', __('Greeting').' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Greeting, the mailbox's and each channel's that can greet; drawn in the browser
     (js/app/mailboxmessages.js), saved with its button. --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-greeting></div>
@endsection
