@extends('layouts.app')

@section('title', $section_name)

@section('title_full', __('Settings').' - '.$section_name)

{{-- A settings section as a level beside the sidebar (layouts/app). Tallport's own are drawn in the
     browser (settings/app, js/app/router.js), a webhook beside API & Webhooks too; a module's is
     the server's, with its Save button at the end. --}}
@section('drilldown')
    @if (in_array($section, App\Http\Controllers\SettingsController::BROWSER_SECTIONS))
        @include('settings/app')
        @isset($webhook)
            @include('settings/api_webhook')
        @endisset
    @else
        <x-fruit::drilldown-column :title="$section_name" :id="'settings-'.$section">
            <x-fruit::page width="narrow">
                @include('partials/flash_messages')
                @include(\Eventy::filter('settings.view', 'settings/'.$section, $section))
                @hasSection('page_footer')
                    <div class="f-row settings-form__actions">@yield('page_footer')</div>
                @endif
            </x-fruit::page>
        </x-fruit::drilldown-column>
    @endif
@endsection
