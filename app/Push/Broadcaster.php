<?php

namespace App\Push;

use Illuminate\Broadcasting\Broadcasters\Broadcaster as LaravelBroadcaster;
use Illuminate\Support\Facades\Cache;

/**
 * The app's broadcaster (config/broadcasting.php): events that implement ShouldBroadcastNow
 * (App\Events\Realtime*) are kept a few minutes in push_events, where each browser's open event
 * source (App\Jmap\EventSource) reads them, each for its own user. The newest event's ID is in the
 * cache too, so an event source looks at the table only when there's something new.
 */
class Broadcaster extends LaravelBroadcaster
{
    const TABLE = 'push_events';

    /**
     * How long events are kept (minutes): an event source that reconnects within it misses none.
     */
    const KEEP_MINUTES = 5;

    const LATEST_KEY = 'push_latest';

    public function broadcast(array $channels, $event, array $payload = [])
    {
        \DB::table(self::TABLE)->where('created_at', '<', now()->subMinutes(self::KEEP_MINUTES))->delete();
        $id = \DB::table(self::TABLE)->insertGetId([
            'channels'   => json_encode(array_map('strval', $channels)),
            'event'      => $event,
            'payload'    => json_encode($payload),
            'created_at' => now(),
        ]);
        Cache::forever(self::LATEST_KEY, (int) $id);
    }

    /**
     * The newest event's ID (0: none yet).
     */
    public static function latest()
    {
        $latest = Cache::get(self::LATEST_KEY);
        if ($latest === null) {
            $latest = (int) \DB::table(self::TABLE)->max('id');
            Cache::forever(self::LATEST_KEY, $latest);
        }

        return (int) $latest;
    }

    /**
     * Nobody subscribes to channels here: an event source asks each event whom it's for.
     */
    public function auth($request)
    {
        return false;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return false;
    }
}
