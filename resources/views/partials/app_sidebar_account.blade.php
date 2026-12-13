{{-- The sidebar's footer: notifications and the account menu. --}}
{{-- The notifications (js/app/notifications.js): the bell, with how many are unread, until it's drawn. --}}
@php
    $sidebar_unread_notifications = Auth::user()->unreadNotificationsCount();
@endphp
<div class="web-notifications-host" data-app-notifications data-unread="{{ $sidebar_unread_notifications }}">
    <details class="f-floating-disclosure f-floating-disclosure--above web-notifications">
        <summary @class(['f-button f-button--ghost f-button--icon web-notifications-trigger', 'has-unread' => $sidebar_unread_notifications]) aria-label="{{ __('Notifications') }}" title="{{ __('Notifications') }}"><x-icon.bell class="f-icon" aria-hidden="true" /></summary>
    </details>
</div>

<x-fruit::menu :title="__('Account')" placement="above" class="app-sidebar__account">
    <x-slot:trigger class="f-button--ghost app-sidebar__account-trigger" :aria-label="__('Account')">
        <span class="photo-sm">@include('partials/person_photo', ['person' => Auth::user()])</span>
        <span class="app-sidebar__account-name">{{ Auth::user()->getFullName() }}@action('menu.user.name_append', Auth::user())</span>
    </x-slot:trigger>
    {{-- The rest of the app: where the user may go. --}}
    <x-fruit::menu-link wire:navigate :href="route('kb')">{{ __('Knowledge Base') }}</x-fruit::menu-link>
    @if (App\Http\Controllers\ReportsController::canAccess($sidebar_user))
        <x-fruit::menu-link wire:navigate :href="route('reports.conversations')">{{ __('Reports') }}</x-fruit::menu-link>
    @endif
    {{-- Builders people work in, not settings: workflows and saved replies (where the user may edit them). --}}
    @php
        $sidebar_workflow_mailbox = $sidebar_user->isAdmin() ? null : collect($sidebar_mailboxes)->pluck(0)->first(fn ($mailbox) => App\Workflow::canEdit($sidebar_user, $mailbox));
        $sidebar_reply_mailbox = collect($sidebar_mailboxes)->pluck(0)->first(fn ($mailbox) => App\SavedReply::canManage($sidebar_user, $mailbox));
    @endphp
    @if ($sidebar_user->isAdmin() || $sidebar_workflow_mailbox)
        <x-fruit::menu-link wire:navigate :href="$sidebar_user->isAdmin() ? route('workflows') : route('mailboxes.workflows', ['mailbox_id' => $sidebar_workflow_mailbox->getSlug()])">{{ __('Workflows') }}</x-fruit::menu-link>
    @endif
    @if ($sidebar_reply_mailbox)
        <x-fruit::menu-link wire:navigate :href="route('mailboxes.saved_replies', ['id' => $sidebar_reply_mailbox->getSlug()])">{{ __('Saved Replies') }}</x-fruit::menu-link>
    @endif
    {{-- Settings: the sidebar then lists them (partials/app_sidebar_settings). --}}
    @php
        $sidebar_settings_url = $sidebar_user->isAdmin() ? route('settings')
            : ($sidebar_user->hasPermission(App\User::PERM_EDIT_USERS) ? route('users') : route('own.profile'));
    @endphp
    <x-fruit::menu-link wire:navigate :href="$sidebar_settings_url" class="app-sidebar__settings">{{ __('Settings') }}</x-fruit::menu-link>
    <x-fruit::menu-separator />
    <x-fruit::menu-link :href="route('own.profile')">{{ __('Profile') }}</x-fruit::menu-link>
    <x-fruit::menu-link :href="route('own.security')">{{ __('Security') }}</x-fruit::menu-link>
    <x-fruit::menu-link :href="route('own.preferences')">{{ __('Preferences') }}</x-fruit::menu-link>
    @if (Auth::user()->can('updateNotifications', Auth::user()))
        <x-fruit::menu-link :href="route('own.notifications')">{{ __('Notifications') }}</x-fruit::menu-link>
    @endif
    <x-fruit::menu-link :href="route('own.api_keys')">{{ __('API Keys') }}</x-fruit::menu-link>
    <x-fruit::menu-separator />
    @if (Auth::user()->hasKeyboardShortcuts())
        <x-fruit::menu-link href="#" x-on:click.prevent="document.querySelector('[data-fruit-dialog=keyboard-shortcuts]').showModal()" shortcut="?">{{ __('Keyboard Shortcuts') }}</x-fruit::menu-link>
    @endif
    <ul class="app-sidebar__module-items">@action('menu_right.user.after_profile')</ul>
    <x-fruit::menu-separator />
    <x-fruit::menu-link href="#" id="logout-link" x-on:click.prevent="(window.TallportInbox ? TallportInbox.forget() : Promise.resolve()).finally(() => document.getElementById('logout-form').submit())">{{ __('Log Out') }}</x-fruit::menu-link>
</x-fruit::menu>
<form id="logout-form" action="{{ route('logout') }}" method="POST" class="hidden">
    {{ csrf_field() }}
</form>
