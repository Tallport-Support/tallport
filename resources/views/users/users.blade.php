@extends('layouts.app')

@section('title', __('Manage Users'))

{{-- Settings › Users, drawn in the browser (js/app/accounts.js) from the accounts it comes with. --}}
@section('drilldown')
    <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
