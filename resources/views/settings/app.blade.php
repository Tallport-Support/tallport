{{-- A section of Settings drawn in the browser (js/app/appsettings.js, aisettings.js). --}}
<div class="settings-form" data-app-settings></div>
<script type="application/json" class="app-settings-data">{!! json_encode(App\Misc\BrowserApp::appSettingsData(auth()->user(), $section), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
