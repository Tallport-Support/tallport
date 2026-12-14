<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Polycast's events table becomes push's (App\Push\Broadcaster, read by App\Jmap\EventSource): the
 * same columns. What it held lasts minutes and is dropped.
 */
class RenamePolycastEventsToPushEvents extends Migration
{
    public function up()
    {
        if (Schema::hasTable('polycast_events') && !Schema::hasTable('push_events')) {
            \DB::table('polycast_events')->delete();
            Schema::rename('polycast_events', 'push_events');
        }
    }

    public function down()
    {
        if (Schema::hasTable('push_events') && !Schema::hasTable('polycast_events')) {
            Schema::rename('push_events', 'polycast_events');
        }
    }
}
