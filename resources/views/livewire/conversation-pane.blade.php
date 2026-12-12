{{-- The server's part of the open conversation (App\Livewire\ConversationPane): its composer and who
     is writing a reply. The browser draws the rest, its heading and history, and puts this part in
     its place (public/js/app/pane.js): under the heading in the email view, docked below the
     history in the chat view. Another conversation opens in it in place. --}}
<div class="conv-pane" data-app-server-pane>
    @action('conversation.after_subject_block', $conversation, $mailbox)
    @include('conversations/partials/typing_line')
    <livewire:conversation-composer wire:key="composer-{{ $conversation->id }}" :conversation="$conversation" :to-customers="$to_customers" :cc="$cc" :from-aliases="$from_aliases" :from-alias="$from_alias" :chat="$chat_view" />
</div>
