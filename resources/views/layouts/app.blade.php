<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (Helper::isLocaleRtl()) dir="rtl" @endif data-fruit-accent="{{ App\Misc\Branding::accent(Auth::user()) }}">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    
    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {!! \Helper::cspMetaTag() !!}
    @php $app_name = \Eventy::filter('layout.title.name', config('app.name', 'Tallport')); @endphp
    <title>@if ($__env->yieldContent('title_full'))@yield('title_full') @elseif ($__env->yieldContent('title'))@yield('title') - {{ $app_name }} @else{{ $app_name }}@endif</title>

    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="shortcut icon" type="image/x-icon" href="@filter('layout.favicon', URL::asset('favicon.ico'))">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}" crossorigin="use-credentials">
    <link rel="mask-icon" href="{{ asset('safari-pinned-tab.svg') }}" color="#5bbad5">
    <meta name="msapplication-TileColor" content="#da532c">
    <meta name="theme-color" content="@filter('layout.theme_color', '#ffffff')">
    @action('layout.head')
    {{-- Styles --}}
    {{-- Conversation page must open immediately, so we are loading scripts present on conversation page --}}
    {{-- style.css must be the last to able to redefine styles --}}
    @php
        try {
    @endphp
    {!! Minify::stylesheet(Helper::layoutStylesheets()) !!}
    @php
        } catch (\Exception $e) {
            // Try...catch is needed to catch errors when activating a module and public symlink not created for module.
            \Helper::logException($e);
        }
    @endphp

    @yield('stylesheets')
    @action('layout.after_stylesheets')
    @if (Auth::user() || !empty($guest))
        {{-- The app the browser runs (App\Misc\BrowserApp): where its modules are, fetched at once. --}}
        <script type="importmap" {!! \Helper::cspNonceAttr() !!}>{!! json_encode(App\Misc\BrowserApp::importMap(!Auth::user()), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
        @foreach (App\Misc\BrowserApp::preloads(!Auth::user()) as $module_url)
            <link rel="modulepreload" href="{{ $module_url }}">
        @endforeach
    @endif
</head>
<body class="fruit-ui locale-{{ app()->getLocale() }} @if (Helper::isLocaleRtl()) rtl @endif @if (!Auth::user()) user-is-guest @endif @if (Auth::user() && Auth::user()->isAdmin()) user-is-admin @endif @yield('body_class') @action('body.class')" @yield('body_attrs') @if (Auth::user()) data-auth_user_id="{{ Auth::user()->id }}" data-rendered-at="{{ time() }}" data-send-keys="{{ json_encode(App\Misc\KeyboardShortcuts::SEND) }}" data-inbox="{{ json_encode(App\Inbox\Sync::config(Auth::user())) }}" @endif @if (Auth::user() && Auth::user()->hasKeyboardShortcuts()) data-keyboard-shortcuts="1" @endif>
@php
    // The window around the page (the browser draws it, js/app/shell.js), and a module's page when it's
    // one: a view of its own on this layout, among a mailbox's settings with mailboxes/sidebar_menu.
    $settings_mailbox = $__env->hasSection('settings_mailbox') ? $mailbox : null;
    $window = Auth::user() ? App\Misc\BrowserApp::window(Auth::user(), [
        'mailbox' => $mailbox ?? null, 'folder' => $folder ?? null, 'conversation' => $conversation ?? null, 'settings_mailbox' => $settings_mailbox,
    ]) : null;
    $module_page = $window && trim($__env->yieldContent('content')) !== ''
        ? App\Misc\BrowserApp::modulePage(trim($__env->yieldContent('title')) ?: (trim($__env->yieldContent('title_full')) ?: $app_name), $settings_mailbox) : null;
@endphp
<div id="app">
    @if ($window)
        @include('partials/window')
    @else
        @if (($browser_check = \Helper::checkBrowser()) && $browser_check['msg'])
            <x-fruit::alert tone="danger">{{ $browser_check['msg'] }}</x-fruit::alert>
        @endif
        <div class="content">
            @yield('content')
        </div>
        @if (empty(request()->x_embed))
            <div class="footer">{!! App\Misc\BrowserApp::footer(null) !!}</div>
        @endif
    @endif
</div>

    @yield('body_bottom')
    @action('layout.body_bottom')

    {{-- Scripts --}}
    @php
        try {
    @endphp
    {!! Minify::javascript(\Eventy::filter('javascripts', array('/js/lang.js', '/js/builds/vars.js', '/js/laroute.js', '/js/push/push.min.js', '/js/tallport.js', '/js/conversations.js', '/js/main.js', '/js/inbox.js', '/js/shortcuts.js', '/js/attachments.js'))) !!}
    @php
        } catch (\Exception $e) {
            // To prevent 500 errors on update.
            // Also catches errors when activating a module and public symlink not created for module.
            if (strstr($e->getMessage(), 'vars.js')) {
                \Artisan::call('tallport:generate-vars');
            }
            \Helper::logException($e);
        }
    @endphp
    @yield('javascripts')
    {{-- What modules add inline, only when they do: no empty script on every page. --}}
    @php ob_start(); @endphp
    @yield('javascript')
    @action('javascript', $__env->yieldContent('javascripts'))
    @php $inline_javascript = trim(ob_get_clean()); @endphp
    @if ($inline_javascript !== '')
        <script type="text/javascript" {!! \Helper::cspNonceAttr() !!}>
            {!! $inline_javascript !!}
        </script>
    @endif
    @if (Auth::user() && Auth::user()->hasKeyboardShortcuts())
        @include('partials/keyboard_shortcuts')
    @endif
    @if (Auth::user() || !empty($guest))
        <script type="application/json" id="app-config">{!! json_encode($window ? App\Misc\BrowserApp::config(Auth::user()) + ['window' => $window] : $guest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        <script type="module" src="{{ App\Misc\BrowserApp::entry(!Auth::user()) }}" {!! \Helper::cspNonceAttr() !!}></script>
    @endif
</body>
</html>
