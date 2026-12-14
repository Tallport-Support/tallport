<?php

namespace App\Jmap\Types;

use App\Conversation;

/**
 * Who else has a conversation open now (Conversation::getViewersInfo(), as its list row shows it):
 * by conversation ID, its viewers, replying first (isReplying: writing a reply). A client asks for
 * the conversations it shows, and push says who comes and goes (App\Jmap\EventSource: the events
 * App\Events\RealtimeConvView, ...Finish). Each browser tab says what it is viewing (report()).
 */
class Presence extends Type
{
    const PROPERTIES = ['id', 'viewers'];

    /**
     * How long a report lasts (seconds): App\Console\Commands\CheckConvViewers ends a view not
     * reported again in 25 seconds, so a tab reports every 10 (public/js/app/push.js).
     */
    const REPORT_LASTS = 60;

    /**
     * The user is viewing a conversation (the window has the focus) or writing a reply in it
     * (isReplying); focusRegained: the window has the focus again (modules hear of it). Others hear
     * when they start or stop replying.
     */
    public function report(array $arguments)
    {
        $id = $arguments['conversationId'] ?? null;
        if (!is_string($id) || !is_bool($arguments['isReplying'] ?? false) || !is_bool($arguments['focusRegained'] ?? false)) {
            throw new \App\Jmap\MethodError('invalidArguments', 'conversationId is a conversation\'s ID; isReplying and focusRegained are true or false.');
        }
        $conversation = ctype_digit($id) ? (new Conversations($this->user))->visible(Conversation::where('conversations.id', (int) $id))->first() : null;
        if (!$conversation || !$this->user->can('view', $conversation)) {
            throw new \App\Jmap\MethodError('notFound');
        }
        if (!empty($arguments['focusRegained'])) {
            \Eventy::action('conversation.view.focus', $conversation);
        }
        $replying = !empty($arguments['isReplying']);
        $key = 'conv_view_'.$this->user->id.'_'.$conversation->id;
        $before = \Cache::get($key);
        $was_replying = is_array($before) && !empty($before['r']);
        // Writing a reply from the first report (the page said viewing), or started or stopped.
        if ($replying !== $was_replying && ($before || $replying)) {
            \App\Events\RealtimeConvView::dispatchSelf($conversation->id, $this->user, $replying);
        }
        // t: when, r: replying (CheckConvViewers reads them).
        $view = ['t' => now()->toDateTimeString(), 'r' => (int) $replying];
        \Cache::put($key, $view, self::REPORT_LASTS);
        $viewers = \Cache::get('conv_view') ?? [];
        $viewers[$conversation->id][$this->user->id] = $view;
        \Cache::put('conv_view', $viewers, 20 * 60);

        return ['conversationId' => (string) $conversation->id];
    }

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
