{{-- The first data of a webhook beside API & Webhooks (settings/view), drawn in the browser (js/app/apisettings.js). --}}
<script type="application/json" class="app-webhook-data">{!! json_encode(App\Misc\BrowserApp::webhookData(auth()->user(), $webhook->id), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
