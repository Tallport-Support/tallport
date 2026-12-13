{{-- Settings › Modules as a drill-down level (layouts/app): new versions, then a row per module with
     its state, the open one current (js/app/modules.js). --}}
<x-fruit::drilldown-column :title="__('Modules')" id="modules">
    <x-slot:back><x-fruit::back-link :href="route('settings')" wire:navigate>{{ __('Settings') }}</x-fruit::back-link></x-slot:back>
    <x-fruit::page width="narrow">
        <div class="modules-host" data-app-modules></div>
        <script type="application/json" class="app-modules-data">{!! json_encode($modules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
