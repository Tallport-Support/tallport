@extends('mailboxes/layout_page')

@section('page_width', 'wide')

@section('title_full', __('Mailbox Permissions').' - '.$mailbox->name)

{{-- Who opens the mailbox and what they may do in it, saved as it changes, drawn in the browser
     (js/app/mailboxsettings.js) from the settings the list of its pages comes with. --}}
@section('content')
@endsection
