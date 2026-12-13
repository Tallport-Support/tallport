@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Telegram bot (App\Telegram), saved with its button, which connects it again; how Telegram
     sees it above; drawn in the browser (js/app/mailboxchannels.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-telegram></div>
@endsection
