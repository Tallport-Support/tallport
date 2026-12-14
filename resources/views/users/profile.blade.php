@extends('layouts.app')

@section('title', $own ? __('Profile') : $user->getFullName())

@if (!$own)
    @section('title_full', __('Edit User').' - '.$user->getFullName())
@endif

{{-- One's own Profile (/profile), or someone in Settings › Users (oneself too), managed: drawn in
     the browser (js/app/accounts.js) from the accounts it comes with. --}}
@section('drilldown')
    <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user(), $own), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
