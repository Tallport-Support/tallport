@extends('layouts.app')

@section('title', __('Permissions').' - '.$user->getFullName())

@section('title_full', __('User Permissions').' - '.$user->getFullName())

{{-- Settings › Users › the person › Permissions, drawn in the browser (js/app/accounts.js). --}}
@section('drilldown')
    <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
