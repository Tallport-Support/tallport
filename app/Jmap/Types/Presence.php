<?php

namespace App\Jmap\Types;

use App\Conversation;

/**
 * Who else has a conversation open now (Conversation::getViewersInfo(), as its list row shows it):
 * by conversation ID, its viewers, replying first (isReplying: writing a reply). Nothing keeps or
 * changes it here: a client asks for the conversations it shows, and the realtime channel says
 * who comes and goes (App\Events\RealtimeConvView, ...Finish).
 */
class Presence extends Type
{
    const PROPERTIES = ['id', 'viewers'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $conversations = (new Conversations($this->user))->visible(Conversation::whereIn('conversations.id', array_filter($ids, 'ctype_digit')))->get();
        $viewers = Conversation::getViewersInfo($conversations, ['id'], [$this->user->id]);
        $objects = [];
        foreach ($conversations as $conversation) {
            $objects[$conversation->id] = [
                'id'      => (string) $conversation->id,
                'viewers' => array_map(fn ($viewer) => [
                    'userId'     => (string) $viewer['user_id'],
                    'isReplying' => (bool) $viewer['replying'],
                ], $viewers[$conversation->id]['users'] ?? []),
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }
}
