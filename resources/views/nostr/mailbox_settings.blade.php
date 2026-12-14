@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Nostr channel (App\Nostr): its identity, the relay listener, its keys and its
     settings, saved with the button; drawn in the browser (js/app/mailboxchannels.js) from the settings
     the list of its pages comes with. --}}
@section('content')
@endsection
