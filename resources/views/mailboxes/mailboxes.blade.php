@extends('layouts.app')

@section('title', __('Manage Mailboxes'))

{{-- Settings › Mailboxes, drawn in the browser (js/app/mailboxsettings.js) from the mailboxes it
     comes with: a mailbox's row opens its settings, in the mailbox. --}}
@section('drilldown')
    <script type="application/json" class="app-mailboxes-data">{!! json_encode(App\Misc\BrowserApp::mailboxesData(Auth::user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
