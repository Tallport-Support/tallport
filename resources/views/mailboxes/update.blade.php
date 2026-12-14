@extends('mailboxes/layout_page')

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's General settings (mailboxes/layout_page), saved with its button (its name and image go to
     customers), drawn in the browser (js/app/mailboxsettings.js) from the settings the list of its
     pages comes with (mailboxes/settings_menu). Its email is a channel of its own (mailboxes/email). --}}
@section('content')
@endsection
