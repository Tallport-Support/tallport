<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\User;

/**
 * The people the user works with: those with access to their mailboxes (all: ids null), and by
 * ID also someone a conversation in them is assigned to (who may have lost access since).
 */
class Users extends Type
{
    const PROPERTIES = ['id', 'name', 'firstName', 'initials', 'photoUrl'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $users = collect([$this->user]);
        foreach (\App\Mailbox::whereIn('id', $this->mailboxIds() ?: [0])->get() as $mailbox) {
            $users = $users->concat($mailbox->usersHavingAccess(true, 'users.*', false));
        }
        $users = $users->keyBy('id');
        $others = array_diff(array_filter($ids ?? [], 'ctype_digit'), array_map('strval', $users->keys()->all()));
        if ($others) {
            $assignees = Conversation::whereIn('mailbox_id', $this->mailboxIds() ?: [0])->whereIn('user_id', $others)->distinct()->pluck('user_id');
            $users = $users->concat(User::whereIn('id', $assignees)->get())->keyBy('id');
        }
        $objects = [];
        foreach ($users as $user) {
            $objects[$user->id] = [
                'id'        => (string) $user->id,
                'name'      => (string) $user->getFullName(),
                'firstName' => (string) $user->getFirstName(),
                'initials'  => (string) $user->getInitials(),
                'photoUrl'  => $user->getPhotoUrl(false) ?: null,
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }
}
