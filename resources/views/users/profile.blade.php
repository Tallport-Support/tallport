@extends('layouts.app')

@section('title', $own ? __('Profile') : $user->getFullName())

@section('title_full', __('Edit User').' - '.$user->getFullName())

{{-- One's own Profile (/profile): a level beside the sidebar. Someone in Settings › Users (oneself
     too): Users, then the person, managed. --}}
@section('drilldown')
    @if ($own)
        @include('users/columns/own_profile', ['user_section' => null])
    @else
        @include('users/columns/users')
        @include('users/columns/user', ['user_section' => null])
    @endif
@endsection
