@extends('mailboxes/layout_page')

@section('title_full', ($saved_reply ? $saved_reply->name : __('New Saved Reply')).' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A saved reply, or a new one: its name, text, files, category and where it's used; drawn in the
     browser (js/app/savedreplies.js), saved with its button. --}}
@section('content')
    <div class="mailbox-settings-host" data-app-saved-reply></div>
@endsection
