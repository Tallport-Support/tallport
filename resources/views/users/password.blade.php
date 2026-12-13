@extends('layouts.app')

@section('title', __('Change Your Password'))

@section('title_full', __('Change Your Password').' - '.$user->getFullName())

{{-- Profile › Change Your Password (one's own), drawn in the browser (js/app/preferences.js) and
     saved with its button: the current password goes with the new one. --}}
@section('drilldown')
    @include('users/columns/own_profile', ['user_section' => 'password'])
    <x-fruit::drilldown-column :title="__('Change Your Password')" id="user-password">
        <x-slot:back><x-fruit::back-link :href="route('own.profile')" wire:navigate>{{ __('Profile') }}</x-fruit::back-link></x-slot:back>
        <x-fruit::page width="narrow">
            <div class="preferences-host" data-app-password></div>
            <script type="application/json" class="app-preferences-data">{!! json_encode(App\Misc\BrowserApp::preferencesData($user, 'password'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
