<?php

namespace Tests\Feature;

use App\Ai\ConversationContext;
use App\Conversation;
use App\Customer;
use App\CustomerChannel;
use App\Nostr\CustomerKey;
use App\Nostr\EventBuilder;
use App\Nostr\GiftWrap;
use App\Nostr\IncomingMessageHandler;
use App\Nostr\Keys;
use App\Nostr\ListenerStatus;
use App\Nostr\NostrEvent;
use App\Nostr\NostrMailbox;
use App\Nostr\OutgoingMessageSender;
use App\SendLog;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Nostr as a channel, offline (relays on a closed port): the mailbox's
 * identity, receiving messages, customers' keys, sending replies and the
 * hooks modules use.
 */
class NostrTest extends FeatureTestCase
{
    use CallsJmap;

    const UNREACHABLE = 'ws://127.0.0.1:1';

    protected $admin;
    protected $agent;
    protected $mailbox;
    protected $customer_private;
    protected $customer_pubkey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['password' => \Hash::make('correct horse')]);
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        $this->customer_private = Keys::generatePrivateKey();
        $this->customer_pubkey = Keys::pubkeyFromPrivate($this->customer_private);
    }

    protected function settingsUrl()
    {
        return '/mailbox/'.$this->mailbox->id.'/settings/nostr';
    }

    /**
     * One of MailboxNostr's methods for the mailbox, as the administrator: its answer.
     */
    protected function nostr($method, array $arguments = [])
    {
        return $this->mailboxApi($this->admin, 'MailboxNostr/'.$method, ['mailboxId' => (string) $this->mailbox->id] + $arguments);
    }

    /**
     * Saves the channel's settings (MailboxNostr/set): null, or why not (its SetError).
     */
    protected function changeNostr(array $patch)
    {
        $result = $this->mailboxApi($this->admin, 'MailboxNostr/set', ['update' => [(string) $this->mailbox->id => $patch]]);

        return $result['notUpdated'][$this->mailbox->id] ?? null;
    }

    /**
     * The channel as its settings page has it (MailboxNostr/get's object).
     */
    protected function nostrPage()
    {
        return $this->mailboxesPage($this->actingAs($this->admin)->get($this->settingsUrl()))['channel']['list'][0];
    }

    /**
     * Generate the mailbox's key and turn Nostr on.
     */
    protected function setUpNostr(array $settings = [])
    {
        $this->nostr('generateKey');
        $this->assertNull($this->changeNostr(array_merge([
            'isEnabled' => true, 'inboxRelays' => [self::UNREACHABLE], 'announceRelays' => [self::UNREACHABLE], 'profileName' => 'Test Support', 'profileAbout' => '', 'nip05' => '',
        ], $settings)));

        return NostrMailbox::forMailbox($this->mailbox->id, false);
    }

    protected function receive(NostrMailbox $cfg, $content, array $tags = [], $kind = 14, $private = null)
    {
        $private = $private ?: $this->customer_private;
        [$wrap] = GiftWrap::wrap(['kind' => $kind, 'content' => $content, 'tags' => array_merge([['p', $cfg->pubkey]], $tags)], $private, $cfg->pubkey);

        return (new IncomingMessageHandler())->handleGiftWrap($cfg, $wrap, 'wss://relay.example.org');
    }

    // The mailbox's identity.

    public function testSettingsKeysAndAddress()
    {
        $this->assertSame([null, null, []], [$this->nostrPage()['identity'], $this->nostrPage()['nip05File'], $this->nostrPage()['retiredKeys']]);
        $this->actingAs($this->agent)->get($this->settingsUrl())->assertStatus(403);

        $cfg = $this->setUpNostr(['inboxRelays' => [self::UNREACHABLE, 'relay.example.org/'], 'nip05' => 'Support@Example.COM']);
        $this->assertTrue((bool) $cfg->enabled);
        $this->assertSame(Keys::pubkeyFromPrivate($cfg->getPrivateKey()), $cfg->pubkey);
        $this->assertStringNotContainsString($cfg->getPrivateKey(), $cfg->private_key);
        $this->assertSame([self::UNREACHABLE, 'wss://relay.example.org'], $cfg->getInboxRelays());
        $this->assertSame('support@example.com', $cfg->nip05);

        // Enabling needs relays.
        $this->assertSame(['inboxRelays'], $this->changeNostr(['isEnabled' => true, 'inboxRelays' => []])['properties']);

        $nostr = $this->nostrPage();
        $this->assertSame([$cfg->getNpub(), 'support@example.com', false], [$nostr['identity']['npub'], $nostr['identity']['address'], $nostr['identity']['isAddressServedHere']]);
        $this->assertSame('https://example.com/.well-known/nostr.json', $nostr['nip05File']['url']);
        $this->assertSame(['support' => $cfg->pubkey], json_decode($nostr['nip05File']['json'], true)['names']);
        $this->assertStringNotContainsString($cfg->getPrivateKey(), json_encode($nostr));

        // NIP-05.
        $json = $this->getJson('/.well-known/nostr.json?name=support')->assertStatus(200)->assertHeader('Access-Control-Allow-Origin', '*')->json();
        $this->assertSame($cfg->pubkey, $json['names']['support']);
        $this->assertSame([], $this->getJson('/.well-known/nostr.json?name=nobody')->json()['names']);
    }

    public function testKeysAreHardToLose()
    {
        $cfg = $this->setUpNostr();
        $first = $cfg->pubkey;
        $first_private = $cfg->getPrivateKey();

        $this->assertNotNull($this->nostr('generateKey')['error']);
        $this->nostr('replaceKey', ['password' => 'wrong', 'confirm' => 'REPLACE']);
        $this->nostr('replaceKey', ['password' => 'correct horse', 'confirm' => 'replace please']);
        $this->assertSame($first, NostrMailbox::forMailbox($this->mailbox->id, false)->pubkey);

        $this->assertNotNull($this->nostr('revealKey')['error']);
        $this->assertSame(['nsec' => $cfg->getNsec(), 'error' => null], $this->nostr('revealKey', ['password' => 'correct horse']));

        $this->assertNull($this->nostr('replaceKey', ['password' => 'correct horse', 'confirm' => ' replace '])['error']);
        $cfg = NostrMailbox::forMailbox($this->mailbox->id, false);
        $this->assertNotSame($first, $cfg->pubkey);
        $retired = $cfg->getRetiredKeys();
        $this->assertSame($first, $retired[0]->pubkey);
        $this->assertSame($first_private, $retired[0]->getPrivateKey());
        $this->assertSame([$cfg->pubkey, $first], $cfg->getAllPubkeys());

        // Messages to the retired key still arrive; deleting it needs the password and DELETE.
        $thread = $this->receive($cfg, 'To your old key', [['p', $first]]);
        $this->assertNotNull($thread);
        $this->nostr('deleteRetiredKey', ['keyId' => (string) $retired[0]->id, 'password' => 'correct horse', 'confirm' => 'nope']);
        $this->assertCount(1, $cfg->getRetiredKeys());
        $this->nostr('deleteRetiredKey', ['keyId' => (string) $retired[0]->id, 'password' => 'correct horse', 'confirm' => 'delete']);
        $this->assertCount(0, $cfg->getRetiredKeys());
    }

    public function testListenerStatusOnTheSettingsPage()
    {
        $this->setUpNostr();
        \Option::set('nostr.listener', null);
        $this->assertSame('never', $this->nostrPage()['listener']['state']);

        ListenerStatus::write(['pid' => 4242, 'host' => 'box', 'started_at' => time() - 100, 'lifetime' => 1200, 'ends_at' => time() + 1100, 'stopped_at' => null, 'stop_reason' => null,
            'connections' => [['mailbox_id' => $this->mailbox->id, 'url' => self::UNREACHABLE, 'state' => 'reconnecting', 'since' => null, 'caught_up' => false, 'authed' => false, 'events' => 0, 'last_event_at' => null, 'error' => 'Connection refused', 'retry_in' => 20]],]);
        $listener = $this->nostrPage()['listener'];
        $this->assertSame(['running', '4242', 'box'], [$listener['state'], $listener['pid'], $listener['host']]);
        $this->assertSame([self::UNREACHABLE, 'reconnecting', 'Connection refused', 20], [$listener['relays'][0]['url'], $listener['relays'][0]['state'], $listener['relays'][0]['error'], $listener['relays'][0]['retryIn']]);
        $this->assertStringContainsString('tallport:nostr-listen', $this->systemStatusText($this->admin));
    }

    // Customers' messages.

    public function testMessageStartsAConversationWithANewCustomer()
    {
        $cfg = $this->setUpNostr();

        $thread = $this->receive($cfg, "Hello, my VPN won't connect.\nhttps://example.com/help", [['subject', 'VPN problem']]);

        $conversation = $thread->conversation;
        $this->assertSame(90, (int) $conversation->channel);
        $this->assertSame('VPN problem', $conversation->subject);
        $this->assertStringContainsString('won&#039;t connect', $thread->body);
        $this->assertMatchesRegularExpression('#<a\s+href="https://example.com/help"#', $thread->body);
        $customer = $conversation->customer;
        $this->assertSame(Keys::shortNpub($this->customer_pubkey), $customer->first_name);
        $this->assertSame($customer->id, CustomerChannel::where('channel', 90)->where('channel_id', $this->customer_pubkey)->value('customer_id'));
        $this->assertStringContainsString('Nostr-Wrap-Id: ', $thread->fresh()->headers);

        $pane = $this->paneData($this->actingAs($this->agent)->get('/conversation/'.$conversation->id));
        $this->assertSame([90, Keys::shortNpub($this->customer_pubkey)], [$pane['conversation']['channel'], $pane['conversation']['customer']['name']]);
    }

    /**
     * The listener is a command, without the terminate handler that sends notifications.
     */
    public function testTheTeamIsNotified()
    {
        $cfg = $this->setUpNostr();
        \App\Subscription::create(['user_id' => $this->agent->id, 'medium' => \App\Subscription::MEDIUM_EMAIL, 'event' => \App\Subscription::EVENT_NEW_CONVERSATION]);

        $this->receive($cfg, 'Hello, my VPN won\'t connect.');

        $this->assertCount(1, $this->sentEmailsTo($this->agent->email));
    }

    public function testDuplicatesNextMessagesAndReopenWindow()
    {
        $cfg = $this->setUpNostr();
        $this->mailbox->setMetaParam('chat_reopen_days', 7, true);
        [$wrap, $rumor] = GiftWrap::wrap(['kind' => 14, 'content' => 'First', 'tags' => [['p', $cfg->pubkey]], 'created_at' => time() - 5], $this->customer_private, $cfg->pubkey);
        [$wrap2] = GiftWrap::wrap($rumor + ['kind' => 14], $this->customer_private, $cfg->pubkey);
        $handler = new IncomingMessageHandler();

        $thread = $handler->handleGiftWrap($cfg, $wrap, 'wss://a');
        $this->assertNull($handler->handleGiftWrap($cfg, $wrap, 'wss://b'));
        $conversation = $thread->conversation;

        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();
        $next = $this->receive($cfg, 'Still broken');
        $this->assertSame($conversation->id, $next->conversation_id);
        $this->assertSame(Conversation::STATUS_ACTIVE, (int) $conversation->fresh()->status);

        Conversation::where('id', $conversation->id)->update(['last_reply_at' => now()->subDays(8)]);
        $this->assertNotSame($conversation->id, $this->receive($cfg, 'Months later')->conversation_id);

        // Someone else's message and other kinds are left out.
        $other = Keys::pubkeyFromPrivate(Keys::generatePrivateKey());
        [$elsewhere] = GiftWrap::wrap(['kind' => 14, 'content' => 'x', 'tags' => [['p', $other]]], $this->customer_private, $other);
        $this->assertNull($handler->handleGiftWrap($cfg, $elsewhere, null));
        $this->assertNull($this->receive($cfg, 'x', [], 4));
    }

    public function testMessageSenderShowsBeforeTheDeviceHasAName()
    {
        $cfg = $this->setUpNostr();
        $thread = $this->receive($cfg, 'Hello');
        $sender = fn () => $this->paneMessage($this->actingAs($this->agent)->get('/conversation/'.$thread->conversation_id)->assertStatus(200), $thread->id)['nostrSender'];

        // Empty until a module names the device, which fills it in on the open page.
        $this->assertSame(['pubkey' => $this->customer_pubkey, 'label' => '', 'source' => ''], $sender());

        \Eventy::addFilter('nostr.message_source', fn () => 'Windows · 12VPX Neo 26.11.5');
        $this->assertSame('Windows · 12VPX Neo 26.11.5', $sender()['source']);
    }

    public function testTheAiKnowsWhichAppEachMessageWasSentFrom()
    {
        $cfg = $this->setUpNostr();
        $first = $this->receive($cfg, 'It does not connect', [['client', 'Example App 2.1']]);
        $this->receive($cfg, 'Still nothing');
        $sent_from = fn () => array_column(ConversationContext::history($first->conversation)['messages'], 'sent_from', 'body');

        // Nothing until a module says where messages come from; then each message's own.
        $this->assertSame([], $sent_from());
        \Eventy::addFilter('nostr.message_source', function ($source, $thread) {
            $tag = collect(json_decode((string) $thread->getHeader('Nostr-Tags'), true))->firstWhere(0, 'client');

            return $tag ? 'Android 15 · '.$tag[1] : '';
        }, 20, 2);
        $this->assertSame(['It does not connect' => 'Android 15 · Example App 2.1'], $sent_from());
    }

    public function testCustomersKeysAndMerging()
    {
        $cfg = $this->setUpNostr();
        $customer = $this->receive($cfg, 'Hello')->conversation->customer;
        $second = Keys::generatePrivateKey();
        CustomerKey::link($customer, Keys::pubkeyFromPrivate($second), CustomerKey::SOURCE_MANUAL, 'Android app');
        $this->assertSame($customer->id, $this->receive($cfg, 'From my phone', [], 14, $second)->conversation->customer_id);

        $this->actingAs($this->agent)->get('/customers/'.$customer->id.'/nostr')->assertStatus(200);
        $keys = $this->result('NostrKey/get', ['ids' => $this->result('NostrKey/query', ['filter' => ['customerId' => (string) $customer->id]])['ids']])['list'];
        $this->assertContains('Android app', array_column($keys, 'label'));

        // The customer panel lists devices by name (the unnamed first key isn't), not keys' addresses.
        $devices = $this->result('Customer/get', ['ids' => [(string) $customer->id], 'properties' => ['nostrDevices']])['list'][0]['nostrDevices'];
        $this->assertSame([['pubkey' => Keys::pubkeyFromPrivate($second), 'label' => 'Android app']], $devices);

        $new = Keys::pubkeyFromPrivate(Keys::generatePrivateKey());
        $this->result('NostrKey/set', ['create' => ['k' => ['customerId' => (string) $customer->id, 'pubkey' => Keys::npub($new), 'label' => 'Laptop']]]);
        $this->assertSame('Laptop', CustomerKey::byPubkey($new)->label);
        $this->result('NostrKey/set', ['destroy' => [(string) CustomerKey::byPubkey($new)->id]]);
        $this->assertNull(CustomerKey::byPubkey($new));

        $duplicate = Customer::createWithoutEmail(['first_name' => 'Dup']);
        $duplicate_key = Keys::pubkeyFromPrivate(Keys::generatePrivateKey());
        CustomerKey::link($duplicate, $duplicate_key, 'auto');
        $customer->fresh()->mergeWith($duplicate);
        $this->assertSame($customer->id, CustomerKey::byPubkey($duplicate_key)->customer_id);
        $this->assertSame(1, CustomerChannel::where('customer_id', $customer->id)->where('channel', 90)->count());
    }

    /**
     * A customer's devices (keys) each have their own chats: a message from one never goes in
     * another's, and a reply goes to the device the chat is with, nobody else.
     */
    public function testEachDeviceHasItsOwnChat()
    {
        $cfg = $this->setUpNostr();
        $tv = $this->receive($cfg, 'Hello from the TV')->conversation;
        $mac_private = Keys::generatePrivateKey();
        CustomerKey::link($tv->customer, Keys::pubkeyFromPrivate($mac_private), CustomerKey::SOURCE_API);

        $mac = $this->receive($cfg, 'Hello from the Mac', [], 14, $mac_private)->conversation;
        $this->assertNotSame($tv->id, $mac->id, 'Its own chat.');
        $this->assertSame($tv->customer_id, $mac->customer_id, 'The same customer.');
        $this->assertSame($tv->id, $this->receive($cfg, 'The TV again')->conversation->id);
        $this->assertSame($mac->id, $this->receive($cfg, 'The Mac again', [], 14, $mac_private)->conversation->id);

        // A chat both wrote in (before chats were per device), the Mac last: to the TV, whose chat it is.
        NostrEvent::where('conversation_id', $mac->id)->update(['conversation_id' => $tv->id]);
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $tv->id, 'body' => '<p>On it.</p>']);
        $reply = NostrEvent::where('direction', NostrEvent::DIRECTION_OUT)->where('conversation_id', $tv->id)->orderBy('id', 'desc')->first();
        $this->assertSame($this->customer_pubkey, $reply->pubkey);
    }

    /**
     * The website knows a customer without an email address here by their key, so the AI
     * can look them up (App\Ai\CustomerContext).
     */
    public function testTheAiLooksTheCustomerUpByTheirKey()
    {
        $thread = $this->receive($this->setUpNostr(), 'Hello');
        \Option::set('aiassistant.customer_context_url', [$this->mailbox->id => 'https://crm.example.org/context']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['plan' => 'Pro'])]);

        $context = \App\Ai\CustomerContext::forConversation($thread->conversation);

        $this->assertSame('available', $context['status']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['conversation']['nostr_pubkey'] == $this->customer_pubkey && !isset($request['ticket']) && $request['emails'] == []);
    }

    public function testEmailAutoReplyIsNotSentToNostrCustomers()
    {
        $cfg = $this->setUpNostr();
        $this->mailbox->auto_reply_enabled = true;
        $this->mailbox->auto_reply_subject = 'Thanks';
        $this->mailbox->auto_reply_message = 'We got it';
        $this->mailbox->save();
        $customer = $this->receive($cfg, 'Hello')->conversation->customer;
        $customer->addEmail('nostr-customer@example.org', true);
        Conversation::where('customer_id', $customer->id)->update(['last_reply_at' => now()->subDays(40)]);

        $this->receive($cfg, 'Hello again');

        $this->assertCount(0, $this->sentEmailsTo('nostr-customer@example.org'));
    }

    // Replies.

    public function testReplyCanBeUndoneAndFailureIsShown()
    {
        $cfg = $this->setUpNostr();
        $conversation = $this->receive($cfg, 'Hello')->conversation;
        $conversation->setStatus(Conversation::STATUS_CLOSED);
        $conversation->save();

        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id,
            'body' => '<p>We are <b>on it</b>.</p>', 'status' => Conversation::STATUS_CLOSED,
        ]);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        // Undo, as on every channel (the queue runs the delayed send at once here).
        $this->assertSame($reply->id, session('flash_undo_floating')['thread_id']);
        $this->assertSame(SendLog::STATUS_SEND_ERROR, (int) $reply->send_status);
        $this->assertStringContainsString('relay', $reply->getSendStatusData()['msg']);
        $this->assertSame(Conversation::STATUS_ACTIVE, (int) $conversation->fresh()->status);
        $this->assertStringContainsString('Nostr-Relays: ', (string) $reply->headers);
        // Outgoing Nostr: the try, with what each relay said.
        $event = NostrEvent::where('direction', NostrEvent::DIRECTION_OUT)->sole();
        $this->assertSame([NostrEvent::STATUS_FAILED, $reply->id, $conversation->id, $this->customer_pubkey], [$event->status, $event->thread_id, $event->conversation_id, $event->pubkey]);
        $this->assertArrayHasKey(self::UNREACHABLE, $event->getRelays());
        $this->assertFalse($event->getRelays()[self::UNREACHABLE]['ok']);

        // Not once Undo is over.
        $this->travel(Conversation::UNDO_TIMOUT + 1)->seconds();
        \Session::start();
        $this->undoSend($this->agent, $reply);
        $this->assertSame(Thread::STATE_PUBLISHED, (int) $reply->fresh()->state);

        // Retry queues it again.
        $this->assertSame('success', \App\Misc\ConversationActions::retrySend($reply->fresh(), $this->agent)['status']);
    }

    public function testRepliesWithFilesNeedAModule()
    {
        $cfg = $this->setUpNostr();
        $conversation = $this->receive($cfg, 'Hello')->conversation;
        $reply = Thread::createExtended(['type' => Thread::TYPE_MESSAGE, 'body' => '<p>See file</p>', 'created_by_user_id' => $this->agent->id], $conversation, $conversation->customer);
        \App\Attachment::create('steps.pdf', 'application/pdf', null, 'PDF', null, false, $reply->id);
        $reply = $reply->fresh();

        (new OutgoingMessageSender())->sendThread($conversation, $reply);
        $this->assertStringContainsString("Files can't be sent over Nostr", $reply->fresh()->getSendStatusData()['msg']);
        // Nothing went to a relay; Outgoing Nostr shows the try all the same.
        $event = NostrEvent::where('direction', NostrEvent::DIRECTION_OUT)->orderBy('id', 'desc')->first();
        $this->assertSame([NostrEvent::STATUS_FAILED, $reply->id, $this->mailbox->id, $this->customer_pubkey, []], [$event->status, $event->thread_id, $event->mailbox_id, $event->pubkey, $event->getRelays()]);
        $this->assertStringContainsString("Files can't be sent over Nostr", $event->error);

        // A module that carries files in tags.
        \Eventy::addFilter('nostr.reply_attachment_tags', function ($tags, $thread) {
            return [['app_file', 'steps.pdf']];
        }, 10, 2);
        \Eventy::addFilter('nostr.rumor_tags', function ($tags, $options) {
            $tags[] = ['support_agent', 'Agent'];

            return $tags;
        }, 10, 2);
        \Eventy::addFilter('nostr.header_tags', function ($tags) {
            return array_values(array_filter($tags, function ($tag) {
                return $tag[0] != 'app_file';
            }));
        });
        $result = (new OutgoingMessageSender())->sendText($cfg, $this->customer_pubkey, 'Hi', ['attachments' => [['app_file', 'steps.pdf']], 'thread_id' => $reply->id]);
        $this->assertContains(['support_agent', 'Agent'], $result['rumor']['tags']);
        $this->assertContains(['app_file', 'steps.pdf'], $result['rumor']['tags']);
        $this->assertNotContains(['app_file', 'steps.pdf'], IncomingMessageHandler::headerTags($result['rumor']['tags']));
    }

    public function testModulesReadIncomingTags()
    {
        $cfg = $this->setUpNostr();
        \Eventy::addFilter('nostr.incoming_message', function ($message, $rumor) {
            if (EventBuilder::firstTag($rumor, 'app_log')) {
                $message['text'] = 'Sent logs.';
                $message['app_text'] = true;
                $message['attachments'][] = ['file_name' => 'log.txt', 'data' => base64_encode(EventBuilder::firstTag($rumor, 'app_log'))];
            }

            return $message;
        }, 10, 2);

        $thread = $this->receive($cfg, '', [['app_log', 'LOG LINES']]);

        $this->assertSame('Sent logs.', $thread->body);
        $this->assertSame('LOG LINES', $thread->attachments()->first()->getFileContents());
        $this->assertTrue((bool) $thread->getMeta('app_text'), 'The app wrote it: not the customer\'s language.');
        $this->assertNull($this->receive($cfg, 'Hello')->getMeta('app_text'));
    }

    public function testAutoReplyLineItem()
    {
        $cfg = $this->setUpNostr();
        $conversation = $this->receive($cfg, 'Hello')->conversation;

        // Not delivered (no relay): no line item.
        $this->assertSame(0, $conversation->threads()->where('type', Thread::TYPE_LINEITEM)->count());

        $line = new Thread();
        $line->conversation_id = $conversation->id;
        $line->type = Thread::TYPE_LINEITEM;
        $line->action_type = Thread::ACTION_TYPE_NOSTR_AUTO_REPLY;
        $line->body = 'Thanks, we will get back to you.';
        $line->state = Thread::STATE_PUBLISHED;
        $line->source_via = Thread::PERSON_USER;
        $line->source_type = Thread::SOURCE_TYPE_WEB;
        $line->save();
        $this->assertSame('System sent the Nostr auto reply: "Thanks, we will get back to you."', html_entity_decode($line->getActionText('', true)));

        // Kept as plain text before: HTML (AutoRepliesAsHtml), the same line; once.
        $line->body = "Thanks & bye,\nthe team";
        $line->save();
        require_once database_path('migrations/2026_12_03_010101_auto_replies_as_html.php');
        (new \AutoRepliesAsHtml())->up();
        (new \AutoRepliesAsHtml())->up();
        $this->assertSame("<p>Thanks &amp; bye,<br>the team</p>", $line->fresh()->body);
        $this->assertSame('System sent the Nostr auto reply: "Thanks & bye, the team"', html_entity_decode($line->fresh()->getActionText('', true)));
        $this->assertSame("Thanks & bye,\nthe team", \App\Misc\ChatDelivery::plainText($line->fresh()));
    }

    // Settings and commands.

    public function testNewMailboxStartsWithTheDefaultRelays()
    {
        $cfg = NostrMailbox::forMailbox(999999);
        $this->assertSame(config('nostr.default_inbox_relays'), $cfg->getInboxRelays());
        $this->assertSame(config('nostr.default_announce_relays'), $cfg->getAnnounceRelays());

        // Relays are set per mailbox only.
        $this->actingAs($this->admin)->get('/app-settings/nostr')->assertStatus(404);
    }

    public function testCommands()
    {
        $this->setUpNostr();

        $this->artisan('tallport:nostr-announce')->assertExitCode(0);
        // Only the mailbox's (unreachable) relays, not the public ones it also asks.
        config(['nostr.diagnose_relays' => []]);
        $this->artisan('tallport:nostr-diagnose')->assertExitCode(0)->expectsOutputToContain('failed');
        $this->artisan('tallport:nostr-listen', ['--once' => true])->assertExitCode(0);
    }
}
