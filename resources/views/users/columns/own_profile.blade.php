{{-- One's own Profile as a level (layouts/app), with the open page's row ($user_section) current
     (js/app/accounts.js). --}}
<x-fruit::drilldown-column :title="__('Profile')" id="user">
    <x-fruit::page width="narrow">
        <div class="accounts-host" data-app-profile></div>
        <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user(), auth()->id(), $user_section ?? null, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
