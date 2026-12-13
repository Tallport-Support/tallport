<?php

namespace App\Misc;

use App\Mailbox;
use App\SavedReply;
use App\User;
use App\Workflow;

/**
 * A mailbox's settings, in the mailbox (/mailbox/support/settings): General (mailboxes/update) and its
 * further pages, listed beside the open one with their current values (mailboxes/settings_menu,
 * mailboxes/sidebar_menu).
 */
class MailboxSettings
{
    /**
     * The further pages the user may open, in order: label, url, value (or null), whether
     * the value is a problem, the routes that are the page (for the header's title), and the
     * group it's in: channels (Email, Website Chat, Telegram…) or messages (Automatic Messages:
     * Greeting, Auto Reply), else null.
     */
    public static function pages(Mailbox $mailbox, User $user)
    {
        $pages = [];
        $id = $mailbox->id;
        // Their addresses by the mailbox's short name.
        $key = $mailbox->getSlug();
        if ($user->can('update', $mailbox)) {
            if ($user->isAdmin() || $user->hasManageMailboxPermission($id, Mailbox::ACCESS_PERM_PERMISSIONS)) {
                $people = count($mailbox->usersHavingAccess(true));
                $pages[] = self::page(__('Permissions'), route('mailboxes.permissions', ['id' => $key]), trans_choice(':count person|:count people', $people), routes: ['mailboxes.permissions']);
            }
            // Email, a channel like the others: the first of its tabs the user may open (App\Jmap\Types\MailboxEmail).
            if ($email_tab = array_key_first(self::emailTabs($mailbox, $user))) {
                // Its address; Not set up: none (a choice, as the other channels say it); Needs Attention:
                // one it can't send or fetch with yet (a problem, in words too, not only in colour).
                [$email_value, $email_problem] = !$mailbox->hasEmail() ? [__('Not set up'), false] : ($mailbox->isConnected() ? [$mailbox->email, false] : [__('Needs Attention'), true]);
                $pages[] = self::page(__('Email'), route($email_tab, ['id' => $key]), $email_value, $email_problem, routes: ['mailboxes.email', 'mailboxes.connection'], group: 'channels');
            }
            if ($user->isAdmin()) {
                $pages[] = self::page(__('Website Chat'), route('mailboxes.web_chat', ['id' => $key]), \App\WebChat\WebChat::settings($mailbox)['enabled'] ? __('On') : __('Off'), routes: ['mailboxes.web_chat'], group: 'channels');
                $pages[] = self::page(__('Telegram'), route('mailboxes.telegram', ['id' => $key]), \App\Telegram\Telegram::isEnabled($mailbox) ? __('Connected') : __('Not set up'), routes: ['mailboxes.telegram'], group: 'channels');
            }
            $matrix = \App\Matrix\MatrixMailbox::forMailbox($id);
            $pages[] = self::page('Matrix', route('mailboxes.matrix', ['id' => $key]), $matrix && $matrix->isReady() ? __('Connected') : __('Not set up'), routes: ['mailboxes.matrix'], group: 'channels');
            $nostr = \App\Nostr\NostrMailbox::where('mailbox_id', $id)->where('enabled', true)->whereNotNull('pubkey')->exists();
            $pages[] = self::page('Nostr', route('mailboxes.nostr', ['id' => $key]), $nostr ? __('Connected') : __('Not set up'), routes: ['mailboxes.nostr'], group: 'channels');
        }
        // What the mailbox says by itself, on all its channels (App\AutoReply\ChannelMessages).
        if ($user->can('updateAutoReply', $mailbox)) {
            $pages[] = self::page(__('Greeting'), route('mailboxes.greeting', ['id' => $key]), \App\AutoReply\ChannelMessages::greetingName($mailbox), routes: ['mailboxes.greeting'], group: 'messages');
            $pages[] = self::page(__('Auto Reply'), route('mailboxes.auto_reply', ['id' => $key]), $mailbox->auto_reply_enabled ? __('On') : __('Off'), routes: ['mailboxes.auto_reply'], group: 'messages');
        }
        if ($user->isAdmin()) {
            $pages[] = self::page(__('AI'), route('mailboxes.ai', ['id' => $key]), \App\Ai\Settings::mailboxSummary($mailbox), routes: ['mailboxes.ai']);
            $pages[] = self::page(__('Documentation'), route('mailboxes.documentation', ['id' => $key]), trans_choice('1 page|:count pages', \App\Ai\Document::where('mailbox_id', $id)->where('source_type', '!=', \App\Ai\Document::SOURCE_TYPE_FOLDER)->count()), routes: ['mailboxes.documentation']);
        }
        if (Workflow::canEdit($user, $mailbox)) {
            $pages[] = self::page(__('Workflows'), route('mailboxes.workflows', ['mailbox_id' => $key]), (string) Workflow::where('mailbox_id', $id)->count(), routes: ['mailboxes.workflows']);
        }
        if (SavedReply::canManage($user, $mailbox)) {
            $pages[] = self::page(__('Saved Replies'), route('mailboxes.saved_replies', ['id' => $key]), (string) SavedReply::where('mailbox_id', $id)->count(), routes: ['mailboxes.saved_replies']);
        }

        return $pages;
    }

    /**
     * The mailboxes in Settings › Mailboxes for the user: those they may manage.
     */
    public static function listFor(User $user)
    {
        $mailboxes = $user->mailboxesCanView();
        if (!\Eventy::filter('user.can_view_mailbox_menu', false, $user)) {
            $mailboxes = $mailboxes->filter(fn ($mailbox) => $user->canManageMailbox($mailbox));
        }

        return $mailboxes;
    }

    /**
     * Whether the user may open the mailbox's General settings (mailboxes/update).
     */
    public static function canOpenMailbox(Mailbox $mailbox, User $user)
    {
        return $user->can('updateSettings', $mailbox);
    }

    /**
     * The tabs of the mailbox's Email the user may open, in order (route => label): sending and
     * fetching once it has an address.
     */
    public static function emailTabs(Mailbox $mailbox, User $user)
    {
        $email = $mailbox->hasEmail();

        return array_filter([
            'mailboxes.email'               => $user->can('updateSettings', $mailbox) || $user->can('updateEmailSignature', $mailbox) ? __('Address') : null,
            'mailboxes.connection'          => $email && $user->isAdmin() ? __('Sending Emails') : null,
            'mailboxes.connection.incoming' => $email && $user->isAdmin() ? __('Fetching Emails') : null,
        ]);
    }

    /**
     * Where the mailbox's settings start for the user: General, else the first further page
     * they may open (someone who may only manage its permissions, say).
     */
    public static function url(Mailbox $mailbox, User $user)
    {
        if (self::canOpenMailbox($mailbox, $user)) {
            return route('mailboxes.update', ['id' => $mailbox->getSlug()]);
        }

        return self::pages($mailbox, $user)[0]['url'] ?? route('mailboxes.update', ['id' => $mailbox->getSlug()]);
    }

    /**
     * The open settings page's own address, by the mailbox's short name (opened by its ID, an older
     * link: the page says it, layouts/app's data-page-url); null for a module's page.
     */
    public static function pageUrl(Mailbox $mailbox)
    {
        $route = request()->route();
        if (!$route || !in_array('mailbox.address', $route->gatherMiddleware())) {
            return null;
        }
        $parameters = $route->parameters();
        $parameters[array_key_exists('mailbox_id', $parameters) ? 'mailbox_id' : 'id'] = $mailbox->getSlug();
        $query = request()->getQueryString();

        return route($route->getName(), $parameters).($query ? '?'.$query : '');
    }

    /**
     * A page's title in the header: the further page that is the current route, or a module's
     * (its link in mailboxes.settings.menu), else null (General).
     */
    public static function currentTitle(Mailbox $mailbox, User $user, $route)
    {
        // A module's page: its link marked current (its route may start like one of ours).
        if (preg_match('#<a\b[^>]*aria-current="page"[^>]*>(.*?)</a>#s', self::modulePages($mailbox), $match)) {
            return trim(html_entity_decode(strip_tags($match[1])));
        }
        foreach (self::pages($mailbox, $user) as $page) {
            foreach ($page['routes'] as $page_route) {
                if ($route == $page_route || str_starts_with((string) $route, $page_route.'.')) {
                    return $page['label'];
                }
            }
        }

        return null;
    }

    /**
     * Modules' pages of the mailbox (mailboxes.settings.menu), as rows.
     */
    public static function modulePages(Mailbox $mailbox)
    {
        ob_start();
        \Eventy::action('mailboxes.settings.menu', $mailbox);

        return (string) ob_get_clean();
    }

    /**
     * Modules' pages of the mailbox as links (their <a>s in mailboxes.settings.menu): label, url,
     * and whether it's the page open now (the module marks it aria-current).
     */
    public static function moduleLinks(Mailbox $mailbox)
    {
        preg_match_all('#<a\b([^>]*)>(.*?)</a>#s', self::modulePages($mailbox), $matches, PREG_SET_ORDER);
        $links = [];
        foreach ($matches as [, $attributes, $label]) {
            if (preg_match('#\bhref=(["\'])(.*?)\1#s', $attributes, $href)) {
                $links[] = [
                    'label'     => trim(html_entity_decode(strip_tags($label), ENT_QUOTES)),
                    'url'       => html_entity_decode($href[2], ENT_QUOTES),
                    'isCurrent' => str_contains($attributes, 'aria-current="page"'),
                ];
            }
        }

        return $links;
    }

    /**
     * Which of the user's pages is the route's (its id, the page's first route), else null: a
     * module's page, or none.
     */
    public static function currentPage(Mailbox $mailbox, User $user, $route)
    {
        if (in_array($route, ['mailboxes.update', 'mailboxes.general'])) {
            return 'mailboxes.general';
        }
        foreach (self::pages($mailbox, $user) as $page) {
            foreach ($page['routes'] as $page_route) {
                if ($route == $page_route || str_starts_with((string) $route, $page_route.'.')) {
                    return $page['id'];
                }
            }
        }

        return null;
    }

    /**
     * A channel's automatic messages ($key, App\AutoReply\ChannelMessages), each a row leading to the
     * channel's group on the Greeting or Auto Reply page, with its choice (the mailbox's, its own or none).
     */
    public static function automaticMessages(Mailbox $mailbox, $key)
    {
        $rows = [];
        if (\App\AutoReply\ChannelMessages::channels()[$key]['greets']) {
            $rows[] = [
                'label' => __('Greeting'), 'value' => \App\AutoReply\ChannelMessages::modeName($mailbox, $key, \App\AutoReply\ChannelMessages::GREETING),
                'url'   => route('mailboxes.greeting', ['id' => $mailbox->getSlug()]).'#greeting-'.$key,
            ];
        }
        $rows[] = [
            'label' => __('Auto Reply'), 'value' => \App\AutoReply\ChannelMessages::modeName($mailbox, $key, \App\AutoReply\ChannelMessages::AUTO_REPLY),
            'url'   => route('mailboxes.auto_reply', ['id' => $mailbox->getSlug()]).'#auto-reply-'.$key,
        ];

        return $rows;
    }

    protected static function page($label, $url, $value = null, $problem = false, array $routes = [], $group = null)
    {
        return ['id' => $routes[0] ?? $url, 'label' => $label, 'url' => $url, 'value' => $value, 'problem' => $problem, 'routes' => $routes, 'group' => $group];
    }
}
