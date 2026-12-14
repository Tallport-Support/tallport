@extends('layouts.app')

@if ($sidebar_counts['folders'][$folder->id] ?? 0)
    @section('title', '('.$sidebar_counts['folders'][$folder->id].') '.$folder->getTypeName().' - '.$mailbox->name)
@else
    @section('title', $folder->getTypeName().' - '.$mailbox->name)
@endif

{{-- A folder's list, without a conversation beside it (an empty folder, a narrow window), drawn by the
     router (public/js/app/inboxpage.js) in place of the app's other pages too, from the API's answers
     given here (App\Misc\BrowserApp::inboxData()). Its parts are there from the start, for the page
     not to move as it's drawn. --}}
@section('app_routes', 'app')
@section('split_class', 'app-workspace--empty')
@section('list_toolbar')
    <div class="conv-list-toolbar-host"></div>
@endsection
@section('list')
    <div class="conv-list-host"></div>
@endsection
@section('toolbar')
    <div class="conv-toolbar-host"></div>
@endsection
@section('inspector_label', __('Customer'))
@section('inspector')
    <div class="conv-inspector-host"></div>
@endsection

@section('content')
    <script type="application/json" class="app-inbox-data">{!! json_encode(App\Misc\BrowserApp::inboxData(Auth::user(), $folder), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
