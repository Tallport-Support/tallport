<?php

namespace App\Jmap\Types;

use App\Mailbox;

/**
 * The mailboxes the user may see (a JMAP Mailbox is a folder; Tallport's are Folder): their name,
 * address and color.
 */
class Mailboxes extends Type
{
    const PROPERTIES = ['id', 'name', 'email', 'accent'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', $this->mailboxIds() ?: [0])->orderBy('name')->get() as $mailbox) {
            $objects[$mailbox->id] = [
                'id'     => (string) $mailbox->id,
                'name'   => (string) $mailbox->name,
                'email'  => (string) $mailbox->email,
                'accent' => $mailbox->accent ?: 'blue',
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }
}
