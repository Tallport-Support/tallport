@extends('layouts.app')

@section('title', __('API Keys'))

@section('title_full', __('API Keys').' - '.$user->getFullName())

{{-- A level beside the sidebar, drawn in the browser (js/app/security.js) after the password is
     confirmed again: keys are made and revoked with their buttons. --}}
@section('drilldown')
    <x-fruit::drilldown-column :title="__('API Keys')" id="user-api-keys">
        <x-fruit::page width="medium">
            <div class="security-host" data-app-api-keys></div>
            <script type="application/json" class="app-security-data">{!! json_encode(App\Misc\BrowserApp::apiKeysData($user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
