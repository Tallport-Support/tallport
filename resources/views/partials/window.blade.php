{{-- The window until the browser draws it (App\Misc\BrowserApp::window(), js/app/shell.js), with the same panes for
     nothing to move then: the sidebar's, the inbox's list, toolbar and inspector or a mailbox's settings' list, and the
     page on its way, or a module's own (the content section), which then shows in the browser's window
     (js/app/modulepage.js). --}}
@php
    $window_style = \Helper::columnWidthsStyle();
    $window_list = $window['inbox'] || $window['settings'];
    $browser_check = \Helper::checkBrowser();
@endphp
@if ($window['kind'] == 'settings')
    <x-fruit::workspace frame="fill" class="app-drilldown" :style="$window_style" :aria-label="__('Settings')">
        <x-fruit::drilldown>
            <nav class="f-pane--scroll f-sidebar f-drilldown__column app-sidebar app-sidebar--column" aria-label="{{ __('Navigation') }}">
                <div class="app-sidebar__brand-row">@include('partials/app_sidebar_brand')</div>
            </nav>
            @if ($module_page)
                <x-fruit::drilldown-column :title="$module_page['title']" id="module">
                    <x-fruit::page width="narrow">@include('partials/window_page')</x-fruit::page>
                </x-fruit::drilldown-column>
            @else
                <div class="f-drilldown__column">@include('partials/window_page')</div>
            @endif
        </x-fruit::drilldown>
    </x-fruit::workspace>
@elseif ($window['kind'] == 'app')
    <x-fruit::workspace frame="fill" :style="$window_style" class="app-workspace{{ $window['conversation'] || $window['settings'] ? ' split-view--open' : '' }}" :aria-label="config('app.name')" :data-list="$window_list ? '' : null" :data-inspector="$window['inbox'] ? '' : null">
        <header class="f-toolbar app-workspace__brand">
            <span class="f-button f-button--ghost f-button--icon app-sidebar-toggle"><x-icon.menu class="f-icon" aria-hidden="true" /></span>
            @include('partials/app_sidebar_brand')
        </header>
        <nav class="f-pane f-pane--column f-pane--scroll f-pane--border-end f-sidebar app-sidebar" aria-label="{{ __('Navigation') }}"></nav>
        @if ($window_list)
            <header class="f-toolbar app-workspace__list-toolbar"></header>
            <section class="f-pane f-pane--column f-pane--border-end app-workspace__list" aria-label="{{ $window['inbox'] ? __('Conversations') : __('Mailbox Settings') }}"></section>
        @endif
        @if ($window['inbox'])
            <header class="f-toolbar app-workspace__toolbar"></header>
        @endif
        <main class="f-pane f-pane--column app-workspace__content app-main {{ $window['inbox'] ? '' : 'app-workspace__pane--full' }}">
            <div class="f-pane__scroll">
                @if ($module_page && $module_page['mailbox'])
                    <x-fruit::page width="narrow" align="start" class="app-page" style="--f-page-background: var(--f-grouped-background)">
                        <x-slot:nav>
                            <div class="page-nav"><div class="page-nav__header"><div class="page-nav__title"><h1>{{ $module_page['title'] }}</h1></div></div></div>
                        </x-slot:nav>
                        @include('partials/window_page')
                    </x-fruit::page>
                @else
                    @include('partials/window_page')
                @endif
            </div>
        </main>
        @if ($window['inbox'])
            <header class="f-toolbar app-workspace__inspector-toolbar"></header>
            <aside class="f-pane f-pane--scroll f-pane--border-start app-workspace__inspector" aria-label="{{ __('Customer') }}"></aside>
        @endif
    </x-fruit::workspace>
@else
    @include('partials/window_page')
@endif
