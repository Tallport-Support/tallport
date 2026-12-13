@extends('mailboxes/layout_page')

@section('title_full', __('Saved Replies').' - '.$mailbox->name)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

{{-- A mailbox's saved replies, in their order (dragged, or moved up and down), a category's under
     it; drawn in the browser (js/app/savedreplies.js). --}}
@section('content')
    <div class="mailbox-settings-host" data-app-saved-replies></div>
@endsection
