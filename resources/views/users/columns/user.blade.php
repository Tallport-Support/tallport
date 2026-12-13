{{-- A person as a drill-down level (layouts/app), with the open page's row ($user_section) current
     (js/app/accounts.js, from the accounts Settings › Users brings). --}}
<x-fruit::drilldown-column :title="$user->getFullName()" id="user">
    <x-slot:back><x-fruit::back-link :href="route('users')" wire:navigate>{{ __('Users') }}</x-fruit::back-link></x-slot:back>
    <x-fruit::page width="narrow">
        <div class="accounts-host" data-app-user></div>
    </x-fruit::page>
</x-fruit::drilldown-column>
