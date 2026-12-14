@extends('layouts.app')

{{-- A mailbox's team chat: the room in place of the list and conversation, its details where the
     inspector is, drawn by the browser (public/js/app/teamchat.js, by the router in place of the
     app's other pages too) from the API's answers given here (App\Misc\BrowserApp::teamChatData()).
     Its toolbar and inspector are there from the start, for the page not to move as it's drawn. --}}
@section('title', __(':mailbox Team', ['mailbox' => $mailbox->name]))
@section('app_routes', 'app')
@section('no_footer', '1')

@section('toolbar')
    <div class="team-room-host"></div>
@endsection

@section('inspector_label', __('Details'))
@section('inspector')
    <div class="team-room-host"></div>
@endsection

@section('content')
    <script type="application/json" class="app-team-data">{!! json_encode(App\Misc\BrowserApp::teamChatData(Auth::user(), $mailbox), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
