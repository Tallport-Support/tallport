@extends('layouts.app')

@section('title_full', $customer->getFullName(true).' - '.__('Customer Profile'))
@section('body_class', 'sidebar-no-height')

@section('body_attrs')@parent data-customer_id="{{ $customer->id }}"@endsection

{{-- A customer's page (conversations, edit, merge or nostr), drawn by the browser (public/js/app/customer.js)
     from the API's answers given here (App\Misc\BrowserApp::customerData()). --}}
@if ($tab == 'conversations')
    @section('aside')
        <div class="profile-preview" data-app-customer-card></div>
    @endsection
@else
    @section('page_width', $tab == 'nostr' ? 'medium' : 'narrow')
    @section('sidebar')
        <div data-app-customer-tabs></div>
    @endsection
    @if ($tab != 'nostr')
        @section('page_footer')
            <div class="customer-footer" data-app-customer-footer></div>
        @endsection
    @endif
@endif

@section('content')
    @if ($tab == 'conversations')
        <div data-app-customer-tabs></div>
    @endif
    <div class="customer-page" data-app-customer></div>
    <script type="application/json" class="app-customer-data">{!! json_encode(App\Misc\BrowserApp::customerData(Auth::user(), $customer, $tab), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
