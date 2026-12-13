{{-- A webhook as a level beside API & Webhooks (settings/view), drawn in the browser (js/app/apisettings.js):
     saved as it changes; a new one is added with its button, then opens as its own level. --}}
<x-fruit::drilldown-column :title="$webhook->exists ? __('Webhook') : __('Add Webhook')" id="settings-webhook">
    <x-slot:back><x-fruit::back-link :href="route('settings', ['section' => 'api'])" wire:navigate>{{ $section_name }}</x-fruit::back-link></x-slot:back>
    <x-fruit::page width="narrow">
        <div class="settings-form" data-app-webhook></div>
        <script type="application/json" class="app-webhook-data">{!! json_encode(App\Misc\BrowserApp::webhookData(auth()->user(), $webhook->id), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    </x-fruit::page>
</x-fruit::drilldown-column>
