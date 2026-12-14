@extends('layouts.app')

@section('title_full', $customer->getFullName(true, true).' - '.__('Customer Profile'))

{{-- A customer's page (conversations, edit, merge or nostr), drawn by the browser (public/js/app/customer.js)
     from the API's answers given here (App\Misc\BrowserApp::customerData()), and in place of the app's
     other pages (js/app/router.js). --}}
@section('app_routes', 'app')
@if ($tab == 'conversations')
    @section('aside')
        <div class="profile-preview"></div>
    @endsection
@else
    @section('page_width', $tab == 'nostr' ? 'medium' : 'narrow')
@endif

@section('content')
    <script type="application/json" class="app-customer-data">{!! json_encode(App\Misc\BrowserApp::customerData(Auth::user(), $customer, $tab), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
