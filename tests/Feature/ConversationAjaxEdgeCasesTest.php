<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Folder;
use App\SendLog;
use App\Thread;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The conversation ajax actions, dialogs and page components when something
 * is missing or not allowed, and their less common paths: drafts with files,
 * emptying folders, moving by mailbox address, the send log of notifications.
 */
class ConversationAjaxEdgeCasesTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function receiveConversation(array $options = [], $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;
        $this->receiveEmail($mailbox, $this->makeEmail(array_merge([
            'from'    => 'Casey Customer <casey@customer.example.org>',
            'to'      => $mailbox->email,
            'subject' => 'Question about my order',
        ], $options)));

        return Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function assertSuccess(array $response)
    {
        $this->assertSame('success', $response['status'], json_encode($response));
    }

    protected function assertError($message, array $response)
    {
        $this->assertSame('error', $response['status']);
        $this->assertSame($message, $response['msg']);
    }

    protected function replyDraft(Conversation $conversation)
    {
        $response = $this->saveDraft($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Not sent yet</p>',
        ]);
        $this->assertSuccess($response);

        return Thread::find($response['thread_id']);
    }

    protected function attach(Thread $thread, $name = 'notes.txt')
    {
        $attachment = Attachment::create($name, 'text/plain', null, 'Some notes', null, false, $thread->id);
        $thread->has_attachments = true;
        $thread->save();
        $thread->conversation->has_attachments = true;
        $thread->conversation->save();

        return $attachment;
    }

    protected function folder($type, $mailbox = null)
    {
        return ($mailbox ?: $this->mailbox)->folders()->where('type', $type)->first();
    }

    // Drafts.

    public function testEditDraft()
    {
        $conversation = $this->receiveConversation();
        $draft = $this->replyDraft($conversation);
        $this->attach($draft);

        // What the composer continues (Message/get's draft).
        $got = $this->result('Message/get', ['ids' => [(string) $draft->id], 'properties' => ['conversationId', 'draft']])['list'][0];
        $this->assertSame((string) $conversation->id, $got['conversationId']);
        $this->assertSame(['reply', '<p>Not sent yet</p>', 'casey@customer.example.org'], [$got['draft']['kind'], $got['draft']['body'], $got['draft']['to']]);
        $this->assertSame(['notes.txt'], array_column($got['draft']['attachments'], 'name'));
        $this->assertSame(Attachment::where('thread_id', $draft->id)->value('id'), decrypt($got['draft']['attachments'][0]['id']));
    }

    /**
     * Only drafts the user sees are continued.
     */
    public function testEditDraftProblems()
    {
        $other_mailbox = $this->createMailbox();
        $this->receiveEmail($other_mailbox, $this->makeEmail(['from' => 'robin@customer.example.org', 'to' => $other_mailbox->email]));
        $other = Conversation::where('mailbox_id', $other_mailbox->id)->first();
        $other_draft = $this->saveDraft($this->createAdmin(), ['mailbox_id' => $other_mailbox->id, 'conversation_id' => $other->id, 'body' => '<p>Not yours</p>'])['thread_id'];

        $this->assertSame(['999999', (string) $other_draft], $this->result('Message/get', ['ids' => ['999999', (string) $other_draft], 'properties' => ['draft']])['notFound']);
    }

    public function testUploadWithoutAFile()
    {
        $this->assertSame('blobNotFound', $this->failure('Message/upload', ['blobId' => 'Bnothing', 'name' => 'notes.txt']));
        $this->assertSame('invalidArguments', $this->failure('Message/upload', ['blobId' => $this->uploadBlob($this->agent, 'Some notes'), 'name' => ' ']));
        // Someone else's upload.
        $this->assertSame('blobNotFound', $this->failure('Message/upload', ['blobId' => $this->uploadBlob($this->createUser(), 'Some notes'), 'name' => 'notes.txt']));
    }

    public function testUploadAsAnAttachment()
    {
        $blob_id = $this->uploadBlob($this->agent, 'Some notes', 'text/plain');

        $response = $this->result('Message/upload', ['blobId' => $blob_id, 'name' => 'notes.txt', 'attach' => true]);

        $attachment = Attachment::find(decrypt($response['attachmentId']));
        $this->assertSame(['notes.txt', 'text/plain', false], [$attachment->file_name, $attachment->mime_type, (bool) $attachment->embedded]);
        $this->assertEquals($this->agent->id, $attachment->user_id);
        $this->assertSame($attachment->url(), $response['url']);
        $this->assertNull(\App\Jmap\Blobs::get($this->agent, $blob_id), 'The upload is used up.');

        // An image in the text (attach false) is embedded.
        $image = $this->result('Message/upload', ['blobId' => $this->uploadBlob($this->agent, 'Some notes'), 'name' => 'pasted.txt']);
        $this->assertTrue((bool) Attachment::find(decrypt($image['attachmentId']))->embedded);
    }

    // Customer.

    public function testChangeCustomerToOneTheUserCannotSee()
    {
        config(['app.limit_user_customer_visibility' => true]);
        $conversation = $this->receiveConversation();
        // Robin only wrote to another mailbox.
        $other_mailbox = $this->createMailbox();
        $this->receiveConversation(['from' => 'robin@customer.example.org'], $other_mailbox);

        $this->assertSame('notFound', $this->failure('Conversation/changeCustomer', ['id' => (string) $conversation->id, 'email' => 'robin@customer.example.org']));
        $this->assertSame('casey@customer.example.org', $conversation->fresh()->customer_email);
        // Nor made anew.
        $this->assertSame('forbidden', $this->failure('Conversation/changeCustomer', ['id' => (string) $conversation->id, 'email' => 'robin@customer.example.org', 'firstName' => 'Robin']));
        $this->assertSame('casey@customer.example.org', $conversation->fresh()->customer_email);
    }

    /**
     * A customer the user makes in Change Customer is theirs to take, although they see only
     * customers of their mailboxes and it has no conversations yet.
     */
    public function testChangeCustomerToOneTheUserJustCreated()
    {
        config(['app.limit_user_customer_visibility' => true]);
        $conversation = $this->receiveConversation();

        $changed = $this->result('Conversation/changeCustomer', ['id' => (string) $conversation->id, 'email' => 'robin@customer.example.org', 'firstName' => 'Robin']);

        $robin = Customer::getByEmail('robin@customer.example.org');
        $this->assertSame((string) $robin->id, $changed['customerId']);
        $this->assertEquals($robin->id, $conversation->fresh()->customer_id);
    }

    // Star, edit.

    /**
     * A star (the list's menu: keyword $flagged) leaves conversations the user can't see alone.
     */
    public function testStarProblems()
    {
        $limited = $this->createUser(['permissions' => [User::PERM_ONLY_ASSIGNED_TICKETS => true]]);
        $this->mailbox->users()->attach($limited->id);
        $this->mailbox->syncPersonalFolders([$this->agent->id, $limited->id]);
        $not_theirs = $this->receiveConversation();

        $result = $this->result('Conversation/set', ['update' => [(string) $not_theirs->id => ['keywords/$flagged' => true]]], $limited);

        $this->assertSame('notFound', $result['notUpdated'][(string) $not_theirs->id]['type']);
        $this->assertFalse($not_theirs->isStarredByUser($limited->id));
    }

    // Empty folder.

    public function testEmptyFolderNeedsTheDeletePermission()
    {
        $this->assertSame('forbidden', $this->failure('Folder/empty', ['id' => (string) $this->folder(Folder::TYPE_DELETED)->id]));
    }

    public function testOnlyTheSpamAndDeletedFoldersOfAccessibleMailboxesCanBeEmptied()
    {
        $deleter = $this->createUser(['permissions' => [User::PERM_DELETE_CONVERSATIONS => true]]);
        $this->mailbox->users()->attach($deleter->id);
        $conversation = $this->receiveConversation();
        $other_mailbox = $this->createMailbox();

        $this->assertSame('notFound', $this->failure('Folder/empty', ['id' => '999999'], $deleter));
        $this->assertSame('notFound', $this->failure('Folder/empty', ['id' => (string) $this->folder(Folder::TYPE_UNASSIGNED)->id], $deleter));
        $this->assertSame('forbidden', $this->failure('Folder/empty', ['id' => (string) $this->folder(Folder::TYPE_SPAM, $other_mailbox)->id], $deleter));
        $this->assertSame('invalidArguments', $this->failure('Folder/empty', ['id' => 5], $deleter));
        $this->assertNotNull(Conversation::find($conversation->id));
    }

    public function testEmptyFolderDeletesOnlyAssignedConversationsForUsersWhoSeeOnlyThose()
    {
        $limited = $this->createUser(['permissions' => [User::PERM_DELETE_CONVERSATIONS => true, User::PERM_ONLY_ASSIGNED_TICKETS => true]]);
        $this->mailbox->users()->attach($limited->id);
        $theirs = $this->receiveConversation(['subject' => 'Theirs']);
        $others = $this->receiveConversation(['subject' => 'Others', 'from' => 'robin@customer.example.org']);
        foreach ([$theirs, $others] as $conversation) {
            $conversation->user_id = $conversation->id == $theirs->id ? $limited->id : $this->agent->id;
            $conversation->status = Conversation::STATUS_SPAM;
            $conversation->updateFolder();
            $conversation->save();
        }
        $spam = $this->folder(Folder::TYPE_SPAM);
        $this->assertSame(2, Conversation::where('folder_id', $spam->id)->count());

        $this->result('Folder/empty', ['id' => (string) $spam->id], $limited);

        $this->assertNull(Conversation::find($theirs->id));
        $this->assertNotNull(Conversation::find($others->id));
    }

    // Move.

    public function testMoveByMailboxAddress()
    {
        $conversation = $this->receiveConversation();
        $sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);

        $this->assertSame((string) $sales->id, $this->result('Conversation/move', ['id' => (string) $conversation->id, 'mailboxEmail' => $sales->email])['mailboxId']);

        $this->assertEquals($sales->id, $conversation->fresh()->mailbox_id);
    }

    public function testMoveProblems()
    {
        $conversation = $this->receiveConversation();

        $move = fn (array $arguments, $user = null) => $this->jmap([['Conversation/move', $arguments, 'm']], $user)['m'][1];
        $this->assertSame(['notFound', 'Conversation not found'], array_values($move(['id' => '999999', 'mailboxId' => (string) $this->mailbox->id])));
        $this->assertSame('notFound', $move(['id' => (string) $conversation->id, 'mailboxId' => (string) $this->mailbox->id], $this->createUser())['type']);
        $this->assertSame(['notFound', 'Mailbox not found'], array_values($move(['id' => (string) $conversation->id, 'mailboxEmail' => 'nowhere@example.org'])));
        $this->assertSame('invalidArguments', $move(['id' => (string) $conversation->id])['type'], 'A mailbox or its address.');
        $this->assertSame('invalidArguments', $move(['id' => (string) $conversation->id, 'mailboxId' => (string) $this->mailbox->id, 'mailboxEmail' => 'x@example.org'])['type']);
        $this->assertEquals($this->mailbox->id, $conversation->fresh()->mailbox_id);
    }

    public function testMoveNeedsAccessToTheConversationsMailbox()
    {
        $conversation = $this->receiveConversation();
        $admin = $this->createAdmin();
        $sales = $this->createMailbox([], ['name' => 'Sales']);
        // A module (e.g. one restricting admins) takes the mailbox away.
        \Eventy::addFilter('mailbox.user_has_access', function ($value, $mailbox) use ($conversation) {
            return $mailbox->id == $conversation->mailbox_id ? false : $value;
        }, 20, 3);

        $refused = $this->failure('Conversation/move', ['id' => (string) $conversation->id, 'mailboxId' => (string) $sales->id], $admin);

        \Eventy::removeAllFilters('mailbox.user_has_access');
        $this->assertSame('forbidden', $refused);
        $this->assertEquals($this->mailbox->id, $conversation->fresh()->mailbox_id);
    }

    /**
     * Moved into a mailbox of others, it's out of the user's sight (the app goes back to the list).
     */
    public function testMovingToAMailboxOfOthers()
    {
        $sales = $this->createMailbox([], ['name' => 'Sales']);
        $conversation = $this->receiveConversation(['subject' => 'First']);

        $moved = $this->result('Conversation/move', ['id' => (string) $conversation->id, 'mailboxId' => (string) $sales->id]);

        $this->assertFalse($moved['visible']);
        $this->assertEquals($sales->id, $conversation->fresh()->mailbox_id);
    }

    // Merge.

    public function testMergeProblemsWithTheConversation()
    {
        $conversation = $this->receiveConversation();
        $other = $this->receiveConversation(['from' => 'robin@customer.example.org']);

        $this->assertSame('notFound', $this->failure('Conversation/merge', ['id' => '999999', 'otherIds' => [(string) $other->id]]));
        $this->assertSame('notFound', $this->failure('Conversation/merge', ['id' => (string) $conversation->id, 'otherIds' => [(string) $other->id]], $this->createUser()));
        $this->assertSame('invalidArguments', $this->failure('Conversation/merge', ['id' => (string) $conversation->id, 'otherIds' => []]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/merge', ['id' => (string) $conversation->id, 'otherIds' => [(int) $other->id]]));
        $merged = $this->result('Conversation/merge', ['id' => (string) $conversation->id, 'otherIds' => ['999999']]);
        $this->assertSame(['notFound', 'Conversation not found'], [$merged['notMerged']['999999']['type'], $merged['notMerged']['999999']['description']]);
        $this->assertNotNull(Conversation::find($other->id));
    }

    public function testMergeSearchDoesNotFindConversationsTheUserCannotSee()
    {
        $hidden = $this->receiveConversation([], $this->createMailbox());

        $this->assertNotContains((string) $hidden->id, $this->result('Conversation/query', ['filter' => ['text' => '#'.$hidden->number]])['ids']);
    }

    // Dialogs.

    public function testDialogsNeedAnExistingThread()
    {
        foreach (['Message/sendLog', 'Message/original', 'Message/showImages'] as $method) {
            $this->assertSame('notFound', $this->failure($method, []), $method);
            $this->assertSame('notFound', $this->failure($method, ['id' => '999999']), $method);
            $this->assertSame('notFound', $this->failure($method, ['id' => 'abc']), $method);
        }
        $this->actingAs($this->agent)->get('/thread/999999/original')->assertNotFound();
    }

    public function testSendLogListsUserNotificationsApart()
    {
        $conversation = $this->receiveConversation();
        $thread = $conversation->threads()->first();
        SendLog::log($thread->id, 'notification-1@example.org', $this->agent->email, SendLog::MAIL_TYPE_USER_NOTIFICATION, SendLog::STATUS_ACCEPTED, null, $this->agent->id);
        SendLog::log($thread->id, 'reply-1@example.org', 'casey@customer.example.org', SendLog::MAIL_TYPE_AUTO_REPLY, SendLog::STATUS_SEND_ERROR, null, null, 'Mailbox full', 'QUEUE1');

        $log = $this->result('Message/sendLog', ['id' => (string) $thread->id]);

        $this->assertSame([$this->agent->email], array_column($log['users'], 'email'));
        $this->assertSame(['neutral', false], [$log['users'][0]['entries'][0]['tone'], isset($log['users'][0]['entries'][0]['smtpQueueId'])]);
        $this->assertSame('casey@customer.example.org', $log['customers'][0]['email']);
        $this->assertSame(
            ['tone' => 'danger', 'message' => 'Mailbox full', 'smtpQueueId' => 'QUEUE1', 'isAutoReply' => true],
            array_intersect_key($log['customers'][0]['entries'][0], array_flip(['tone', 'message', 'smtpQueueId', 'isAutoReply']))
        );
        $this->assertNull($log['channel']);
        $this->assertSame('', $log['notSent']);
    }

    public function testShowOriginalOfACustomerMessageWithoutTheEmailShowsTheSavedBody()
    {
        $conversation = $this->receiveConversation(['body' => 'Saved body text']);
        $thread = $conversation->threads()->first();
        // Received before sources were stored.
        \App\Incoming\RawSources::deleteByThreadIds([$thread->id]);

        $original = $this->result('Message/original', ['id' => (string) $thread->id]);

        $this->assertStringContainsString('Saved body text', $original['bodyHtml']);
        $this->assertFalse($original['isFetched']);
        $this->assertNull($original['emlUrl']);
    }
}
