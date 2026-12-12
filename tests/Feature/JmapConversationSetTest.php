<?php

namespace Tests\Feature;

use App\Conversation;
use App\ConversationRead;
use App\Inbox\Changes;
use App\Thread;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Conversation/set: what the user changes through the API (the browser's list), each as the app
 * does it, and only what they may.
 */
class JmapConversationSetTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $teammate;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'permissions' => [User::PERM_DELETE_CONVERSATIONS => true]]);
        $this->teammate = $this->createUser(['first_name' => 'Sam']);
        $this->mailbox = $this->createMailbox([$this->agent, $this->teammate], ['name' => 'Support']);
        Changes::forget();
    }

    protected function conversation($subject = 'Question')
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => $subject,
        ]));
        Changes::forget();

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function change(array $arguments, $user = null)
    {
        Changes::forget();

        return $this->result('Conversation/set', $arguments, $user);
    }

    protected function object(Conversation $conversation, $user = null)
    {
        return $this->result('Conversation/get', ['ids' => [(string) $conversation->id]], $user)['list'][0];
    }

    public function testReadAndStarredForTheUser()
    {
        $conversation = $this->conversation();
        $id = (string) $conversation->id;

        $result = $this->change(['update' => [$id => ['keywords/$seen' => true, 'keywords/$flagged' => true]]]);
        // Starred: in their Starred folder too, said besides (not asked for as such).
        $starred = (string) $this->mailbox->folders()->where('type', \App\Folder::TYPE_STARRED)->where('user_id', $this->agent->id)->first()->id;
        $this->assertSame([$conversation->id], array_keys($result['updated']));
        $this->assertArrayHasKey($starred, $result['updated'][$id]['folderIds']);
        $this->assertArrayNotHasKey('keywords', $result['updated'][$id]);
        $this->assertNotSame($result['oldState'], $result['newState']);
        $this->assertSame([], ConversationRead::unreadIds([$conversation], $this->agent));
        $this->assertTrue($conversation->fresh()->isStarredByUser($this->agent->id));
        $this->assertSame(['$seen' => true, '$flagged' => true], $this->object($conversation)['keywords']);
        $this->assertSame([$conversation->id], ConversationRead::unreadIds([$conversation], $this->teammate), 'For them only.');

        // Removed (null), or the keywords whole.
        $this->change(['update' => [$id => ['keywords/$flagged' => null]]]);
        $this->assertFalse($conversation->fresh()->isStarredByUser($this->agent->id));
        $this->change(['update' => [$id => ['keywords' => ['$flagged' => true]]]]);
        $this->assertSame(['$flagged' => true], $this->object($conversation)['keywords'], 'Unread and starred.');

        $changes = $this->result('Conversation/changes', ['sinceState' => $result['newState']]);
        $this->assertSame([$id], $changes['updated'], 'The copies follow.');
    }

    public function testStatusAndAssigneeAsTheAppChangesThem()
    {
        $conversation = $this->conversation();
        $id = (string) $conversation->id;

        // Closing takes it (Conversation::takeOwnership()): said besides, as it wasn't asked.
        $result = $this->change(['update' => [$id => ['status' => Conversation::STATUS_CLOSED]]]);
        $this->assertSame((string) $this->agent->id, $result['updated'][$id]['assigneeId']);
        $this->assertArrayNotHasKey('status', $result['updated'][$id]);
        $conversation->refresh();
        $this->assertSame(Conversation::STATUS_CLOSED, (int) $conversation->status);
        $this->assertTrue($conversation->threads()->where('type', Thread::TYPE_LINEITEM)->where('action_type', Thread::ACTION_TYPE_STATUS_CHANGED)
            ->where('created_by_user_id', $this->agent->id)->exists(), 'A line in the conversation, as from its page.');

        // Back as it was (an undo): both in one patch.
        $result = $this->change(['update' => [$id => ['status' => Conversation::STATUS_ACTIVE, 'assigneeId' => null]]]);
        $this->assertEmpty(array_intersect(['status', 'assigneeId'], array_keys($result['updated'][$id] ?? [])));
        $conversation->refresh();
        $this->assertSame([Conversation::STATUS_ACTIVE, null], [(int) $conversation->status, $conversation->user_id]);

        $this->change(['update' => [$id => ['assigneeId' => (string) $this->teammate->id]]]);
        $this->assertSame($this->teammate->id, $conversation->fresh()->user_id);
        $this->assertTrue($conversation->threads()->where('action_type', Thread::ACTION_TYPE_USER_CHANGED)->exists());
    }

    public function testToTheDeletedFolderAndBackAndForever()
    {
        $conversation = $this->conversation();
        $id = (string) $conversation->id;

        $result = $this->change(['update' => [$id => ['state' => Conversation::STATE_DELETED]]]);
        $this->assertSame(Conversation::STATE_DELETED, (int) $conversation->fresh()->state);
        $deleted = (string) $this->mailbox->folders()->where('type', \App\Folder::TYPE_DELETED)->first()->id;
        $this->assertSame([$deleted => true], $result['updated'][$id]['folderIds'], 'Now in Deleted.');

        $this->change(['update' => [$id => ['state' => Conversation::STATE_PUBLISHED]]]);
        $this->assertSame(Conversation::STATE_PUBLISHED, (int) $conversation->fresh()->state);
        $this->assertTrue($conversation->threads()->where('action_type', Thread::ACTION_TYPE_RESTORE_TICKET)->exists());

        // Forever: from Deleted only.
        $result = $this->change(['destroy' => [$id]]);
        $this->assertSame('forbidden', $result['notDestroyed'][$id]['type']);
        $this->assertSame('Only deleted conversations can be deleted forever.', $result['notDestroyed'][$id]['description']);
        $this->change(['update' => [$id => ['state' => Conversation::STATE_DELETED]]]);
        $result = $this->change(['destroy' => [$id]]);
        $this->assertSame([$id], $result['destroyed']);
        $this->assertNull(Conversation::find($conversation->id));
    }

    public function testOnlyWhatTheUserMay()
    {
        $conversation = $this->conversation();
        $id = (string) $conversation->id;
        $elsewhere = $this->createMailbox([$this->createUser()], ['name' => 'Private']);
        $this->receiveEmail($elsewhere, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $elsewhere->email, 'subject' => 'Not theirs']));
        $other = (string) Conversation::where('mailbox_id', $elsewhere->id)->value('id');
        $stranger = $this->createUser();

        $result = $this->change(['update' => [
            $other => ['keywords/$seen' => true],
            $id    => ['assigneeId' => (string) $stranger->id],
        ], 'destroy' => [$other]]);
        $this->assertSame('notFound', $result['notUpdated'][$other]['type']);
        $this->assertSame('notFound', $result['notDestroyed'][$other]['type']);
        $this->assertSame(['type' => 'invalidProperties', 'description' => 'Not enough permissions', 'properties' => ['assigneeId']], $result['notUpdated'][$id], 'Not of the mailbox.');

        // Deleting needs the permission.
        $result = $this->change(['update' => [$id => ['state' => Conversation::STATE_DELETED, 'keywords/$seen' => true]]], $this->teammate);
        $this->assertSame('forbidden', $result['notUpdated'][$id]['type']);
        $this->assertSame([$conversation->id], ConversationRead::unreadIds([$conversation], $this->teammate), 'Nothing of it changed.');

        // A website chat the customer left can't be reopened.
        $conversation->channel = 1;
        $conversation->setMeta('chat_unavailable', true);
        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();
        $result = $this->change(['update' => [$id => ['status' => Conversation::STATUS_ACTIVE]]]);
        $this->assertSame('forbidden', $result['notUpdated'][$id]['type']);
        $this->assertSame(Conversation::STATUS_CLOSED, (int) $conversation->fresh()->status);
    }

    public function testWhatCantBeSet()
    {
        $conversation = $this->conversation();
        $id = (string) $conversation->id;

        $result = $this->change([
            'create' => ['new' => ['subject' => 'Hello']],
            'update' => [$id => ['subject' => 'Changed', 'status' => Conversation::STATUS_ACTIVE]],
        ]);
        $this->assertSame('forbidden', $result['notCreated']['new']['type']);
        $this->assertSame(['subject'], $result['notUpdated'][$id]['properties']);
        foreach ([['status' => 99], ['keywords' => ['$draft' => true]], ['keywords/$seen' => 'yes'], ['assigneeId' => 5], ['state' => Conversation::STATE_DRAFT]] as $patch) {
            $this->assertSame('invalidProperties', $this->change(['update' => [$id => $patch]])['notUpdated'][$id]['type'], json_encode($patch));
        }
        $this->assertSame('invalidPatch', $this->change(['update' => [$id => ['not an object']]])['notUpdated'][$id]['type']);

        $this->assertSame('stateMismatch', $this->failure('Conversation/set', ['ifInState' => 'old', 'update' => [$id => ['keywords/$seen' => true]]]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/set', ['destroy' => [1]]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/set', ['update' => [['status' => 1]]]));
    }
}
