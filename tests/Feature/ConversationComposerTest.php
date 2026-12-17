<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use Illuminate\Support\Str;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The open conversation's composer (public/js/app/composer.js) through the API: what it's given
 * (Composer/get), drafts it saves and discards (Message/set), what it sends (Message/send, through
 * App\Misc\ConversationReplies) and the addresses it suggests and checks (Address/query, /get).
 */
class ConversationComposerTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Broken zipper',
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
    }

    protected function composer($user = null)
    {
        return $this->result('Composer/get', ['ids' => [(string) $this->conversation->id]], $user)['list'][0] ?? null;
    }

    /**
     * Sent from the composer: the answer for it ({id, nextUrl, toast}, or the refusal).
     */
    protected function send(array $message, $user = null)
    {
        $answer = $this->result('Message/send', ['send' => ['m' => $message + [
            'conversationId' => (string) $this->conversation->id,
            'submissionKey'  => (string) Str::uuid(),
            'status'         => Conversation::STATUS_ACTIVE,
        ]]], $user);

        return $answer['sent']['m'] ?? $answer['notSent']['m'];
    }

    protected function setDraft(array $arguments)
    {
        return $this->result('Message/set', $arguments);
    }

    protected function createDraft(array $message)
    {
        return $this->setDraft(['create' => ['d' => $message + ['conversationId' => (string) $this->conversation->id]]]);
    }

    protected function getDraft($id)
    {
        return $this->result('Message/get', ['ids' => [(string) $id], 'properties' => ['draft']])['list'][0];
    }

    public function testWhatTheComposerIsGiven()
    {
        $colleague = $this->createUser(['first_name' => 'Robin', 'last_name' => 'Colleague']);
        $this->mailbox->users()->attach($colleague->id);
        $composer = $this->composer();

        $this->assertSame([(string) $this->conversation->id, (string) $this->mailbox->id, false, null], [$composer['id'], $composer['mailboxId'], $composer['chat'], $composer['chatUnavailable']]);
        $this->assertSame([], $composer['from'], 'No aliases: nothing to choose.');
        $this->assertSame($this->agent->replyStatus(), $composer['status']);
        $this->assertNotContains(Conversation::STATUS_SPAM, array_column($composer['statuses'], 'id'));
        $this->assertSame([['id' => (string) $colleague->id, 'name' => 'Robin Colleague']], $composer['assignees'], 'Others: the user is "Me".');
        $this->assertNull($composer['formats'], 'Email: all formatting.');
        $this->assertSame(Conversation::$email_history_codes, array_column($composer['history'], 'code'));
        $this->assertSame('Casey Customer', $composer['customerName']);

        // Only for who sees the conversation; a new one's (a draft conversation) is written with its draft.
        $this->assertNull($this->composer($this->createUser()));
        $this->conversation->state = Conversation::STATE_DRAFT;
        $this->conversation->save();
        $this->assertSame('email', $this->composer()['draft']['type']);
    }

    public function testUnavailableChatAllowsOnlyANote()
    {
        $this->conversation->channel = \App\Matrix\Matrix::CHANNEL;
        $this->conversation->save();
        \App\Misc\ChatConversations::markUnavailable($this->conversation);
        $this->conversation->refresh();

        $composer = $this->composer();
        $this->assertTrue($composer['chat']);
        $this->assertSame(\App\Misc\ChatConversations::unavailableMessage(), $composer['chatUnavailable']);
        $this->assertFalse($composer['aiDrafts']);
        // The toolbar (public/js/app/toolbar.js): a note alone, and no Active or Pending.
        $details = $this->result('Details/get', ['ids' => [(string) $this->conversation->id]])['list'][0];
        $this->assertSame([false, true, false], [$details['actions']['reply'], $details['actions']['note'], $details['aiDrafts']]);
        $this->assertTrue($details['chatUnavailable']);
    }

    /**
     * To, when it's the conversation's customer alone: a read-only token, as Cc's are; a name with a
     * comma would split into two, so then the address alone.
     */
    public function testToIsAReadOnlyToken()
    {
        $this->assertSame('Casey Customer <casey@customer.example.org>', $this->composer()['toLabel']);

        $this->conversation->customer->first_name = 'Customer, Casey';
        $this->conversation->customer->last_name = '';
        $this->conversation->customer->save();
        $this->assertSame('casey@customer.example.org', $this->composer()['toLabel']);
    }

    public function testUnnamedCustomerShowsOnlyTheAddressBeingOffered()
    {
        $customer = $this->conversation->customer;
        $customer->first_name = '';
        $customer->last_name = '';
        $customer->save();

        $this->assertSame('casey@customer.example.org', $this->composer()['toLabel']);

        $customer->addEmail('casey@work.example.org');
        $this->assertEqualsCanonicalizing([
            ['email' => 'casey@customer.example.org', 'name' => 'casey@customer.example.org'],
            ['email' => 'casey@work.example.org', 'name' => 'casey@work.example.org'],
        ], $this->composer()['to']);
    }

    public function testAddressAsDisplayNameIsNotRepeated()
    {
        $customer = $this->conversation->customer;
        $customer->first_name = 'Casey@customer.example.org';
        $customer->last_name = '';
        $customer->save();

        $this->assertSame('casey@customer.example.org', $this->composer()['toLabel']);
    }

    public function testSendsAReplyWithCc()
    {
        $this->assertSame(['invalidProperties', 'Please enter a message'], [$this->send(['kind' => 'reply', 'bodyHtml' => '<p></p>'])['type'], $this->send(['kind' => 'reply', 'bodyHtml' => '<p></p>'])['description']]);

        $key = (string) Str::uuid();
        $message = ['kind' => 'reply', 'cc' => ['pat@customer.example.org', ' '], 'bodyHtml' => '<p>A new zipper is on its way.</p>', 'submissionKey' => $key, 'status' => Conversation::STATUS_PENDING];
        $sent = $this->send($message);
        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertSame((string) $reply->id, $sent['id']);
        $this->assertNotEmpty($sent['nextUrl']);
        $this->assertSame('Message sent', $sent['toast']['text'] ?? null, 'The toast a page after it would show.');
        $this->assertSame((string) $reply->id, $sent['toast']['undoId'], 'Undo: Message/undo.');
        $this->assertStringContainsString('A new zipper', $reply->body);
        $this->assertSame(['pat@customer.example.org'], $reply->getCcArray());
        $this->assertSame(Conversation::STATUS_PENDING, $this->conversation->fresh()->status);

        // Sent again (the answer lost on the way): not sent twice.
        $this->send($message);
        $this->assertSame(1, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());
        $this->assertCount(1, $this->sentEmailsTo('casey@customer.example.org'));

        // Recipient fields suggest customers.
        $this->assertSame(['casey@customer.example.org'], $this->result('Address/query', ['filter' => ['text' => 'casey']])['ids']);
        $this->assertSame('Casey Customer', $this->result('Address/get', ['ids' => ['casey@customer.example.org']])['list'][0]['name']);
    }

    public function testAddsANoteAndForwards()
    {
        $sent = $this->send(['kind' => 'note', 'bodyMarkdown' => 'Warranty **covers** it.', 'cc' => ['pat@customer.example.org']]);
        $note = $this->conversation->threads()->where('type', Thread::TYPE_NOTE)->first();
        $this->assertStringContainsString('<strong>covers</strong>', $note->body);
        $this->assertSame([], $note->getCcArray(), 'A note goes to nobody.');
        $this->assertCount(0, $this->sentEmailsTo('casey@customer.example.org'));
        // Not sent, so no Undo Send: it can be edited or deleted.
        $this->assertSame(['text' => 'Note added', 'undoId' => null, 'undoUntil' => null], $sent['toast']);
        $this->assertSame(['error' => 'forbidden'], $this->undoSend($this->agent, $note));
        $this->assertEquals(Thread::STATE_PUBLISHED, $note->fresh()->state);

        $this->assertTrue($this->result('Address/get', ['ids' => ['noreply@vendor.example.org']])['list'][0]['isNoreply'], 'Warned about.');
        $sent = $this->send(['kind' => 'forward', 'to' => ['noreply@vendor.example.org'], 'bodyHtml' => '<p>Please check this.</p>', 'status' => Conversation::STATUS_PENDING]);
        $this->assertCount(1, $this->sentEmailsTo('noreply@vendor.example.org'));
        $this->assertSame($sent['id'], $sent['toast']['undoId'], 'A forward is sent: Undo.');
    }

    public function testDraftsAreSavedEditedAndDiscarded()
    {
        $id = $this->createDraft(['kind' => 'reply', 'cc' => ['pat@customer.example.org'], 'bodyHtml' => '<p>Draft answer</p>'])['created']['d']['id'];
        $draft = Thread::find($id);
        $this->assertSame(Thread::STATE_DRAFT, $draft->state);
        $this->assertCount(0, $this->sentEmailsTo('casey@customer.example.org'), 'Drafts are not sent.');

        $this->assertSame([$id => null], $this->setDraft(['update' => [$id => ['bodyHtml' => '<p>Better answer</p>', 'cc' => ['pat@customer.example.org']]]])['updated']);
        // Continued later (its Edit, or ?show_draft=): what was written.
        $this->assertSame([
            'kind' => 'reply', 'body' => '<p>Better answer</p>', 'markdown' => false, 'to' => 'casey@customer.example.org',
            'cc' => ['pat@customer.example.org'], 'bcc' => [], 'from' => '', 'attachments' => [],
        ], $this->getDraft($id)['draft']);
        $this->setDraft(['update' => [$id => ['bodyMarkdown' => 'Even **better**']]]);
        $this->assertSame(['Even **better**', true], array_values(array_intersect_key($this->getDraft($id)['draft'], ['body' => 1, 'markdown' => 1])));

        $this->assertSame([$id], $this->setDraft(['destroy' => [$id]])['destroyed']);
        $this->assertNull(Thread::find($id));

        $this->assertSame('notFound', $this->result('Message/set', ['create' => ['d' => ['conversationId' => (string) $this->conversation->id, 'kind' => 'reply', 'bodyHtml' => '<p>Hi</p>']]], $this->createUser())['notCreated']['d']['type']);
    }

    /**
     * A forward takes copies of the conversation's files, which the draft keeps.
     */
    public function testForwardTakesTheFilesAlong()
    {
        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        \App\Attachment::create('invoice.pdf', 'application/pdf', null, '%PDF-1.4', null, false, $thread->id);
        $thread->has_attachments = true;
        $thread->save();
        $this->conversation->has_attachments = true;
        $this->conversation->save();

        $created = $this->createDraft(['kind' => 'forward', 'forwardAttachments' => true, 'convHistory' => 'full'])['created']['d'];

        $this->assertSame(['invoice.pdf'], array_column($created['attachments'], 'name'));
        $draft = Thread::find($created['id']);
        $this->assertSame(Thread::STATE_DRAFT, $draft->state);
        $this->assertTrue($draft->isForward());
        $this->assertSame(['invoice.pdf'], $draft->attachments->pluck('file_name')->all());
        $this->assertSame(1, $thread->attachments()->count(), 'Copies: the original stays.');

        // Continued later: a forward again, with its files and address.
        $this->setDraft(['update' => [$created['id'] => ['to' => ['repairs@vendor.example.org'], 'bodyHtml' => '<p>Please fix</p>', 'attachments' => [['id' => $created['attachments'][0]['id']]]]]]);
        $got = $this->getDraft($created['id'])['draft'];
        $this->assertSame(['forward', ['repairs@vendor.example.org']], [$got['kind'], $got['to']]);
        $this->assertSame([['invoice.pdf', false]], array_map(fn ($file) => [$file['name'], $file['embed']], $got['attachments']));
    }

    /**
     * A draft another user's conversation holds, or one already sent: refused, so the composer
     * keeps what was written.
     */
    public function testDraftAndSendErrors()
    {
        $other_mailbox = $this->createMailbox();
        $this->receiveEmail($other_mailbox, $this->makeEmail(['from' => 'pat@customer.example.org', 'to' => $other_mailbox->email]));
        $other_thread = Thread::whereHas('conversation', fn ($query) => $query->where('mailbox_id', $other_mailbox->id))->first();

        $answer = $this->setDraft(['update' => [$other_thread->id => ['bodyHtml' => '<p>Draft</p>']], 'destroy' => [(string) $other_thread->id]]);
        $this->assertSame(['notFound', 'notFound'], [$answer['notUpdated'][$other_thread->id]['type'], $answer['notDestroyed'][$other_thread->id]['type']]);
        $this->assertNotNull(Thread::find($other_thread->id));

        $sent = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $refused = $this->send(['kind' => 'reply', 'draftId' => (string) $sent->id, 'bodyHtml' => '<p>Answer</p>']);
        $this->assertSame(['forbidden', 'Message has been already sent. Please discard this draft.'], [$refused['type'], $refused['description']]);
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        // A draft saved once it's sent (a chat's field is empty right after sending) leaves what went out.
        $draft = $this->createDraft(['kind' => 'reply', 'bodyHtml' => '<p>Half</p>'])['created']['d']['id'];
        $reply = $this->send(['kind' => 'reply', 'draftId' => $draft, 'bodyHtml' => '<p>The whole answer</p>']);
        $this->assertSame($draft, $reply['id']);
        $this->assertArrayHasKey($draft, $this->setDraft(['update' => [$draft => ['bodyHtml' => '', 'cc' => [], 'bcc' => []]]])['notUpdated']);
        $this->assertSame('<p>The whole answer</p>', Thread::find($draft)->body);

        $this->assertSame('invalidProperties', $this->send(['kind' => 'reply', 'bodyHtml' => '<p>Hi</p>', 'status' => Conversation::STATUS_SPAM])['type']);
        $this->assertSame('invalidProperties', $this->send(['kind' => 'reply', 'bodyHtml' => '<p>Hi</p>', 'submissionKey' => 'again'])['type']);
    }

    /**
     * A note isn't a draft on the server (the browser keeps it).
     */
    public function testNotesAreNotSavedAsDrafts()
    {
        $this->assertSame('invalidProperties', $this->createDraft(['kind' => 'note', 'bodyHtml' => '<p>Internal</p>'])['notCreated']['d']['type']);

        $this->assertSame(0, Thread::where('state', Thread::STATE_DRAFT)->count());
    }

    /**
     * Uploaded files and a saved reply's files go with the message; a removed one doesn't.
     */
    public function testAttachments()
    {
        $upload = \App\Attachment::create('photo.jpg', 'image/jpeg', null, 'jpeg', null, false);
        $saved = \App\Attachment::create('manual.pdf', 'application/pdf', null, '%PDF-1.4', null, false);
        \App\Attachment::create('wrong.txt', 'text/plain', null, 'oops', null, false);

        $this->send(['kind' => 'reply', 'bodyHtml' => '<p>See the files.</p>', 'savedReplyId' => '7', 'attachments' => [['id' => encrypt($upload->id)], ['id' => encrypt($saved->id)]]]);

        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertEqualsCanonicalizing(['photo.jpg', 'manual.pdf'], $reply->attachments->pluck('file_name')->all());
        $this->assertSame('invalidProperties', $this->send(['kind' => 'reply', 'bodyHtml' => '<p>Hi</p>', 'attachments' => ['photo.jpg']])['type']);
    }

    /**
     * A reply being written becomes a note: its saved draft gone, its files kept for the note.
     */
    public function testAReplyBecomesANote()
    {
        $file = \App\Attachment::create('photo.jpg', 'image/jpeg', null, 'jpeg', null, false);
        $id = $this->createDraft(['kind' => 'reply', 'bodyHtml' => '<p>Shipping today.</p>', 'attachments' => [['id' => encrypt($file->id)]]])['created']['d']['id'];
        $this->assertSame((int) $id, $file->fresh()->thread_id);

        $this->assertSame([$id], $this->setDraft(['destroy' => [$id], 'keepAttachments' => true])['destroyed']);
        $this->assertNull(Thread::find($id), 'The reply draft is gone.');
        $this->assertNotNull($file->fresh(), 'Its file stays for the note.');

        $this->send(['kind' => 'note', 'bodyHtml' => '<p>Shipping today.</p>', 'attachments' => [['id' => encrypt($file->id)]]]);
        $note = $this->conversation->threads()->where('type', Thread::TYPE_NOTE)->first();
        $this->assertSame(['photo.jpg'], $note->attachments->pluck('file_name')->all());
        $this->assertSame(0, $this->conversation->threads()->where('state', Thread::STATE_DRAFT)->count());
    }

    /**
     * The customer's addresses to reply to: the conversation's first; the one chosen gets the reply.
     */
    public function testChoosingTheCustomersAddress()
    {
        $this->conversation->customer->addEmail('casey@work.example.org');

        $composer = $this->composer();
        $this->assertEqualsCanonicalizing([
            ['email' => 'casey@customer.example.org', 'name' => 'Casey Customer <casey@customer.example.org>'],
            ['email' => 'casey@work.example.org', 'name' => 'Casey Customer <casey@work.example.org>'],
        ], $composer['to']);
        $this->assertSame('casey@customer.example.org', $composer['toDefault']);

        $this->send(['kind' => 'reply', 'to' => 'casey@work.example.org', 'bodyHtml' => '<p>To work</p>']);
        $this->assertCount(1, $this->sentEmailsTo('casey@work.example.org'));
        $this->assertCount(0, $this->sentEmailsTo('casey@customer.example.org'));
    }

    /**
     * The assignee a reply leaves, as the mailbox says; the one chosen gets it.
     */
    public function testTheAssigneeAsTheMailboxSays()
    {
        $colleague = $this->createUser();
        $this->mailbox->users()->attach($colleague->id);
        $this->conversation->user_id = $colleague->id;
        $this->conversation->save();
        $assignee = function ($ticket_assignee) {
            $this->mailbox->ticket_assignee = $ticket_assignee;
            $this->mailbox->save();

            return $this->composer()['assigneeId'];
        };

        $this->assertNull($assignee(\App\Mailbox::TICKET_ASSIGNEE_ANYONE));
        $this->assertSame((string) $this->agent->id, $assignee(\App\Mailbox::TICKET_ASSIGNEE_REPLYING));
        $this->assertSame((string) $colleague->id, $assignee(\App\Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED));
        $this->assertSame((string) $colleague->id, $assignee(\App\Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT));

        $this->send(['kind' => 'reply', 'bodyHtml' => '<p>Mine now</p>', 'assigneeId' => (string) $this->agent->id]);
        $this->assertSame($this->agent->id, $this->conversation->fresh()->user_id);
    }
}
