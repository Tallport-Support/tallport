@extends('layouts.app')

@section('title', __('Change Your Password'))

{{-- Profile › Change Your Password (one's own), drawn in the browser (js/app/preferences.js) and
     saved with its button: the current password goes with the new one. --}}
@section('drilldown')
    <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData($user, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
