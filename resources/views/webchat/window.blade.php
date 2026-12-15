<!doctype html>
{{-- The website chat's window (WebChatController::window()): in the frame the website's script
     (public/t/t.js) places, or on its own page (the website's "Chat with us" link). public/js/webchat.js
     draws it, from chat-config. Every address is relative to /t/, so a website can serve the folder
     through its own domain. --}}
<html lang="{{ app()->getLocale() }}" dir="{{ \Helper::isLocaleRtl() ? 'rtl' : 'ltr' }}" class="fruit-ui" data-theme="system" data-fruit-accent="{{ $accent }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="robots" content="noindex">
    <title>{{ __('Chat with :name', ['name' => $team]) }}</title>
    <link rel="stylesheet" href="s?v={{ \App\WebChat\WebChat::assetVersion('s') }}">
    <script src="j?v={{ \App\WebChat\WebChat::assetVersion('j') }}" defer></script>
</head>
<body>
    <div id="chat"></div>
    <script type="application/json" id="chat-config">{!! json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <noscript><p class="widget-noscript">{{ __('Turn on JavaScript to chat with :name.', ['name' => $team]) }}</p></noscript>
</body>
</html>
