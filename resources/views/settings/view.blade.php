@extends('layouts.app')

@section('title', $section_name)

@section('title_full', __('Settings').' - '.$section_name)

{{-- A module's settings section as a level beside the sidebar (layouts/app), with its Save button at
     the end; Tallport's own are drawn in the browser (app, js/app/appsettings.js). --}}
@section('drilldown')
    <x-fruit::drilldown-column :title="$section_name" :id="'settings-'.$section">
        <x-fruit::page width="narrow">
            @include('partials/flash_messages')
            @include(\Eventy::filter('settings.view', 'settings/'.$section, $section))
            @hasSection('page_footer')
                <div class="f-row settings-form__actions">@yield('page_footer')</div>
            @endif
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
