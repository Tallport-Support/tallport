{{-- Settings › Mailboxes as a drill-down level (layouts/app), for admins: a row per mailbox leading to its
     settings, in the mailbox, with a menu; New Mailbox asks for its name and opens its General settings.
     Drawn in the browser (js/app/mailboxsettings.js). --}}
<x-fruit::drilldown-column :title="__('Mailboxes')" id="mailboxes">
    <x-slot:back><x-fruit::back-link :href="route('settings')" wire:navigate>{{ __('Settings') }}</x-fruit::back-link></x-slot:back>
    <x-slot:actions><div class="mailbox-settings-host" data-app-mailbox-new></div></x-slot:actions>
    <x-fruit::page width="narrow">
        <div class="mailbox-settings-host" data-app-mailboxes></div>
        <script type="application/json" class="app-mailboxes-data">{!! json_encode(App\Misc\BrowserApp::mailboxesData(Auth::user()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
