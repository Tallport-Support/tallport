{{-- The app's sidebar: All Mailboxes and the mailboxes with their folders, the rest of the app, notifications and the account,
     the same on every page (search sits at the top of the list pane), drawn by the browser (js/app/sidebar.js) from what the
     server decides it holds (BrowserApp::sidebarData()); in Settings, its pages and their search, with the same footer. --}}
@if (!empty($sidebar_column))
{{-- The first level of a drill-down (layouts/app), as FruitUI's settings example: the brand and the
     way back to the inbox at the top, then the sidebar. --}}
<nav class="f-pane--scroll f-sidebar f-drilldown__column app-sidebar app-sidebar--column" id="app-sidebar" aria-label="{{ __('Navigation') }}" @if (Helper::isLocaleRtl()) dir="rtl" @endif>
    <div class="app-sidebar__brand-row">
        @include('partials/app_sidebar_brand')
        <x-fruit::back-link :href="url('/')" wire:navigate class="app-sidebar__back">{{ __('Inbox') }}</x-fruit::back-link>
    </div>
@else
<nav class="f-pane f-pane--column f-pane--scroll f-pane--border-end f-sidebar app-sidebar" id="app-sidebar" aria-label="{{ __('Navigation') }}" @if (Helper::isLocaleRtl()) dir="rtl" @endif>
@endif
    @if (App\Misc\Sidebar::isSettings())
        {{-- Settings' search: finds settings pages by their names and what's on them (tallport.js). --}}
        <div class="f-sidebar__header app-sidebar__header" role="search">
            <x-fruit::search name="settings_q" :label="__('Search Settings')" :placeholder="__('Search Settings')" id="settings-search" class="app-settings-search" />
        </div>
    @endif

    @if (App\Misc\Sidebar::isSettings())
        @include('partials/app_sidebar_settings', ['sidebar_user' => Auth::user()])
        <div class="f-sidebar__footer app-sidebar__footer" data-app-sidebar-footer></div>
    @else
        <script type="application/json" class="app-sidebar-data">{!! json_encode(App\Misc\BrowserApp::sidebarData(Auth::user(), ...App\Misc\Sidebar::current(['mailbox' => $mailbox ?? null, 'folder' => $folder ?? null]), counts: $sidebar_counts ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endif
</nav>
