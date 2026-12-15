<?php

namespace Tests\Feature;

use App\Conversation;
use App\ConversationRead;
use App\Inbox\Changes;
use App\Inbox\Sync;
use Tests\FeatureTestCase;

/**
 * The browser's local copy of the inbox (App\Inbox): the change log, conversations fetched ahead
 * and what the page gives it. What a sync asks the API for: JmapTest.
 */
class InboxSyncTest extends FeatureTestCase
{
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
        Changes::forget();
    }

    protected function conversation($subject, $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => $subject,
        ]));
        Changes::forget();

        return Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function folder($type, $user = null)
    {
        return $this->mailbox->folders()->where('type', $type)->when($user, fn ($query) => $query->where('user_id', $user->id))->first();
    }

    protected function logged()
    {
        return \DB::table('inbox_changes')->pluck('conversation_id')->all();
    }

    /**
     * Every change to what a list row shows is logged, once a request, with a hint for open tabs.
     */
    public function testChangesAreLogged()
    {
        $conversation = $this->conversation('Where is my order?');
        $this->assertContains($conversation->id, $this->logged(), 'A new conversation.');

        $checks = [
            'status'   => fn () => $conversation->changeStatus(Conversation::STATUS_PENDING, $this->agent),
            'assignee' => fn () => $conversation->changeUser($this->agent->id, $this->agent),
            'star'     => fn () => $conversation->star($this->agent),
            'read'     => fn () => ConversationRead::markRead([$conversation->id], $this->agent),
            'unread'   => fn () => ConversationRead::markUnread([$conversation->id], $this->agent),
            'reply'    => fn () => $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => 'On its way.']),
            'customer' => fn () => $conversation->customer->forceFill(['first_name' => 'Cassie'])->save(),
        ];
        foreach ($checks as $name => $change) {
            \DB::table('inbox_changes')->delete();
            Changes::forget();
            $change();
            $this->assertContains($conversation->id, $this->logged(), $name);
        }

        // Deleted forever: logged before it goes.
        \DB::table('inbox_changes')->delete();
        Changes::forget();
        Conversation::deleteConversationsForever([$conversation->id]);
        $this->assertContains($conversation->id, $this->logged());

        $this->assertTrue(\DB::table('push_events')->where('event', 'App\\Events\\RealtimeInboxChanged')->exists(), 'Open tabs are told.');
    }

    /**
     * Once a second at most each: a long-running process (a queue worker's next job) logs a
     * conversation's change again, with its hint.
     */
    public function testALaterChangeInTheSameProcessIsLoggedAgain()
    {
        $conversation = $this->conversation('Where is my order?');
        \DB::table('inbox_changes')->delete();
        $conversation->star($this->agent);
        $conversation->unstar($this->agent);
        $this->assertSame([$conversation->id], $this->logged(), 'Once in a request.');

        $this->travel(2)->seconds();
        \DB::table('push_events')->delete();
        \Cache::flush();
        $conversation->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        $this->assertSame([$conversation->id, $conversation->id], $this->logged());
        $this->assertTrue(\DB::table('push_events')->where('event', 'App\\Events\\RealtimeInboxChanged')->exists(), 'Open tabs are told.');
    }

    /**
     * What a conversation's pane shows, in short (a snapshot in the browser is of one version):
     * it changes with a message, a translation or its status; the page and an open in place say it.
     */
    public function testThePanesVersion()
    {
        $conversation = $this->conversation('Where is my order?');
        $version = fn () => Sync::paneVersions([$conversation->fresh()])[$conversation->id];
        $first = $version();
        $this->actingAs($this->agent)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [['Conversation/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'ids' => [(string) $conversation->id], 'properties' => ['paneVersion']], 'c']],
        ])->assertJsonPath('methodResponses.0.1.list.0.paneVersion', $first);
        $this->assertSame($first, $version(), 'Unchanged.');

        $this->travel(1)->seconds();
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => 'On its way.']);
        $this->assertNotSame($first, $second = $version(), 'A message.');
        $this->freezeSecond();
        $reply = $conversation->threads()->where('type', \App\Thread::TYPE_MESSAGE)->sole();
        $reply->touch();
        $sent = $version();
        $reply->state = \App\Thread::STATE_DRAFT;
        $reply->save();
        $this->assertNotSame($sent, $second = $version(), 'A message taken back within the second.');

        $this->travel(1)->seconds();
        \DB::table('inbox_changes')->delete();
        Changes::forget();
        \App\Ai\Translations::store($conversation->threads()->where('type', \App\Thread::TYPE_CUSTOMER)->first(), 'nl', 'en', 'Waar is mijn bestelling?');
        $this->assertNotSame($second, $third = $version(), 'A translation.');
        $this->assertContains($conversation->id, $this->logged(), 'Synced again.');

        $this->travel(1)->seconds();
        $conversation->fresh()->changeStatus(Conversation::STATUS_PENDING, $this->agent);
        $this->assertNotSame($third, $version(), 'Its status.');
    }

    /**
     * A conversation fetched ahead (public/js/app/messages.js, details.js): what it shows, but
     * without what opening it does: nothing asked of the AI (a summary, a translation), not read,
     * nobody told.
     */
    public function testAConversationFetchedAheadHasNoSideEffects()
    {
        \App\Option::set('aiassistant.api_key', encrypt('sk-test'));
        \App\Option::set('aiassistant.summary_conversation_threshold', 0);
        \App\Option::set('aiassistant.translation_language', 'en');
        \App\Option::set('aiassistant.mailbox_email_translation', [$this->mailbox->id => 1]);
        \App\Option::$cache = [];
        $conversation = $this->conversation('Waar is mijn bestelling?');
        \App\Ai\Translations::store($conversation->threads()->where('type', \App\Thread::TYPE_CUSTOMER)->first(), 'de', 'nl', 'Wo ist meine Bestellung?');
        \DB::table('push_events')->delete();

        // Opened, it asks the AI for its summary (this test can tell).
        \Queue::fake();
        $this->actingAs($this->agent)->get('/conversation/'.$conversation->id)->assertOk();
        \Queue::assertNothingPushed();
        \App\Ai\Summaries::opened($conversation->fresh(), $this->agent);
        \Queue::assertPushed(\App\Jobs\AiSummarizeConversation::class);

        \Queue::fake();
        ConversationRead::markUnread([$conversation->id], $this->agent);
        \DB::table('push_events')->delete();
        $writes = [];
        \DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        // Its history, details and customer.
        $fetched = $this->actingAs($this->agent)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [
                ['Message/query', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'filter' => ['conversationId' => (string) $conversation->id]], 'q'],
                ['Message/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, '#ids' => ['resultOf' => 'q', 'name' => 'Message/query', 'path' => '/ids']], 'g'],
                ['Details/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'ids' => [(string) $conversation->id]], 'd'],
                ['Customer/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'ids' => [(string) $conversation->customer_id]], 'cu'],
            ],
        ])->assertOk()->json('methodResponses');
        $this->assertStringContainsString('Where is my order?', $fetched[1][1]['list'][0]['bodyHtml']);
        $this->assertTrue($fetched[2][1]['list'][0]['actions']['reply']);
        $this->assertSame((string) $conversation->customer_id, $fetched[3][1]['list'][0]['id']);

        \Queue::assertNothingPushed();
        $this->assertSame([], $writes, 'Nothing written.');
        $this->assertSame(0, \DB::table('push_events')->count(), 'Nobody told.');
        $this->assertSame([$conversation->id], ConversationRead::unreadIds([$conversation], $this->agent), 'Still unread.');
    }

    /**
     * The page gives the browser's copy its key (one a session) and the API.
     */
    public function testThePagesConfigAndTheSessionsKey()
    {
        // One key a session, on the page for the browser.
        $page = $this->actingAs($this->agent)->get('/')->getContent();
        $this->assertStringContainsString('data-inbox=', $page);
        // Offline (public/js/app/shell.js and navigate.js): what the app says.
        $words = \App\Misc\BrowserApp::words()['app'];
        $this->assertNotEmpty($words['offline_copy']);
        $this->assertSame('Not available offline.', $words['offline_unavailable']);
        $config = Sync::config($this->agent);
        $this->assertSame(route('jmap.api'), $config['url']);
        // Times as the lists write them (User::dateDiffForHumans()), for the app (BrowserApp::config()).
        $this->assertSame('5m', Sync::times('en')['m'][5]);
        $this->assertSame('1w', Sync::times('en')['d'][7]);
        $this->assertSame(Sync::sessionKey(), Sync::sessionKey());
        $this->assertSame(32, strlen(base64_decode(Sync::sessionKey())));
    }
}
