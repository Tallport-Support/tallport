@extends('layouts.app')

@section('title_full', '#'.$conversation->number.' '.$conversation->getSubject().($customer ? ' - '.$customer->getFullName(true) : ''))

@if (app('request')->input('print'))
    @section('body_class', 'body-conv print')
@else
    @section('body_class', 'body-conv')
@endif

@section('body_attrs')@parent data-conversation_id="{{ $conversation->id }}" data-mailbox_id="{{ $conversation->mailbox_id }}" data-folder_id="{{ $folder->id }}" data-pane-version="{{ App\Inbox\Sync::paneVersions([$conversation])[$conversation->id] }}"@endsection
{{-- Its address beside the folder shown (App\Misc\Addresses), whatever address opened it (a folder's,
     the link to share, an older one): reload and Back come back here. And a message to scroll to. --}}
@section('body_attrs')@parent data-page-url="{{ App\Misc\Addresses::forConversation($conversation, $folder, request()->attributes->get('focus_thread_id')) }}" @if (request()->attributes->get('focus_thread_id')) data-focus-thread="{{ request()->attributes->get('focus_thread_id') }}" @endif@endsection

@if (!empty($list))
    {{-- The folder's conversations beside the conversation. --}}
    @section('split_class', 'split-view--open')
    @section('list_toolbar')
        <livewire:conversation-list-toolbar :folder="$folder" />
    @endsection
    @section('list')
        @include('mailboxes/partials/list_search', ['mailbox' => $list['mailbox']])
        @include('conversations/partials/app_list', ['folder' => $folder, 'current_id' => $conversation->id])
    @endsection
@endif

@section('toolbar')
    <livewire:conversation-toolbar :conversation="$conversation" :folder="$folder" />
@endsection

@section('inspector_label', __('Customer'))
@section('inspector_toolbar')
    <button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" x-data x-on:click="$el.closest('.app-workspace').dataset.view = ''" aria-label="{{ __('Back') }}" title="{{ __('Back') }}"><x-icon.chevron-left class="f-icon" aria-hidden="true" /></button>
    <h2 class="app-inspector-title">{{ __('Customer') }}</h2>
@endsection

@section('inspector')
    <livewire:conversation-inspector :conversation="$conversation" :folder="$folder" />
@endsection

@section('content')
    @include('partials/flash_messages')

    {{-- The conversation, drawn by the browser (public/js/app/pane.js) from the API's answers given
         here (App\Misc\BrowserApp::paneData()), around the server's part: its composer. --}}
    <div class="conv-app-pane" data-app-pane></div>
    <script type="application/json" class="app-pane-data">{!! json_encode(App\Misc\BrowserApp::paneData(Auth::user(), $conversation), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <livewire:conversation-pane :conversation="$conversation" :folder="$folder" />
@endsection
