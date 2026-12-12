<?php

namespace App\Jmap\Types;

use App\Mailbox;

/**
 * The mailboxes the user may see (a JMAP Mailbox is a folder; Tallport's are Folder): their name,
 * address and color; for the user, how many conversations are unread (unreadConversations) and
 * whether active ones wait for them (hasActiveForUser), as the sidebar shows them.
 */
class Mailboxes extends Type
{
    const PROPERTIES = ['id', 'name', 'email', 'accent', 'unreadConversations', 'hasActiveForUser'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $counts = $this->unreadCounts();
        $objects = [];
        foreach (Mailbox::whereIn('id', $this->mailboxIds() ?: [0])->orderBy('name')->get() as $mailbox) {
            $objects[$mailbox->id] = [
                'id'                  => (string) $mailbox->id,
                'name'                => (string) $mailbox->name,
                'email'               => (string) $mailbox->email,
                'accent'              => $mailbox->accent ?: 'blue',
                'unreadConversations' => (int) ($counts['mailboxes'][$mailbox->id] ?? 0),
                'hasActiveForUser'    => !empty($counts['for_you']['mailboxes'][$mailbox->id]),
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }
}
