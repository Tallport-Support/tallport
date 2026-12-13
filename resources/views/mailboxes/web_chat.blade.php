@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Website Chat (App\WebChat), saved with its button (what visitors see): on or off, its
     websites, what visitors see and its limits; the code for websites and its secrets; drawn in the browser
     (js/app/mailboxchannels.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-web-chat></div>
@endsection
