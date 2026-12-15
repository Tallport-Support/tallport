<?php

namespace App\Inbox;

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
     * What the page gives the browser's copy (public/js/inbox.js): its key, the API and what it keeps.
     */
    public static function config(User $user)
    {
        return [
            'key'         => self::sessionKey(),
            'user'        => $user->id,
            'install'     => substr(sha1(config('app.url').config('app.key')), 0, 12),
            'url'         => route('jmap.api'),
            'account'     => \App\Jmap\Session::ACCOUNT_ID,
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'recent_days' => self::RECENT_DAYS,
        ];
    }

    /**
     * How long ago, as lists say it in a language ("5m", "3h", "2d"): [m|h|d => [count => text]].
     */
    public static function times($locale)
    {
        return \Cache::rememberForever('inbox_times_'.$locale, function () {
            $short = fn ($ago) => now()->sub($ago)->diffForHumans(['short' => true, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
            $times = [];
            foreach (['m' => [59, 'minutes'], 'h' => [23, 'hours'], 'd' => [7, 'days']] as $unit => [$max, $name]) {
                foreach (range(1, $max) as $count) {
                    $times[$unit][$count] = $short(\Carbon\CarbonInterval::make($count.' '.$name));
                }
            }

            return $times;
        });
    }

    /**
     * What opening each conversation shows, in short: when it changes (a message, an edit, a
     * translation, its summary, its status), what the browser keeps of it (its messages and
     * details, public/js/app) is out of date. [conversation ID => version]
     * Times are to the second: a message sent, taken back or added within it counts too.
     */
    public static function paneVersions($conversations)
    {
        $conversations = collect($conversations);
        if ($conversations->isEmpty()) {
            return [];
        }
        $threads = \DB::table('threads')->whereIn('conversation_id', $conversations->pluck('id'))->groupBy('conversation_id')
            ->selectRaw('conversation_id, count(*) as n, sum(state) as states, max(id) as last, max(updated_at) as updated, max(ai_assistant_updated_at) as ai')->get()->keyBy('conversation_id');
        $versions = [];
        foreach ($conversations as $conversation) {
            $thread = $threads[$conversation->id] ?? null;
            $versions[$conversation->id] = substr(sha1(json_encode([
                (string) $conversation->updated_at, (string) $conversation->ai_assistant_updated_at,
                $thread ? [(int) $thread->n, (int) $thread->states, (int) $thread->last, (string) $thread->updated, (string) $thread->ai] : null,
            ])), 0, 12);
        }

        return $versions;
    }
}
