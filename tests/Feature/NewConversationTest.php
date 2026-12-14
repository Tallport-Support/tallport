<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A new conversation (public/js/app/new.js, through the API: Composer/get, Message/set and
 * Message/send with kind new): emails, phone conversations and their drafts.
 */
class NewConversationTest extends FeatureTestCase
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

    /**
     * What the composer writes for an email (the properties given replace these).
     */
    protected function email(array $properties = [])
    {
        return array_merge([
            'kind'      => 'new',
            'mailboxId' => (string) $this->mailbox->id,
            'type'      => 'email',
            'to'        => ['casey@customer.example.org'],
            'subject'   => 'Your order',
            'bodyHtml'  => '<p>It ships today.</p>',
        ], $properties);
    }

    protected function send(array $message, $user = null)
    {
        return $this->result('Message/send', ['send' => ['m' => $message + [
            'submissionKey' => (string) \Illuminate\Support\Str::uuid(),
            'status'        => Conversation::STATUS_ACTIVE,
        ]]], $user);
    }

    protected function saveNew(array $message, $id = null)
    {
        return $this->result('Message/set', $id ? ['update' => [$id => $message]] : ['create' => ['d' => $message]]);
    }

    public function testSendsAnEmail()
    {
        $page = $this->newData($this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id.'/new-ticket')->assertOk()->assertSee('data-app-routes="app"', false));
        $this->assertSame('new-'.$this->mailbox->id, $page['composer']['id']);
        $this->assertNull($page['composer']['draft']);
        $this->assertNull($page['composer']['formats']);
        $this->assertSame([], $page['composer']['history']);

        $empty = $this->send($this->email(['bodyHtml' => '<p></p>']));
        $this->assertSame('Please enter a message', $empty['notSent']['m']['description']);

        $sent = $this->send($this->email())['sent']['m'];
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->assertSame((string) $conversation->id, $sent['conversationId']);
        $this->assertSame((string) $conversation->threads()->first()->id, $sent['id']);
        $this->assertNotEmpty($sent['nextUrl']);
        $this->assertSame('Your order', $conversation->subject);
        $this->assertSame(Conversation::STATE_PUBLISHED, $conversation->state);
        $this->assertCount(1, $this->sentEmailsTo('casey@customer.example.org'));

        // Markdown is made HTML with every format.
        $this->send($this->email(['bodyHtml' => null, 'bodyMarkdown' => "# Shipped\n\n**Today**", 'to' => ['pat@customer.example.org']]));
        $thread = Thread::where('body_markdown', "# Shipped\n\n**Today**")->first();
        $this->assertStringContainsString('<strong>Today</strong>', $thread->body);
    }

    public function testDraftGetsANumberAndCanBeDiscarded()
    {
        $made = $this->saveNew($this->email(['subject' => 'Draft order', 'bodyHtml' => '<p>Draft</p>']))['created']['d'];
        $conversation = Conversation::find($made['conversationId']);
        $this->assertSame(Conversation::STATE_DRAFT, $conversation->state);
        $this->assertSame($conversation->number, $made['number']);
        $this->assertCount(0, $this->sentEmailsTo('casey@customer.example.org'));

        // Saved again: the same draft.
        $this->saveNew(['bodyHtml' => '<p>Draft, longer</p>', 'to' => ['casey@customer.example.org'], 'subject' => 'Draft order'], $made['id']);
        $this->assertSame(1, Conversation::where('mailbox_id', $this->mailbox->id)->count());

        // Opened again: its own page, the draft as written (the server's: not drawn in place of another).
        $page = $this->newData($this->actingAs($this->agent)->get(route('conversations.view', ['id' => $conversation->id]))->assertOk()->assertViewIs('conversations.create')
            ->assertSee('data-app-new', false)->assertDontSee('data-app-routes', false));
        $draft = $page['composer']['draft'];
        $this->assertSame((string) $conversation->id, $page['composer']['id']);
        $this->assertSame([$made['id'], 'email', 'Draft order', ['casey@customer.example.org'], '<p>Draft, longer</p>', null],
            [$draft['id'], $draft['type'], $draft['subject'], $draft['to'], $draft['body'], $draft['author']]);

        $this->assertSame([$made['id']], $this->result('Message/set', ['destroy' => [$made['id']]])['destroyed']);
        $this->assertNull(Conversation::find($conversation->id));
        $this->assertNull(session('flash_success_floating'));
    }

    /**
     * Sent from its draft: the draft's conversation, sent.
     */
    public function testSentFromItsDraft()
    {
        $made = $this->saveNew($this->email(['bodyHtml' => '<p>Draft</p>']))['created']['d'];

        $sent = $this->send($this->email(['conversationId' => $made['conversationId'], 'draftId' => $made['id']]))['sent']['m'];
        $this->assertSame($made['conversationId'], $sent['conversationId']);
        $this->assertSame(Conversation::STATE_PUBLISHED, Conversation::find($made['conversationId'])->state);
        $this->assertSame(1, Conversation::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertCount(1, $this->sentEmailsTo('casey@customer.example.org'));

        // Sent already: not again.
        $again = $this->send($this->email(['conversationId' => $made['conversationId'], 'draftId' => $made['id']]));
        $this->assertSame('forbidden', $again['notSent']['m']['type']);
    }

    public function testPhoneConversationWithANewCustomer()
    {
        $existing = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin', 'last_name' => 'Buyer']);
        $this->assertSame([(string) $existing->id], $this->result('Customer/query', ['filter' => ['text' => 'Robin']])['ids']);
        $this->assertSame([(string) $existing->id], $this->result('Customer/query', ['filter' => ['text' => 'buyer robin']])['ids'], 'Every word, anywhere.');
        $this->assertSame('unsupportedFilter', $this->failure('Customer/query', ['filter' => ['name' => 'Robin']]));

        $phone = ['type' => 'phone', 'to' => null, 'name' => 'Kim Caller', 'phone' => '+31 20 555 0199', 'subject' => 'Called about a refund', 'bodyHtml' => '<p>Wants a refund.</p>'];
        $this->assertSame('The name field is required.', $this->send($this->email(['name' => ''] + $phone))['notSent']['m']['description']);
        $this->send($this->email($phone));

        $customer = Customer::where('first_name', 'Kim')->where('last_name', 'Caller')->first();
        $this->assertNotNull($customer);
        $conversation = Conversation::where('customer_id', $customer->id)->first();
        $this->assertSame(Conversation::TYPE_PHONE, $conversation->type);
        $this->assertSame(Thread::TYPE_NOTE, $conversation->threads()->first()->type);
        $this->assertCount(0, $this->sentEmails());

        // A customer chosen: theirs, their email added.
        $this->send($this->email(['customerId' => (string) $existing->id, 'name' => 'Robin Buyer', 'phone' => '', 'email' => 'robin@buyer.example.org'] + $phone));
        $this->assertSame(1, Conversation::where('customer_id', $existing->id)->count());
        $this->assertContains('robin@buyer.example.org', $existing->fresh()->emails->pluck('email')->all());
    }

    /**
     * A phone draft: noted down, continued with its customer.
     */
    public function testPhoneDraft()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin', 'last_name' => 'Buyer']);
        $customer->setPhones([['value' => '+31 20 555 0100', 'type' => Customer::PHONE_TYPE_WORK]]);
        $customer->save();

        $made = $this->saveNew($this->email(['type' => 'phone', 'to' => null, 'customerId' => (string) $customer->id, 'name' => 'Robin Buyer', 'email' => 'robin@customer.example.org', 'bodyHtml' => '<p>Called</p>']))['created']['d'];
        $draft = $this->result('Composer/get', ['ids' => [$made['conversationId']]])['list'][0]['draft'];
        $this->assertSame(['phone', (string) $customer->id, 'Robin Buyer', '+31 20 555 0100', 'robin@customer.example.org', []],
            [$draft['type'], $draft['customerId'], $draft['name'], $draft['phone'], $draft['email'], $draft['to']]);

        $this->saveNew(['type' => 'phone', 'customerId' => (string) $customer->id, 'name' => 'Robin Buyer', 'bodyHtml' => '<p>Called twice</p>'], $made['id']);
        $this->assertSame('<p>Called twice</p>', Thread::find($made['id'])->body);
        $this->result('Message/set', ['destroy' => [$made['id']]]);
        $this->assertNull(Conversation::find($made['conversationId']));
    }

    /**
     * From a forwarded message (Create a New Conversation from it): sent with the status chosen.
     */
    public function testSentClosed()
    {
        $this->send($this->email(['to' => ['pat@partner.example.org'], 'subject' => 'Re: Partnership']) + ['status' => Conversation::STATUS_CLOSED]);

        $sent = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->assertSame(Conversation::STATUS_CLOSED, $sent->status);
        $this->assertCount(1, $this->sentEmailsTo('pat@partner.example.org'));
    }

    public function testFilesAndSavedReplies()
    {
        $photo = \App\Attachment::create('photo.jpg', 'image/jpeg', null, 'jpeg', null, false);
        $manual = \App\Attachment::create('manual.pdf', 'application/pdf', null, '%PDF-1.4', null, false);

        $this->send($this->email(['subject' => 'Manual', 'savedReplyId' => '3', 'attachments' => [
            ['id' => encrypt($photo->id), 'embed' => false], ['id' => encrypt($manual->id), 'embed' => false],
        ]]));
        $thread = Conversation::where('mailbox_id', $this->mailbox->id)->first()->threads()->first();
        $this->assertEqualsCanonicalizing(['photo.jpg', 'manual.pdf'], $thread->attachments->pluck('file_name')->all());
        $this->assertSame(3, (int) $thread->saved_reply_id);
    }

    /**
     * Several recipients: one conversation, or one each.
     */
    public function testSeveralRecipients()
    {
        $this->send($this->email(['to' => ['casey@customer.example.org', 'pat@customer.example.org'], 'multipleConversations' => true]));
        $this->assertSame(2, Conversation::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertSame('invalidProperties', $this->send($this->email(['multipleConversations' => 'yes']))['notSent']['m']['type']);
    }

    /**
     * Nothing to send to, no subject, someone else's message: it says why, and nothing is saved.
     */
    public function testErrors()
    {
        $this->assertSame('Incorrect recipients', $this->send($this->email(['to' => ['not an address']]))['notSent']['m']['description']);
        $this->assertSame('Incorrect recipients', $this->send($this->email(['to' => []]))['notSent']['m']['description']);
        $this->assertSame(['subject'], $this->send($this->email(['subject' => ' ']))['notSent']['m']['properties']);
        $this->assertSame(['color'], $this->saveNew($this->email(['color' => 'red']))['notCreated']['d']['properties']);
        $this->assertSame(['type'], $this->saveNew($this->email(['type' => 'fax']))['notCreated']['d']['properties']);
        $this->assertSame(['customerId'], $this->saveNew($this->email(['customerId' => 5]))['notCreated']['d']['properties']);

        // Someone else's message.
        $other = $this->createMailbox();
        $this->receiveEmail($other, $this->makeEmail(['from' => 'pat@customer.example.org', 'to' => $other->email]));
        $other_thread = Thread::whereHas('conversation', fn ($query) => $query->where('mailbox_id', $other->id))->first();
        $this->assertSame('notFound', $this->saveNew($this->email(), (string) $other_thread->id)['notUpdated'][$other_thread->id]['type']);
        $this->assertSame('notFound', $this->result('Message/set', ['destroy' => [(string) $other_thread->id]])['notDestroyed'][$other_thread->id]['type']);
        $this->assertSame('notFound', $this->send($this->email(['conversationId' => (string) $other_thread->conversation_id]))['notSent']['m']['type']);
        $this->assertNotNull(Thread::find($other_thread->id));
        $this->assertSame(0, Conversation::where('mailbox_id', $this->mailbox->id)->count());
    }

    /**
     * The mailboxes the user works in, by name and address; writing in another moves a draft
     * already saved (no line in its history), one without email makes it a phone conversation, and
     * New Conversation starts there next time.
     */
    public function testChoosingTheMailbox()
    {
        $chats = $this->createMailbox([$this->agent], ['name' => 'Chats', 'email' => '']);
        $elsewhere = $this->createMailbox([], ['name' => 'Elsewhere']);
        // (The user's mailboxes are cached for the request: one app serves this test's requests.)
        \Cache::store('array')->flush();
        $this->agent = $this->agent->fresh();
        $page = $this->newData($this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id.'/new-ticket'));
        $this->assertEqualsCanonicalizing([[(string) $this->mailbox->id, $this->mailbox->email], [(string) $chats->id, '']],
            array_map(fn ($mailbox) => [$mailbox['id'], $mailbox['email']], $page['mailboxes']));
        $this->assertSame(['new-'.$elsewhere->id], $this->result('Composer/get', ['ids' => ['new-'.$elsewhere->id]])['notFound']);
        $this->assertSame((string) $chats->id, $this->result('Composer/get', ['ids' => ['new-'.$chats->id]])['list'][0]['mailboxId']);

        $made = $this->saveNew($this->email(['bodyHtml' => '<p>Draft</p>']))['created']['d'];
        $this->assertSame(['mailboxId'], $this->saveNew($this->email(['mailboxId' => (string) $elsewhere->id]), $made['id'])['notUpdated'][$made['id']]['properties']);
        $this->saveNew($this->email(['mailboxId' => (string) $chats->id, 'bodyHtml' => '<p>Draft</p>']), $made['id']);
        $draft = Conversation::find($made['conversationId']);
        $this->assertSame($chats->id, (int) $draft->mailbox_id);
        $this->assertSame(Conversation::TYPE_PHONE, (int) $draft->type);
        $this->assertSame(\App\Folder::TYPE_DRAFTS, (int) $draft->folder->type);
        $this->assertSame((int) $chats->id, (int) $draft->folder->mailbox_id);
        $this->assertSame(0, $draft->threads()->where('type', Thread::TYPE_LINEITEM)->count());
        $this->assertSame((int) $chats->id, \App\Misc\Sidebar::newConversationMailboxId($this->agent));
    }

    /**
     * Its composer: the mailbox's addresses (none to choose with one), the assignee as the mailbox
     * says, and the customer of an address.
     */
    public function testComposer()
    {
        $this->mailbox->ticket_assignee = \App\Mailbox::TICKET_ASSIGNEE_ANYONE;
        $this->mailbox->save();
        $composer = $this->result('Composer/get', ['ids' => ['new-'.$this->mailbox->id]])['list'][0];
        $this->assertSame([], $composer['from']);
        $this->assertNull($composer['assigneeId']);

        $this->mailbox->aliases = 'sales@example.org';
        $this->mailbox->aliases_reply = true;
        $this->mailbox->ticket_assignee = \App\Mailbox::TICKET_ASSIGNEE_REPLYING;
        $this->mailbox->save();
        $composer = $this->result('Composer/get', ['ids' => ['new-'.$this->mailbox->id]])['list'][0];
        $this->assertSame(['', 'sales@example.org'], array_column($composer['from'], 'email'));
        $this->assertSame((string) $this->agent->id, $composer['assigneeId']);

        $customer = $this->createCustomer('robin@customer.example.org');
        $addresses = $this->result('Address/get', ['ids' => ['robin@customer.example.org', 'nobody@customer.example.org']])['list'];
        $this->assertSame([(string) $customer->id, null], array_column($addresses, 'customerId'));
    }

    public function testOnlyForThoseWhoSeeTheMailbox()
    {
        $other = $this->createUser();
        $this->actingAs($other)->get('/mailbox/'.$this->mailbox->id.'/new-ticket')->assertForbidden();
        $this->assertSame(['new-'.$this->mailbox->id], $this->result('Composer/get', ['ids' => ['new-'.$this->mailbox->id]], $other)['notFound']);
        $refused = $this->result('Message/set', ['create' => ['d' => $this->email()]], $other)['notCreated']['d'];
        $this->assertSame(['mailboxId'], $refused['properties']);
    }
}
