@extends('layouts.app')

@section('title', __('New User'))

{{-- Settings › Users › New User: levels (layouts/app), created with its button (js/app/accounts.js). --}}
@section('drilldown')
    @include('users/columns/users', ['user' => null, 'user_section' => 'create'])
    <x-fruit::drilldown-column :title="__('Create a New User')" id="user-create">
        <x-slot:back><x-fruit::back-link :href="route('users')" wire:navigate>{{ __('Users') }}</x-fruit::back-link></x-slot:back>
        <x-fruit::page width="narrow">
            <div class="accounts-host" data-app-user-create></div>
        </x-fruit::page>
    </x-fruit::drilldown-column>
@endsection
