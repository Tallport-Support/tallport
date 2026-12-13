@extends('mailboxes/layout_page')

@section('page_width', 'narrow')

@section('title_full', __('AI').' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's AI (the installation's providers, models and limits are in Settings › AI);
     drawn in the browser (js/app/mailboxai.js), saved as it changes. --}}
@section('content')
    <div class="mailbox-settings-host" data-app-mailbox-ai></div>
@endsection
