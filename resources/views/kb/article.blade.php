@extends('layouts.app')

@section('title', $article->title)

@section('main_class', 'fruit-ui')

@section('page_width', 'medium')

{{-- The knowledge base's pages open in place of one another and of the app's others (js/app/router.js). --}}
@section('app_routes', 'app')

@section('sidebar')
    @include('kb/sidebar_menu', ['category' => (string) $article->category, 'kb_action' => $article->canBeEditedBy(Auth::user()) ? ['url' => route('kb.edit', ['id' => $article->id]), 'label' => __('Edit')] : null])
@endsection

{{-- An article: drawn in the browser (js/app/kb.js), brought with the page. --}}
@section('content')
    <script type="application/json" class="app-kb-data">{!! json_encode($kb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
