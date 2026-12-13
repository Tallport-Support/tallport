@extends('layouts.app')

@section('title', __('Preferences'))

@section('title_full', __('Preferences').' - '.$user->getFullName())

{{-- A level beside the sidebar, drawn in the browser (js/app/preferences.js); saved as it changes. --}}
@section('drilldown')
<x-fruit::drilldown-column :title="__('Preferences')" id="user-preferences">
    <x-fruit::page width="narrow">
        <div class="preferences-host" data-app-preferences></div>
        <script type="application/json" class="app-preferences-data">{!! json_encode(App\Misc\BrowserApp::preferencesData($user, 'preferences'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
@endsection
