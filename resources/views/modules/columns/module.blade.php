{{-- A module as a drill-down level beside the Modules (layouts/app): what it is, what it needs, its new
     version, and activating, deactivating or deleting it (js/app/modules.js). --}}
<x-fruit::drilldown-column :title="$module['name']" id="module">
    <x-slot:back><x-fruit::back-link :href="route('modules')" wire:navigate>{{ __('Modules') }}</x-fruit::back-link></x-slot:back>
    <x-fruit::page width="narrow">
        <div class="modules-host" data-app-module></div>
    </x-fruit::page>
</x-fruit::drilldown-column>
