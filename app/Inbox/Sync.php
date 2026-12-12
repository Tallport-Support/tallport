<?php

namespace App\Inbox;

use App\Conversation;
use App\User;

/**
 * The browser's local copy of the inbox (public/js/inbox.js): what the page gives it (its key,
 * the API, how a list row is drawn), and what a conversation's pane shows in short. It syncs
 * through the API (App\Jmap): conversations it keeps (unread, theirs and open, starred, open,
 * the last few days) and what changed since (the change log, App\Inbox\Changes).
 */
class Sync
{
    /**
     * Days of activity kept whatever else (public/js/inbox.js).
     */
    const RECENT_DAYS = 7;

    /**
     * The key the browser encrypts its copy with: one per session (a new session can't read an
     * old copy, so it starts over), never stored beyond the session.
     */
    public static function sessionKey()
    {
        if (!session('inbox_key')) {
            session(['inbox_key' => base64_encode(random_bytes(32))]);
        }

        return session('inbox_key');
    }

    /**
     * A conversation rendered to be fetched ahead (InboxController::pane()): nothing is asked of
     * the AI for it (a summary, a translation), as nobody opened it.
     */
    public static function prefetching()
    {
        return (bool) request()->attributes->get('inbox_prefetch');
    }

    /**
     * What the page gives the browser's copy (public/js/inbox.js): the API, and how it draws a list
     * row as the server does (conversations_table): the time shown ("3h", in the user's language,
     * as User::dateDiffForHumans() writes it), names and labels.
     */
    public static function config(User $user)
    {
        $locale = app()->getLocale();
        $times = \Cache::rememberForever('inbox_times_'.$locale, function () {
            $short = fn ($ago) => now()->sub($ago)->diffForHumans(['short' => true, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
            $times = [];
            foreach (['m' => [59, 'minutes'], 'h' => [23, 'hours'], 'd' => [7, 'days']] as $unit => [$max, $name]) {
                foreach (range(1, $max) as $count) {
                    $times[$unit][$count] = $short(\Carbon\CarbonInterval::make($count.' '.$name));
                }
            }

            return $times;
        });
        $statuses = [];
        foreach (array_keys(Conversation::STATUS_TONES) as $status) {
            $statuses[$status] = [Conversation::statusCodeToName($status), Conversation::STATUS_TONES[$status]];
        }

        return [
            'key'         => self::sessionKey(),
            'user'        => $user->id,
            'install'     => substr(sha1(config('app.url').config('app.key')), 0, 12),
            'url'         => route('jmap.api'),
            'account'     => \App\Jmap\Session::ACCOUNT_ID,
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'pane_url'    => url('/inbox/pane'),
            'recent_days' => self::RECENT_DAYS,
            'locale'      => $locale,
            'timezone'    => $user->timezone ?: config('app.timezone'),
            'times'       => $times,
            'statuses'    => $statuses,
            'labels'      => [
                'just_now'      => __('Just now'),
                'unread'        => __('Unread'),
                'phone'         => __('Phone'),
                'attachments'   => __('Attachments'),
                'closed'        => __('Closed'),
                'spam'          => __('Spam'),
                'deleted'       => __('Deleted'),
                'drafts'        => __('Drafts'),
                // With :name and :count put in by the browser (Lang's plural forms, as trans_choice()).
                'mailbox'       => __(':name mailbox'),
                'conversations' => __(':count conversation|:count conversations'),
            ],
        ];
    }

    /**
     * What each conversation's pane shows, in short: when it changes (a message, an edit, a
     * translation, its summary, its status), a snapshot of the pane in the browser
     * (public/js/inbox.js) is out of date. [conversation ID => version]
     */
    public static function paneVersions($conversations)
    {
        $conversations = collect($conversations);
        if ($conversations->isEmpty()) {
            return [];
        }
        $threads = \DB::table('threads')->whereIn('conversation_id', $conversations->pluck('id'))->groupBy('conversation_id')
            ->selectRaw('conversation_id, count(*) as n, max(updated_at) as updated, max(ai_assistant_updated_at) as ai')->get()->keyBy('conversation_id');
        $versions = [];
        foreach ($conversations as $conversation) {
            $thread = $threads[$conversation->id] ?? null;
            $versions[$conversation->id] = substr(sha1(json_encode([
                (string) $conversation->updated_at, (string) $conversation->ai_assistant_updated_at,
                $thread ? [(int) $thread->n, (string) $thread->updated, (string) $thread->ai] : null,
            ])), 0, 12);
        }

        return $versions;
    }
}
