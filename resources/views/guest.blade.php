@extends('layouts.app')

{{-- A page before signing in (App\Misc\BrowserApp::guest()), drawn in the browser (js/app/guest.js). --}}
@section('title', $guest['title'])

@section('content')
<div class="auth-page @if ($guest['page'] == 'user_setup') auth-page--wide @endif">
    {{-- The uploaded banner (Settings » Appearance), or Tallport's mark and name. --}}
    <div class="banner">
        @if (($banner = \Eventy::filter('login.banner', '')) !== '')
            <x-themed-image :src="$banner" :dark="\Eventy::filter('login.banner_dark', '')" alt="" height="36" />
        @else
            <span class="banner__default"><x-logo class="banner__logo" aria-hidden="true" />Tallport</span>
        @endif
    </div>
    <x-fruit::card class="auth-card" data-app-guest>
        @include('partials/app_loading')
    </x-fruit::card>
</div>
@endsection
