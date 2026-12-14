<?php

namespace App\Jmap;

use App\Push\Broadcaster;
use App\User;
use Illuminate\Http\Request;

/**
 * Push to a browser (RFC 8620 7.3): a response that stays open and says what happens as it does.
 * JMAP's events: "state" (a StateChange: the conversations the user sees changed, so the browser
 * syncs with Conversation/changes) and "ping". Tallport's own, for what isn't data to sync (each
 * event's push(), App\Events\Realtime*): "presence" (who else is viewing or replying), "message"
 * (a conversation's new message, or its translation or summary ready), "translating" (customers'
 * messages translated as it's written), "notification" and "teamMessage".
 *
 * Each event has its ID (push_events', App\Push\Broadcaster), so a browser that connects again
 * (Last-Event-ID, or ?since= for a new connection) misses none kept since. One response lasts a few
 * minutes; the browser then connects again at once. While it waits it holds no database connection
 * and reads the cache about once a second.
 */
class EventSource
{
    /**
     * How long one response lasts (seconds).
     */
    const LIFETIME = 300;

    /**
     * How often it looks for new events (milliseconds).
     */
    const CHECK_MS = 1000;

    /**
     * A comment this often (seconds) keeps proxies from closing a quiet response, and shows when
     * the browser has gone.
     */
    const KEEPALIVE = 15;

    /**
     * The browser's wait before connecting again (milliseconds).
     */
    const RETRY_MS = 1000;

    const MIN_PING = 10;
    const MAX_PING = 300;

    /**
     * Tests end it after one look.
     */
    public static $lifetime = self::LIFETIME;

    /**
     * The events it says, and the event classes they come from.
     */
    const EVENTS = [
        \App\Events\RealtimeInboxChanged::class,
        \App\Events\RealtimeConvNewThread::class,
        \App\Events\RealtimeConvTranslating::class,
        \App\Events\RealtimeConvView::class,
        \App\Events\RealtimeConvViewFinish::class,
        \App\Events\RealtimeBroadcastNotificationCreated::class,
        \App\Events\RealtimeTeamMessage::class,
    ];

    protected $user;

    /**
     * The data types whose changes it says (null: all).
     */
    protected $types;

    protected $closeAfterState;

    protected $ping;

    /**
     * The last event said (or skipped).
     */
    protected $cursor;

    protected $sentState = null;

    protected $lastWrite = 0;

    protected $lastEvent = 0;

    public function __construct(User $user, $types = null, $close_after_state = false, $ping = 0, $cursor = null)
    {
        $this->user = $user;
        $this->types = $types;
        $this->closeAfterState = $close_after_state;
        $this->ping = $ping ? max(self::MIN_PING, min(self::MAX_PING, (int) $ping)) : 0;
        $latest = Broadcaster::latest();
        // A cursor ahead of the table (emptied) waits for nothing.
        $this->cursor = $cursor === null ? $latest : min((int) $cursor, $latest);
    }

    /**
     * From the address (RFC 8620's eventSourceUrl: types, closeafter, ping; Tallport's since) and
     * the browser's Last-Event-ID.
     */
    public static function fromRequest(Request $request)
    {
        $types = (string) $request->query('types', '*');
        $types = $types === '*' || $types === '' ? null : array_values(array_filter(explode(',', $types)));
        $cursor = $request->header('Last-Event-ID');
        if (!ctype_digit((string) $cursor)) {
            $cursor = $request->query('since');
        }

        return new self(
            $request->user(),
            $types,
            $request->query('closeafter') === 'state',
            (int) $request->query('ping', 0),
            ctype_digit((string) $cursor) ? (int) $cursor : null
        );
    }

    public static function headers()
    {
        return [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-transform',
            // nginx passes each event on at once.
            'X-Accel-Buffering' => 'no',
        ];
    }

    public function run()
    {
        @set_time_limit(self::$lifetime + 60);
        $started = microtime(true);
        $this->write('retry: '.self::RETRY_MS."\n\n");
        // The states now: a browser that was away syncs if they changed.
        if (!$this->closeAfterState) {
            $this->state(true);
        }
        while (true) {
            if ($this->look() && $this->closeAfterState) {
                return;
            }
            $this->release();
            $now = microtime(true);
            if ($this->ping && $now - $this->lastEvent >= $this->ping) {
                $this->send('ping', ['interval' => $this->ping]);
            } elseif ($now - $this->lastWrite >= self::KEEPALIVE) {
                $this->write(":\n\n");
            }
            if (connection_aborted() || $now - $started >= self::$lifetime) {
                return;
            }
            usleep(self::CHECK_MS * 1000);
        }
    }

    /**
     * New events, said to this user as each allows. Whether a state event went out.
     */
    protected function look()
    {
        if (Broadcaster::latest() <= $this->cursor) {
            return false;
        }
        $rows = \DB::table(Broadcaster::TABLE)->where('id', '>', $this->cursor)->orderBy('id')->limit(200)->get();
        $changed = false;
        foreach ($rows as $row) {
            $this->cursor = (int) $row->id;
            if (!in_array($row->event, self::EVENTS, true)) {
                continue;
            }
            $pushed = $row->event::push($this->user, json_decode($row->payload), json_decode($row->channels, true) ?: []);
            if ($pushed === true) {
                $changed = true;
            } elseif ($pushed) {
                $this->send($pushed[0], $pushed[1]);
            }
        }

        return $changed && $this->state();
    }

    /**
     * A StateChange for the types asked for, if their states changed since the last one said
     * (always, the first). Whether it went out.
     */
    protected function state($first = false)
    {
        if ($this->types !== null && !in_array('Conversation', $this->types, true)) {
            return false;
        }
        $state = (new Types\Conversations($this->user))->state();
        if (!$first && $state === $this->sentState) {
            return false;
        }
        $this->sentState = $state;
        $this->send('state', ['@type' => 'StateChange', 'changed' => [Session::ACCOUNT_ID => ['Conversation' => $state]]]);

        return true;
    }

    protected function send($event, array $data)
    {
        $this->lastEvent = microtime(true);
        $this->write('event: '.$event."\nid: ".$this->cursor."\ndata: ".json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n");
    }

    protected function write($text)
    {
        $this->lastWrite = microtime(true);
        echo $text;
        // Out at once (as AiTranslationsController's stream).
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    /**
     * Waiting holds no database connection (one each open browser would keep).
     */
    protected function release()
    {
        if (!app()->runningUnitTests()) {
            \DB::disconnect();
        }
    }
}
