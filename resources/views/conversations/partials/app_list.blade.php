{{-- A folder's conversations, drawn by the browser (public/js/app/list.js) from the API's answers
     given here (App\Misc\BrowserApp::listData()), then from the browser's copy and the API. --}}
<div class="conv-list-host" data-app-list data-folder-id="{{ $folder->id }}" @if (!empty($current_id)) data-current-id="{{ $current_id }}" @endif></div>
<script type="application/json" class="app-list-data">{!! json_encode(App\Misc\BrowserApp::listData(Auth::user(), $folder), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
{{-- Beside an empty list drawn at once: no conversation (as livewire/conversation-pane-none; conversations.js). --}}
<template id="conv-row-parts">
    <div class="conv-pane conv-pane--none" data-part="pane-none">
        @include('conversations/partials/no_conversation')
    </div>
</template>
