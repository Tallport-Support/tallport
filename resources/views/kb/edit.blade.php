@extends('layouts.app')

@section('page_width', 'medium')

@section('title', $article->exists ? $article->title : __('New Article'))

@section('main_class', 'fruit-ui')

@section('sidebar')
    @include('kb/sidebar_menu', ['category' => (string) $article->category])
@endsection

{{-- An article, or a new one: its title, category, mailbox and text; drawn in the browser
     (js/app/kb.js), saved with its button. --}}
@section('content')
    <div class="page-content kb" data-app-kb></div>
    <script type="application/json" class="app-kb-data">{!! json_encode($kb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
