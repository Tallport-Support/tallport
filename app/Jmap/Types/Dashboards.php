<?php

namespace App\Jmap\Types;

use App\Misc\BrowserApp;
use App\Option;

/**
 * The dashboard (js/app/dashboard.js): a card per mailbox the user sees, with how many are waiting
 * in its main folders and since when, the way to set up one not ready yet, and what modules add to
 * it (their hooks' HTML).
 */
class Dashboards extends Type
{
    public function get(array $arguments)
    {
        $user = $this->user;
        $mailboxes = \Eventy::filter('dashboard.mailboxes', $user->mailboxesCanViewWithSettings()->sortBy('name'));
        $cards = [];
        foreach ($mailboxes as $mailbox) {
            // Ready: its email connected, or no email (a channel it may not have).
            $ready = $mailbox->isConnected() || !$mailbox->hasEmail();
            $buttons = \Eventy::filter('mailbox.show_buttons', true, $mailbox);
            $folders = [];
            if ($ready) {
                $main_folders = $mailbox->getMainFolders();
                foreach ($main_folders as $folder) {
                    $count = $folder->getCount($main_folders);
                    $folders[] = [
                        'id'           => (string) $folder->id,
                        'name'         => (string) $folder->getTypeName(),
                        'url'          => $folder->url($mailbox->id),
                        'count'        => (int) $count,
                        'waitingSince' => !$folder->isIndirect() && $count ? $folder->getWaitingSince() : null,
                    ];
                }
            }
            $configure = null;
            if (!$ready && $user->can('update', $mailbox)) {
                if (!$mailbox->isOutActive()) {
                    $configure = route('mailboxes.connection', ['id' => $mailbox->getSlug()]);
                } elseif (!$mailbox->isInActive()) {
                    $configure = route('mailboxes.connection.incoming', ['id' => $mailbox->getSlug()]);
                }
            }
            $cards[] = [
                'id'                 => (string) $mailbox->id,
                'name'               => (string) $mailbox->name,
                'url'                => $mailbox->url(),
                'email'              => $mailbox->hasEmail() ? (string) $mailbox->email : null,
                'isArchived'         => $mailbox->isArchived(),
                'isMuted'            => !empty($mailbox->mute),
                'isReady'            => $ready,
                'folders'            => $folders,
                'configureUrl'       => $configure,
                'newConversationUrl' => $buttons && $mailbox->isConnected() ? route('conversations.create', ['mailbox_id' => $mailbox->id]) : null,
                'settingsUrl'        => $buttons && $user->can('viewMailboxMenu', $user) && $user->can('update', $mailbox) ? route('mailboxes.update', ['id' => $mailbox->getSlug()]) : null,
                'beforeName'         => BrowserApp::printed(fn () => \Eventy::action('dash_card.before_mailbox_name', $mailbox)),
            ];
        }

        return [
            'title'         => trim(Option::getCompanyName().' '.__('Dashboard')),
            'headingAppend' => BrowserApp::printed(fn () => \Eventy::action('dashboard.heading_append')),
            'before'        => (string) \Eventy::filter('dashboard.before', ''),
            'after'         => (string) \Eventy::filter('dashboard.after', ''),
            'mailboxes'     => $cards,
            'mayManage'     => $user->isAdmin(),
            'manageUrl'     => route('mailboxes'),
        ];
    }
}
