@extends('layouts.app')

{{-- A mailbox's team chat: the room in place of the list and conversation, its details where the
     inspector is, drawn by the browser (public/js/app/teamchat.js) from the API's answers given
     here (App\Misc\BrowserApp::teamChatData()). --}}
@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}" data-team_chat="{{ $mailbox->id }}"@endsection

@section('title', __(':mailbox Team', ['mailbox' => $mailbox->name]))

@section('main_class', 'fruit-ui')
@section('no_footer', '1')

@section('toolbar')
    <div class="team-room-host" data-app-team-toolbar></div>
@endsection

@section('inspector_label', __('Details'))
@section('inspector_toolbar')
    <button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" x-data x-on:click="$el.closest('.app-workspace').dataset.view = ''; $nextTick(() => document.querySelector('.app-inspector-toggle')?.focus())" aria-label="{{ __('Back to Team Chat') }}" title="{{ __('Back to Team Chat') }}"><x-icon.chevron-left class="f-icon" aria-hidden="true" /></button>
    <h2 class="app-inspector-title">{{ __('Details') }}</h2>
    <span class="f-toolbar__spacer"></span>
    <x-icon.info class="f-icon team-room__details-icon" aria-hidden="true" />
@endsection

@section('inspector')
    <div class="team-room-host" data-app-team-details></div>
@endsection

@section('content')
    <div class="team-room-host" data-app-team-room></div>
    <script type="application/json" class="app-team-data">{!! json_encode(App\Misc\BrowserApp::teamChatData(Auth::user(), $mailbox), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
