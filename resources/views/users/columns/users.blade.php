{{-- Settings › Users as a drill-down level (layouts/app): a row per person, the open one ($user)
     current: the page, or on the way to a page of theirs ($user_section). Drawn in the browser
     (js/app/accounts.js) from the accounts brought with the page, which the levels beside it share. --}}
<x-fruit::drilldown-column :title="__('Users')" id="users">
    <x-slot:back><x-fruit::back-link :href="route('settings')" wire:navigate>{{ __('Settings') }}</x-fruit::back-link></x-slot:back>
    <x-slot:actions><a class="f-button f-button--small" href="{{ route('users.create') }}" wire:navigate>{{ __('New User') }}</a></x-slot:actions>
    <x-fruit::page width="narrow">
        <div class="accounts-host" data-app-users></div>
        <script type="application/json" class="app-users-data">{!! json_encode(App\Misc\BrowserApp::usersData(auth()->user(), $user->id ?? null, $user_section ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
