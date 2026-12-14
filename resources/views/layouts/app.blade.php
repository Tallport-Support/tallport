<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (Helper::isLocaleRtl()) dir="rtl" @endif data-fruit-accent="{{ App\Misc\Branding::accent(Auth::user()) }}">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    
    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if (Auth::check())
        <meta name="login-url" content="{{ route('login') }}">
    @endif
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
    @if (Auth::user())
        {{-- The app the browser runs (App\Misc\BrowserApp): where its modules are, fetched at once. --}}
        <script type="importmap" {!! \Helper::cspNonceAttr() !!}>{!! json_encode(App\Misc\BrowserApp::importMap(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
        @foreach (App\Misc\BrowserApp::preloads() as $module_url)
            <link rel="modulepreload" href="{{ $module_url }}">
        @endforeach
    @endif
</head>
<body class="fruit-ui locale-{{ app()->getLocale() }} @if (Helper::isLocaleRtl()) rtl @endif @if (!Auth::user()) user-is-guest @endif @if (Auth::user() && Auth::user()->isAdmin()) user-is-admin @endif @yield('body_class') @action('body.class')" @yield('body_attrs') @if (Auth::user()) data-auth_user_id="{{ Auth::user()->id }}" data-rendered-at="{{ time() }}" data-send-keys="{{ json_encode(App\Misc\KeyboardShortcuts::SEND) }}" data-inbox="{{ json_encode(App\Inbox\Sync::config(Auth::user())) }}" @endif @if (Auth::user() && Auth::user()->hasKeyboardShortcuts()) data-keyboard-shortcuts="1" @endif>
<div id="app">

        @php
            // Embedded in another page (x_embed), or printed: the page alone, without the app around it.
            $app_shell = Auth::user() && empty(app('request')->x_embed) && empty(app('request')->input('print')) && empty($__env->yieldContent('guest_mode'));
        @endphp
        @if ($app_shell)
            {{-- One FruitUI workspace, composed as in FruitUI's Support example: the
                 app sidebar, the list (list section), the page (toolbar and content
                 sections) and an inspector (inspector section). Each pane scrolls
                 by itself; a toolbar row runs across the top. --}}
            @php
                $has_list = trim($__env->yieldContent('list')) !== '';
                $has_list_toolbar = trim($__env->yieldContent('list_toolbar')) !== '';
                // Settings: one bar for every page, as the pane's toolbar (Back on nested pages, the title,
                // the page's actions; x-page-nav sends them, else the page's title).
                $is_settings = App\Misc\Sidebar::isSettings();
                $settings_bar = $is_settings ? trim($__env->yieldPushContent('settings_bar')) : '';
                $has_toolbar = $is_settings || trim($__env->yieldContent('toolbar')) !== '';
                $has_inspector = trim($__env->yieldContent('inspector')) !== '';
            @endphp
            @hasSection('drilldown')
                {{-- Settings as a drill-down (FruitUI): the sidebar, then a column per level, each opened
                     from a row of the one before; the window shows the deepest levels that fit. --}}
                {{-- The sidebar keeps the width set in the app (its splitter, Helper::columnWidthsStyle()). --}}
                <x-fruit::workspace frame="fill" class="app-drilldown" :style="\App\Misc\Helper::columnWidthsStyle()" :aria-label="__('Settings')">
                    <h1 class="f-sr-only">@yield('title')</h1>
                    {{-- Settings pages may be drawn here by the browser (js/app/router.js). --}}
                    <x-fruit::drilldown x-data="fruitDrilldown" :data-app-routes="$is_settings ? '' : null">
                        @include('partials/app_sidebar', ['sidebar_column' => true])
                        @yield('drilldown')
                    </x-fruit::drilldown>
                </x-fruit::workspace>
            @else
            <x-fruit::workspace frame="fill" :style="\App\Misc\Helper::columnWidthsStyle()" class="app-workspace {{ $__env->yieldContent('split_class') }}" :aria-label="\Config::get('app.name')" :data-list="$has_list ? '' : null" :data-inspector="$has_inspector ? '' : null">
                <header class="f-toolbar app-workspace__brand">
                    <button type="button" class="f-button f-button--ghost f-button--icon app-sidebar-toggle" aria-controls="app-sidebar" aria-expanded="false" x-data x-on:click="$el.setAttribute('aria-expanded', document.body.classList.toggle('app-sidebar-open'))" aria-label="{{ __('Toggle Navigation') }}"><x-icon.menu class="f-icon" aria-hidden="true" /></button>
                    @include('partials/app_sidebar_brand')
                    {{-- The way back out of Settings: in the column's bar, not in its list, at its far end
                         (across from the logo). --}}
                    @if (App\Misc\Sidebar::isSettings())
                        <span class="f-toolbar__spacer"></span>
                        <x-fruit::back-link :href="url('/')" class="app-sidebar__back">{{ __('Inbox') }}</x-fruit::back-link>
                    @endif
                </header>
                @include('partials/app_sidebar')

                @if ($has_list && $has_list_toolbar)
                    <header class="f-toolbar app-workspace__list-toolbar">@yield('list_toolbar')</header>
                @endif
                {{-- Also on a page without one (hidden), for its splitter and a page drawn in its place that has one (js/app/router.js). --}}
                <section id="app-list" class="f-pane f-pane--column f-pane--border-end app-workspace__list @if (!$has_list_toolbar) app-workspace__pane--full @endif" aria-label="{{ __('Conversations') }}">
                    @yield('list')
                </section>

                @if ($is_settings)
                    <header class="f-toolbar app-workspace__toolbar settings-toolbar">
                        @if ($settings_bar !== '')
                            {!! $settings_bar !!}
                        @else
                            <h1 class="settings-toolbar__title">@yield('title')</h1>
                        @endif
                    </header>
                @elseif ($has_toolbar)
                    <header class="f-toolbar app-workspace__toolbar">@yield('toolbar')</header>
                @endif
                <main id="app-content" class="f-pane f-pane--column app-workspace__content app-main @yield('main_class') @if (!$has_toolbar) app-workspace__pane--full @endif">
                    <div class="f-pane__scroll" id="app-content-scroll">
                        @if (Auth::user())
                            {{-- Offline: what the browser's copy shows (public/js/conversations.js); what needs the server is disabled. --}}
                            <x-fruit::alert tone="warning" class="app-offline" role="status" hidden>{{ __('Offline: showing the copy saved in this browser.') }}</x-fruit::alert>
                        @endif
                        @if (($browser_check = \Helper::checkBrowser()) && $browser_check['msg'])
                            <x-fruit::alert tone="danger">{{ $browser_check["msg"] }}</x-fruit::alert>
                        @endif
                        @hasSection('page_width')
                            {{-- A settings or detail page: one column (FruitUI's page) for its tabs and
                                 content, with its save bar (page_footer) kept in view; a settings page
                                 starts at the pane's edge (page_align start), a detail page is centred. --}}
                            <x-fruit::page :width="$__env->yieldContent('page_width')" :align="trim($__env->yieldContent('page_align')) ?: 'center'" :data-app-routes="trim($__env->yieldContent('app_routes')) ?: null" class="app-page" style="--f-page-background: var(--f-grouped-background)" x-data="{ dirty: false }" x-on:input="dirty = true" x-on:change="dirty = true">
                                {{-- Its tabs (x-page-nav) under the header, spaced by the page. --}}
                                @hasSection('sidebar')
                                    <x-slot:nav>@yield('sidebar')</x-slot:nav>
                                @endif
                                <div class="content @yield('content_class')">
                                    @yield('content')
                                </div>
                                @hasSection('page_footer')
                                    <x-slot:footer>
                                        <p class="f-help" role="status"><span x-show="dirty" x-cloak>{{ __('You have unsaved changes.') }}</span></p>
                                        @yield('page_footer')
                                    </x-slot:footer>
                                @endif
                            </x-fruit::page>
                        @else
                        @yield('sidebar')
                        @if ($__env->yieldContent('aside'))
                            {{-- A page beside its card (a customer's conversations), which may be drawn in place of the app's other pages too. --}}
                            <div class="layout-2col" @if (trim($__env->yieldContent('app_routes')) !== '') data-app-routes="{{ trim($__env->yieldContent('app_routes')) }}" @endif>
                                <div class="sidebar-2col">
                                    @yield('aside')
                                </div>
                                <div class="content-2col">
                                    @yield('content')
                                </div>
                            </div>
                        @else
                            {{-- Plain content (Search), which may be drawn in place of the app's other pages (js/app/router.js). --}}
                            <div class="content @yield('content_class')" @if (trim($__env->yieldContent('app_routes')) !== '') data-app-routes="{{ trim($__env->yieldContent('app_routes')) }}" @endif>
                                @yield('content')
                            </div>
                        @endif
                        @endif
                        @include('partials/app_footer', ['footer_hidden' => $has_list])
                    </div>
                </main>

                @if ($has_inspector)
                    <header class="f-toolbar app-workspace__inspector-toolbar">@yield('inspector_toolbar')</header>
                @endif
                {{-- Also on a page without one (hidden), for its splitter and a page drawn in its place that has one (js/app/router.js). --}}
                <aside id="app-inspector" class="f-pane f-pane--scroll f-pane--border-start app-workspace__inspector" aria-label="@yield('inspector_label', __('Details'))">
                    @yield('inspector')
                </aside>

                <x-fruit::splitter pane="app-sidebar" flexible="app-content" variable="--f-sidebar-width" :min="200" :max="320" :reserve="360" :aria-label="__('Navigation')" class="app-workspace__splitter" style="--f-splitter-column: 1" />
                <x-fruit::splitter pane="app-list" flexible="app-content" variable="--f-list-width" :min="280" :max="520" :reserve="360" :aria-label="__('Conversations')" class="app-workspace__splitter app-workspace__splitter--list" style="--f-splitter-column: 2" />
                <x-fruit::splitter pane="app-inspector" flexible="app-content" variable="--f-inspector-width" :min="220" :max="380" :reserve="360" edge="start" :aria-label="__('Details')" class="app-workspace__splitter app-workspace__splitter--inspector" />
            </x-fruit::workspace>
            @endif
        @else
            @if (($browser_check = \Helper::checkBrowser()) && $browser_check['msg'])
                <x-fruit::alert tone="danger">{{ $browser_check["msg"] }}</x-fruit::alert>
            @endif
            {{-- Which may be drawn by the browser (js/app/router.js, shell.js's window without the app). --}}
            <div class="content @yield('content_class')" @if (trim($__env->yieldContent('app_routes')) !== '') data-app-routes="{{ trim($__env->yieldContent('app_routes')) }}" @endif>
                @yield('content')
            </div>
        @include('partials/app_footer')
        @endif
    </div>

    @include('partials/floating_flash_messages')

    @yield('body_bottom')
    @action('layout.body_bottom')

    {{-- Scripts --}}
    @php
        try {
    @endphp
    {!! Minify::javascript(\Eventy::filter('javascripts', array('/js/lang.js', '/js/builds/vars.js', '/js/laroute.js', '/js/push/push.min.js', '/vendor/fruitui/editor.global.js', '/js/tallport.js', '/js/users.js', '/js/conversations.js', '/js/main.js', '/js/inbox.js', '/js/shortcuts.js', '/js/attachments.js'))) !!}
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
    {{-- FruitUI's components on the server's pages: Alpine (FruitUI's standalone build) starts once the
         page and what it registers (alpine:init) are there. --}}
    {!! Minify::javascript(['/vendor/fruitui/standalone.global.js']) !!}
    @if (Auth::user())
        <script type="application/json" id="app-config">{!! json_encode(App\Misc\BrowserApp::config(Auth::user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        <script type="module" src="{{ App\Misc\BrowserApp::entry() }}" {!! \Helper::cspNonceAttr() !!}></script>
    @endif
</body>
</html>
