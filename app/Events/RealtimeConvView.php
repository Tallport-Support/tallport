<?php

namespace App\Events;

use App\Conversation;
use Illuminate\Broadcasting\Channel;
//use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeConvView implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * The notifiable entity who received the notification.
     *
     * @var mixed
     */
    //public $notifiable;

    /**
     * The notification instance.
     *
     * @var \Illuminate\Notifications\Notification
     */
    //public $notification;

    /**
     * The notification data.
     *
     * @var array
     */
    public $data = [];

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct(/*$notifiable, $notification,*/ $data)
    {
        $this->data = $data;
        // $this->notifiable = $notifiable;
        // $this->notification = $notification;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel|array
     */
    public function broadcastOn()
    {
        // $channels = $this->notification->broadcastOn();

        // if (!empty($channels)) {
        //     return $channels;
        // }

        return new \Illuminate\Broadcasting\Channel($this->channelName());
        //return [new PrivateChannel()];
    }

    /**
     * Get the data to broadcast.
     *
     * @return array
     */
    public function broadcastWith()
    {
        return $this->data;

        /*return array_merge($this->data, [
            'id'   => $this->notification->id,
            'type' => get_class($this->notification),
        ]);*/
    }

    /**
     * Get the broadcast channel name for the event.
     *
     * @return string
     */
    protected function channelName()
    {
        // if (method_exists($this->notifiable, 'receivesBroadcastNotificationsOn')) {
        //     return $this->notifiable->receivesBroadcastNotificationsOn($this->notification);
        // }

        return 'conv';

        // $class = str_replace('\\', '.', get_class($this->notifiable));

        // return $class.'.'.$this->notifiable->getKey();
    }

    /**
     * Helper funciton.
     */
    public static function dispatchSelf($conversation_id, $user, $replying = false)
    {
        $notification_data = [
            'conversation_id' => $conversation_id,
            'user_id'         => $user->id,
            'user_photo_url'  => $user->getPhotoUrl(false),
            // These has to be encoded to avoid "Unable to JSON encode payload. Error code: 5"
            'user_initials'   => htmlentities($user->getInitials()),
            'user_name'       => htmlentities($user->getFullName()),
            // In list rows ("Noah is replying").
            'user_first_name' => htmlentities($user->getFirstName()),
            'replying'        => (int)$replying,
        ];
        event(new \App\Events\RealtimeConvView($notification_data));
    }

    /**
     * For other users who see the conversation (App\Jmap\EventSource): who is viewing it, or
     * replying.
     */
    public static function push(\App\User $user, $payload)
    {
        if ((int) ($payload->user_id ?? 0) === (int) $user->id) {
            return null;
        }
        $conversation = Conversation::find($payload->conversation_id ?? 0);
        if (!$conversation || !$user->can('view', $conversation)) {
            return null;
        }

        return ['presence', [
            'conversationId' => (string) $conversation->id,
            'userId'         => (string) $payload->user_id,
            'firstName'      => html_entity_decode((string) ($payload->user_first_name ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'replying'       => !empty($payload->replying),
            'finished'       => false,
        ],];
    }
}
