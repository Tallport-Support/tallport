@extends('layouts.app')

@section('title', __('Security'))

@if (!$own)
    @section('title_full', __('Security').' - '.$user->getFullName())
@endif

{{-- One's own Security, or someone else's in Settings › Users › the person: drawn in the browser
     (js/app/security.js), after the password is confirmed again. --}}
@section('drilldown')
    @if (!$own)
        <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endif
    <script type="application/json" class="app-security-data">{!! json_encode(App\Misc\BrowserApp::securityData(auth()->user(), $user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
