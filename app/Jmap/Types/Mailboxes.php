<?php

namespace App\Jmap\Types;

use App\Mailbox;

/**
 * The mailboxes the user may see (a JMAP Mailbox is a folder; Tallport's are Folder): their name,
 * address and color; for the user, how many conversations are unread (unreadConversations) and
 * whether active ones wait for them (hasActiveForUser), as the sidebar shows them; whom its
 * conversations can be assigned to (assignableUserIds, by name); whether the user muted its
 * notifications (isMuted) and may open its settings (maySeeSettings).
 */
class Mailboxes extends Type
{
    const PROPERTIES = ['id', 'name', 'email', 'accent', 'unreadConversations', 'hasActiveForUser', 'assignableUserIds', 'isMuted', 'maySeeSettings'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $counts = $this->unreadCounts();
        $muted = $this->user->mailboxesSettings()->where('mute', true)->pluck('mailbox_id')->map(fn ($id) => (int) $id)->all();
        $objects = [];
        foreach (Mailbox::whereIn('id', $this->mailboxIds() ?: [0])->orderBy('name')->get() as $mailbox) {
            $objects[$mailbox->id] = [
                'id'                  => (string) $mailbox->id,
                'name'                => (string) $mailbox->name,
                'email'               => (string) $mailbox->email,
                'accent'              => $mailbox->accent ?: 'blue',
                'unreadConversations' => (int) ($counts['mailboxes'][$mailbox->id] ?? 0),
                'hasActiveForUser'    => !empty($counts['for_you']['mailboxes'][$mailbox->id]),
                'assignableUserIds'   => \App\User::sortUsers($mailbox->usersAssignable())->map(fn ($user) => (string) $user->id)->values()->all(),
                'isMuted'             => in_array((int) $mailbox->id, $muted, true),
                'maySeeSettings'      => $this->user->can('updateSettings', $mailbox) || $this->user->can('updateEmailSignature', $mailbox) || $this->user->can('update', $mailbox),
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }
}
