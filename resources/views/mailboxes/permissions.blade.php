@extends('mailboxes/layout_page')

@section('page_width', 'wide')

@section('title_full', __('Mailbox Permissions').' - '.$mailbox->name)

{{-- Who opens the mailbox and what they may do in it, saved as it changes, drawn in the browser
     (js/app/mailboxsettings.js). --}}
@section('content')
    <div class="page-content">
        <div class="settings-form settings-form--wide">
            <div class="mailbox-settings-host" data-app-mailbox-permissions></div>
        </div>
    </div>
@endsection
