<?php

namespace Tests\Feature;

use App\Conversation;
use App\Misc\ConversationActions;
use Tests\FeatureTestCase;

/**
 * ConversationActions refuse a missing conversation or thread, and users
 * without access to the conversation.
 */
class ConversationActionsGuardsTest extends FeatureTestCase
{
    public function testMissingConversationOrThread()
    {
        $user = $this->createUser();
        $not_found = ['msg' => 'Conversation not found'];

        $this->assertSame($not_found, ConversationActions::follow(null, $user));
        $this->assertSame(['msg' => 'Thread not found'], ConversationActions::retrySend(null, $user));
    }

    public function testUserWithoutAccess()
    {
        $mailbox = $this->createMailbox();
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => 'Question']));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();
        $thread = $conversation->threads()->first();
        $outsider = $this->createUser(['permissions' => [\App\User::PERM_DELETE_CONVERSATIONS => true]]);
        $refused = ['msg' => 'Not enough permissions'];

        $this->assertSame($refused, ConversationActions::follow($conversation, $outsider));
        $this->assertSame($refused, ConversationActions::retrySend($thread, $outsider));

        $conversation = $conversation->fresh();
        $this->assertSame('Question', $conversation->subject);
        $this->assertSame(Conversation::STATE_PUBLISHED, (int) $conversation->state);
        $this->assertNull($conversation->user_id);
        $this->assertSame(0, \App\Follower::where('conversation_id', $conversation->id)->count());
    }
}
