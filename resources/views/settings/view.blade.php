@extends('layouts.app')

@section('title', $section_name)

@section('title_full', __('Settings').' - '.$section_name)

{{-- A module's settings section, a level beside Settings' sidebar (js/app/modulepage.js), with its Save button at
     the end; Tallport's own are drawn in the browser (app, js/app/appsettings.js). --}}
@section('content')
    @include('partials/flash_messages')
    @include(\Eventy::filter('settings.view', 'settings/'.$section, $section))
    @hasSection('page_footer')
        <div class="f-row settings-form__actions">@yield('page_footer')</div>
    @endif
@endsection
