<?php

namespace Tests\Feature;

use App\Conversation;
use App\Jobs\SendNotificationToUsers;
use App\Mailbox;
use App\SendLog;
use App\Thread;
use App\WebChat\WebChat;
use Tests\FeatureTestCase;

/**
 * Email is a channel a mailbox may not have (Mailbox::hasEmail()): one without an address runs on
 * its other channels, and nothing that needs an address happens for it.
 */
class MailboxWithoutEmailTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser(['first_name' => 'Alex']);
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    /**
     * New Mailbox asks for a name only; the mailbox has no email until an address is added on its
     * Email page (and none again when it's cleared), and Email's other tabs come with one.
     */
    public function testANameIsEnoughAndEmailIsSetUpOnItsPage()
    {
        $created = $this->mailboxApi($this->admin, 'Mailbox/set', ['create' => ['a' => ['name' => 'Chats'], 'b' => ['name' => 'More Chats']]])['created'];
        $this->assertSame(['chats', 'more-chats'], [$created['a']['slug'], $created['b']['slug']]);
        $mailbox = Mailbox::where('slug', 'chats')->firstOrFail();
        $this->assertNull($mailbox->email);
        $this->assertFalse($mailbox->hasEmail() || $mailbox->isInActive() || $mailbox->isOutActive());
        $this->assertSame([], $mailbox->getEmails());

        // Its settings: Email not set up (a choice, not a problem), its page only the address.
        $email = collect($this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.general', ['id' => 'chats'])))['settings']['pages'])->firstWhere('label', 'Email');
        $this->assertSame(['channels', 'Not set up', false], [$email['group'], $email['value'], $email['problem']]);
        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => 'chats']))->assertOk());
        $this->assertSame('Without one, this mailbox doesn’t send or receive email.', $this->words('mailboxes')['email_address_help']);
        $this->assertSame([null, ['address']], [$data['email']['email'], array_column($data['email']['tabs'], 'id')]);
        $this->assertNull($data['email']['automaticMessages'], 'No email, no automatic messages by email.');
        foreach (['mailboxes.connection', 'mailboxes.connection.incoming'] as $tab) {
            $this->actingAs($this->admin)->get(route($tab, ['id' => 'chats']))->assertRedirect(route('mailboxes.email', ['id' => 'chats']));
        }
        // Its auto reply is for all its channels: without email, no subjects (and as yet no channels).
        $auto_reply = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.auto_reply', ['id' => 'chats'])))['messages']['list'][0]['autoReply'];
        $this->assertSame([false, []], [$auto_reply['hasSubject'], $auto_reply['channels']]);
        $list = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes')), 'app-mailboxes-data');
        $this->assertSame('', collect($list['mailboxes']['list'])->firstWhere('slug', 'chats')['email']);
        $this->assertSame('No email address', $this->words('mailboxes')['no_email']);

        // An address: email, with its tabs; cleared: none again.
        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['email' => 'chats@example.org']));
        $this->assertTrue($mailbox->fresh()->hasEmail());
        $tabs = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => 'chats'])))['email']['tabs'];
        $this->assertSame(['Address', 'Sending Emails', 'Fetching Emails'], array_column($tabs, 'label'));
        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['email' => '']));
        $this->assertNull($mailbox->fresh()->email);
    }

    /**
     * Its agents' notifications still go out, from the app's own address and settings; a reply by
     * email (a conversation from before the address went) isn't sent, and says why; no auto reply;
     * New Conversation is a phone one.
     */
    public function testNothingThatNeedsAnAddress()
    {
        $mailbox = $this->createMailbox([$this->agent], ['name' => 'Shop']);
        $mailbox->auto_reply_enabled = true;
        $mailbox->auto_reply_subject = 'Thanks';
        $mailbox->auto_reply_message = '<p>We got it.</p>';
        $mailbox->save();
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => 'Order']));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->firstOrFail();
        $mailbox->email = null;
        $mailbox->save();
        \Option::set('mail_from', 'tallport@help.example.org');

        (new SendNotificationToUsers(collect([$this->agent]), $conversation, $conversation->getThreads()))->withFakeQueueInteractions()->handle();
        $notification = $this->sentEmailsTo($this->agent->email)[0];
        $this->assertSame(['tallport@help.example.org'], array_keys($notification->getFrom()));
        $this->assertStringEndsWith('@help.example.org>', $notification->getHeaders()->get('Message-ID')->getFieldBody());

        $sent = count($this->sentEmails());
        $this->sendReply($this->agent, ['mailbox_id' => $mailbox->id, 'conversation_id' => $conversation->id, 'body' => 'On its way.']);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->latest('id')->firstOrFail();
        $this->assertEquals(SendLog::STATUS_SEND_ERROR, $reply->send_status);
        $this->assertSame('This mailbox has no email address.', $reply->getSendStatusData()['msg'] ?? null);
        $this->assertCount($sent, $this->sentEmails());

        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'dana@customer.example.org', 'to' => 'elsewhere@example.org', 'subject' => 'Hello']));
        $this->assertSame([], $this->sentEmailsTo('dana@customer.example.org'));

        // A new one is a phone conversation (public/js/app/new.js): the mailbox has no address.
        $data = $this->newData($this->actingAs($this->agent)->get(route('conversations.create', ['mailbox_id' => $mailbox->id]))->assertOk());
        $this->assertSame('', collect($data['mailboxes'])->firstWhere('id', (string) $mailbox->id)['email']);
    }

    /**
     * Its website chat doesn't offer replies by email, nor sends them.
     */
    public function testTheWebsiteChatWithoutRepliesByEmail()
    {
        $mailbox = $this->createMailbox([$this->agent], ['name' => 'Forma', 'email' => '']);
        WebChat::saveSettings($mailbox, ['enabled' => true, 'widget' => 'forma', 'origins' => ['https://www.forma.example']]);

        // (The window's config, as @js writes it.)
        $this->get('/t/w?widget=forma')->assertOk()->assertSee('\u0022emailReplies\u0022:false', false);
        $token = $this->postJson('/t/v?widget=forma')->json('token');
        $this->post('/t/e?widget=forma', ['email' => 'casey@customer.example.org'], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->assertNotFound();
    }
}
