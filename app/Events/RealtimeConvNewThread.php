<?php
/**
 * New thread created in conversation.
 */
namespace App\Events;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeConvNewThread implements ShouldBroadcastNow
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
        if (!empty($this->data['conversation_id'])) {
            return 'conv.'.$this->data['conversation_id'];
        } else {
            return 'conv.0';
        }
    }

    /**
     * Helper funciton.
     */
    /**
     * $extra: more for the browser, e.g. send_failed (the message couldn't be sent).
     */
    public static function dispatchSelf($thread, $extra = [])
    {
        if ($thread->state != Thread::STATE_PUBLISHED) {
            return;
        }
        $notification_data = [
            'thread_id'       => $thread->id,
            'conversation_id' => $thread->conversation_id,
            // conversation is prefetched in ThreadObserver.
            'mailbox_id'      => $thread->conversation->mailbox_id,
            //'user_id'         => $thread->created_by_user_id,
        ] + $extra;
        event(new \App\Events\RealtimeConvNewThread($notification_data));
    }

    /**
     * For users who see the conversation (App\Jmap\EventSource): its new message, which the
     * browser asks the API for (public/js/app/messages.js), if it has the conversation open.
     */
    public static function push(\App\User $user, $payload)
    {
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-w668-wq26-6c94
        $thread = Thread::find($payload->thread_id ?? 0);
        $conversation = $thread ? $thread->conversation : null;
        if (!$conversation || !$user->can('view', $conversation)) {
            return null;
        }

        return ['message', [
            'conversationId' => (string) $conversation->id,
            'messageId'      => (string) $thread->id,
            'sendFailed'     => !empty($payload->send_failed),
            'aiUpdated'      => !empty($payload->ai_updated),
        ],];
    }
}
