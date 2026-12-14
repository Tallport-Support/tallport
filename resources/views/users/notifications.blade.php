@extends('layouts.app')

@section('title', __('Notifications'))

{{-- One's own Notifications (/notifications), drawn in the browser (js/app/preferences.js); saved
     as they change. Nobody sets another person's. --}}
@section('drilldown')
    <script type="application/json" class="app-preferences-data">{!! json_encode(App\Misc\BrowserApp::preferencesData($user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
