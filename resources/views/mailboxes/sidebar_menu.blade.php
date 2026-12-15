{{-- A module's page among a mailbox's settings, in its 'sidebar' section (layouts/app): the list column
     holds the mailbox's pages (mailboxes/settings_menu), and the page shows beside it under its title (its
     link's in mailboxes.settings.menu), with Back to the list in a narrow window. --}}
@php
    $menu_page_title = collect(App\Misc\MailboxSettings::moduleLinks($mailbox))->firstWhere('isCurrent', true)['label'] ?? null;
@endphp
@section('list_toolbar')
    <div class="app-list-title">
        <h1>{{ __('Settings') }}</h1>
        <p>{{ $mailbox->name }}</p>
    </div>
@endsection
@section('list')
    @include('mailboxes/settings_menu')
@endsection
@section('split_class', 'split-view--open')
{{-- Settings start at the pane's edge (FruitUI), as the list beside them. --}}
@section('page_align', 'start')
<x-page-nav class="mailbox-settings-nav" :label="__('Mailbox Settings')">
    <x-slot:back><x-fruit::back-link :href="route('mailboxes.update', ['id' => $mailbox->getSlug()])">{{ __('Settings') }}</x-fruit::back-link></x-slot:back>
    @if ($menu_page_title !== null)
        <x-slot:title><h1>{{ $menu_page_title }}</h1></x-slot:title>
    @endif
</x-page-nav>
