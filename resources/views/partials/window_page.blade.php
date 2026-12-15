{{-- What the window shows (partials/window): the page on its way, or a module's. --}}
@if ($browser_check['msg'])
    <x-fruit::alert tone="danger">{{ $browser_check['msg'] }}</x-fruit::alert>
@endif
<div class="content">
    @if ($module_page)
        <div data-app-page="{{ json_encode($module_page) }}">
            @yield('sidebar')
            @yield('content')
        </div>
    @else
        @include('partials/app_loading')
    @endif
</div>
