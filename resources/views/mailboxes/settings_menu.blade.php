{{-- A mailbox's settings pages in the list column (mailboxes/sidebar_menu), the open one current, drawn
     in the browser (js/app/mailboxsettings.js) with the settings the open page shows. Modules add
     their pages with mailboxes.settings.menu (links). It scrolls by itself, as the column's list does. --}}
<nav class="mailbox-settings f-pane__scroll" aria-label="{{ __('Mailbox Settings') }}">
    <x-fruit::page align="start" style="--f-page-background: var(--f-grouped-background)">
        <div class="mailbox-settings-host" data-app-mailbox-menu></div>
        <script type="application/json" class="app-mailbox-settings-data">{!! json_encode(App\Misc\BrowserApp::mailboxSettingsData(Auth::user(), $mailbox, (string) Route::currentRouteName()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</nav>
