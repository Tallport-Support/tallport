@extends('layouts.app')

@section('title', __('Knowledge Base'))

@section('main_class', 'fruit-ui')

@section('page_width', 'medium')

{{-- The knowledge base's pages open in place of one another and of the app's others (js/app/router.js). --}}
@section('app_routes', 'app')

@section('sidebar')
    @include('kb/sidebar_menu', ['kb_action' => $can_manage ? ['url' => route('kb.create', $category !== '' && $category != '-' ? ['category' => $category] : []), 'label' => __('New Article')] : null])
@endsection

{{-- The articles, found as you type: drawn in the browser (js/app/kb.js), the first ones brought with the page. --}}
@section('content')
    <script type="application/json" class="app-kb-data">{!! json_encode($kb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection
