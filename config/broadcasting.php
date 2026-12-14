<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Broadcaster
    |--------------------------------------------------------------------------
    |
    | Events that implement ShouldBroadcastNow (App\Events\Realtime*) are kept
    | for the browsers' event sources (App\Push\Broadcaster, App\Jmap\EventSource).
    | Tallport's browser app reads nothing else, so this isn't configurable.
    |
    */

    'default' => 'push',

    'connections' => [

        'push' => [
            'driver' => 'push',
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
