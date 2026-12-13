@extends('layouts.app')

@section('title', __('Notifications'))

@section('title_full', __('Notifications').' - '.$user->getFullName())

{{-- One's own Notifications (/notifications), a level beside the sidebar, drawn in the browser
     (js/app/preferences.js); saved as it changes. Nobody sets another person's. --}}
@section('drilldown')
    <x-fruit::drilldown-column :title="__('Notifications')" id="user-notifications">
        <x-fruit::page width="medium">
            <div class="preferences-host" data-app-notification-settings></div>
            <script type="application/json" class="app-preferences-data">{!! json_encode(App\Misc\BrowserApp::preferencesData($user, 'notifications'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
