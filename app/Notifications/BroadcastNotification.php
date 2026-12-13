<?php

/**
 * Used to display website notifications in the menu and browser push notifications.
 */

namespace App\Notifications;

use App\Conversation;
use App\Subscription;
use App\Thread;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class BroadcastNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $conversation;
    public $thread;
    public $mediums;

    /**
     * Create a new notification instance.
     *
     * @return void
     */
    public function __construct($conversation, $thread, $mediums)
    {
        $this->conversation = $conversation;
        $this->thread = $thread;
        $this->mediums = $mediums;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @param mixed $user
     *
     * @return array
     */
    public function via($user)
    {
        return [\App\Channels\RealtimeBroadcastChannel::class];
        // Standard "broadcast" channel creates a queuable event which runs broadcast for the broadcaster.
        //return ['broadcast'];
    }

    /**
     * Get the broadcastable representation of the notification.
     *
     * @param mixed $notifiable
     *
     * @return BroadcastMessage
     */
    public function toBroadcast($user)
    {
        return new BroadcastMessage([
            'thread_id' => $this->thread->id,
            'number'    => $this->conversation->number,
            'mediums'   => $this->mediums,
        ]);
    }

    public static function fetchPayloadData($payload)
    {
        $data = [];

        $user = auth()->user();

        if (!empty($payload->team_message_id)) {
            return TeamMentionNotification::fetchPayloadData($payload);
        }

        if (empty($payload->thread_id) || empty($payload->mediums)) {
            return $data;
        }

        // Try to convert to array.
        $mediums = (array)$payload->mediums;
        $thread = Thread::find($payload->thread_id);
        $mailbox = ($thread && $thread->conversation) ? $thread->conversation->mailbox : null;

        if (empty($thread) || !$user || !$mailbox || !$user->can('viewCached', $mailbox)) {
            return $data;
        }

        $conversation = $thread->conversation;

        if (empty($payload->mediums)) {
            return $data;
        }

        // The menu's notifications have a new one (js/app/notifications.js fetches them).
        $data['web'] = true;

        // Text and url for the browser push notification
        if (in_array(Subscription::MEDIUM_BROWSER, $mediums)) {
            $data['browser']['text'] = \Helper::stripTags($thread->getActionDescription($conversation->number));
            $data['browser']['url'] = $conversation->url(null, $thread->id);
        }

        return $data;
    }
}
