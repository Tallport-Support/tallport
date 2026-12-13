@extends('layouts.app')

@section('title', __('Security'))

@section('title_full', __('Security').' - '.$user->getFullName())

{{-- One's own: a level beside the sidebar. Someone else's: Settings › Users › the person › Security.
     Drawn in the browser (js/app/security.js), after the password is confirmed again. --}}
@section('drilldown')
    @if (!$own)
        @include('users/columns/users', ['user_section' => 'security'])
        @include('users/columns/user', ['user_section' => 'security'])
    @endif
    <x-fruit::drilldown-column :title="__('Security')" id="user-security">
        @if (!$own)
            <x-slot:back><x-fruit::back-link :href="route('users.profile', ['id' => $user->id])" wire:navigate>{{ $user->getFullName() }}</x-fruit::back-link></x-slot:back>
        @endif
        <x-fruit::page width="narrow">
            <div class="security-host" data-app-security></div>
            <script type="application/json" class="app-security-data">{!! json_encode(App\Misc\BrowserApp::securityData(auth()->user(), $user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
