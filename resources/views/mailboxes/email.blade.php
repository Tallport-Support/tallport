@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Email (a channel like the others) and its tab: Address (its address, and what its emails to
     customers say, saved with its button: they go to customers), Sending or Fetching (saved as they change),
     drawn in the browser (js/app/mailboxemail.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-email></div>
@endsection
