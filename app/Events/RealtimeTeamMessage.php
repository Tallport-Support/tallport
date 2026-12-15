<?php
/**
 * A message written or pinned in a mailbox's team chat (App\Jmap\Types\TeamMessages):
 * the open room shows it (js/app/teamchat.js), elsewhere it shows beside the logo (js/app/teamnotice.js)
 * and the sidebar's unread badge follows.
 */
namespace App\Events;

use App\Mailbox;
use App\TeamMessage;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeTeamMessage implements ShouldBroadcastNow
{
    use SerializesModels;

    public $data = [];

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function broadcastOn()
    {
        return new \Illuminate\Broadcasting\Channel('mailbox.'.(int) ($this->data['mailbox_id'] ?? 0));
    }

    public function broadcastWith()
    {
        return $this->data;
    }

    public static function dispatchSelf(TeamMessage $message)
    {
        event(new self([
            'mailbox_id'      => $message->mailbox_id,
            'team_message_id' => $message->id,
            'user_id'         => $message->user_id,
        ]));
    }

    /**
     * For users who see the mailbox (App\Jmap\EventSource), with their number of unread messages in
     * all rooms and the newest of them (its text isn't kept with the event, as it's encrypted).
     */
    public static function push(\App\User $user, $payload)
    {
        $mailbox = Mailbox::rememberForever()->find($payload->mailbox_id ?? 0);
        if (!$mailbox || !$user->can('viewCached', $mailbox)) {
            return null;
        }

        return ['teamMessage', [
            'mailboxId' => (string) $mailbox->id,
            'messageId' => (string) ($payload->team_message_id ?? ''),
            'userId'    => (string) ($payload->user_id ?? ''),
            'unread'    => TeamMessage::unreadTotal($user),
            'newest'    => TeamMessage::newestUnreadOfAll($user),
        ],];
    }
}
