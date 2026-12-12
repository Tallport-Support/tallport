{{-- The conversation's column without one (App\Livewire\ConversationPane): an empty folder. The
     page then hides the toolbar and the customer (app-workspace--empty, public/js/conversations.js). --}}
<div class="conv-pane conv-pane--none" data-app-server-pane>
    @include('conversations/partials/no_conversation')
</div>
