@extends('layouts.app')

@section('title', __('Dashboard'))

{{-- Drawn in the browser (js/app/dashboard.js) from Dashboard/get, in place of the app's other pages (js/app/router.js). --}}
@section('app_routes', 'app')

@section('content')
    <script type="application/json" class="app-dashboard-data">{!! json_encode(App\Misc\BrowserApp::dashboardData(Auth::user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
