@extends('layouts.app')

@section('title', __('API Keys'))

{{-- One's own API keys, drawn in the browser (js/app/security.js) after the password is confirmed
     again: keys are made and revoked with their buttons. --}}
@section('drilldown')
    <script type="application/json" class="app-security-data">{!! json_encode(App\Misc\BrowserApp::apiKeysData($user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
