<?php
/**
 * User finished viewing conversatin.
 */
namespace App\Events;

use App\Conversation;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeConvViewFinish implements ShouldBroadcastNow
{
    use SerializesModels;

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
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel|array
     */
    public function broadcastOn()
    {
        return new \Illuminate\Broadcasting\Channel($this->channelName());
    }

    /**
     * Get the data to broadcast.
     *
     * @return array
     */
    public function broadcastWith()
    {
        return $this->data;
    }

    /**
     * Get the broadcast channel name for the event.
     *
     * @return string
     */
    protected function channelName()
    {
        return 'conv';
    }

    /**
     * For other users who see the conversation (App\Jmap\EventSource): who stopped viewing it.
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
            'finished'       => true,
        ],];
    }
}
