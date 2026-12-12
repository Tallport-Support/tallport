{{-- A note edited (a FruitUI remote dialog): public/js/app/pane.js saves it through the API (Message/set). --}}
<div class="f-stack modal-form thread-editor-container @if ($thread->type == \App\Thread::TYPE_NOTE) conv-note-block @endif" data-thread_id="{{ $thread->id }}">
    <x-editor class="thread-editor" :id="'thread-editor-'.$thread->id" rows="8" :aria-label="__('Message')" :upload-url="route('conversations.upload')" :markdown="$thread->body_markdown !== null">{{ $thread->body_markdown ?? \Helper::stripDangerousTags($thread->body) }}</x-editor>
</div>
<footer class="f-dialog__footer">
    <x-fruit::button type="button" x-data x-on:click="$el.closest('dialog').close()">{{ __('Cancel') }}</x-fruit::button>
    <x-fruit::button type="button" variant="primary" class="thread-edit-save">{{ __('Save') }}</x-fruit::button>
</footer>
