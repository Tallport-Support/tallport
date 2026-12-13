@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's Matrix account (App\Matrix): signing in, the account, its device verification and
     keys to review; drawn in the browser (js/app/mailboxchannels.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-matrix></div>
@endsection
