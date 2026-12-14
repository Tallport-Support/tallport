<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * What open browsers hear by push (App\Jmap\EventSource): conversations changed, new messages in
 * a conversation, who else is viewing or replying, and notifications, each only for users who may
 * see them; and what a browser says it is viewing (Presence/report).
 */
class RealtimePayloadsTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $outsider;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'last_name' => 'Agent']);
        $this->outsider = $this->createUser(['first_name' => 'Olive', 'last_name' => 'Outsider']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Shop Support']);
    }

    protected function receiveCustomerEmail(array $options = [])
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(array_merge([
            'from'    => 'Casey Customer <casey@customer.example.org>',
            'to'      => $this->mailbox->email,
            'subject' => 'Question about my order',
            'body'    => 'Where is my parcel?',
        ], $options)));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    /**
     * JMAP's push: where it is, in the session.
     */
    public function testTheSessionSaysWherePushIs()
    {
        \Session::start();
        $session = $this->actingAs($this->agent)->get(route('jmap.session'))->assertOk()->json();
        $this->assertSame(route('jmap.eventsource').'?types={types}&closeafter={closeafter}&ping={ping}', $session['eventSourceUrl']);
        $this->get(route('jmap.eventsource'), ['Accept' => 'text/event-stream'])->assertOk();

        \Auth::logout();
        $this->get(route('jmap.eventsource'))->assertRedirect();
    }

    public function testNewThreadInAConversation()
    {
        $conversation = $this->receiveCustomerEmail();
        $thread = $conversation->threads()->first();

        $messages = $this->pushedOf($this->pushed($this->agent), 'message');
        $this->assertSame([[
            'conversationId' => (string) $conversation->id,
            'messageId'      => (string) $thread->id,
            'sendFailed'     => false,
            'aiUpdated'      => false,
        ],], $messages, 'The message itself the browser asks the API for.');

        $this->assertSame([], $this->pushedOf($this->pushed($this->outsider), 'message'), 'Users who can\'t see the conversation get nothing.');
    }

    public function testNewThreadPayloadForAThreadThatIsGone()
    {
        $this->assertNull(\App\Events\RealtimeConvNewThread::push($this->agent, (object) ['thread_id' => 999999]));
    }

    public function testDraftsAreNotBroadcast()
    {
        $conversation = $this->receiveCustomerEmail();
        $thread = $conversation->threads()->first();
        $thread->state = Thread::STATE_DRAFT;
        \DB::table('push_events')->delete();

        \App\Events\RealtimeConvNewThread::dispatchSelf($thread);

        $this->assertSame(0, \DB::table('push_events')->count());
    }

    /**
     * The conversations a user sees changed: a StateChange with their new state (the browser syncs,
     * Conversation/changes). On connecting, the state now.
     */
    public function testChangesReachThoseWhoSeeTheMailbox()
    {
        $this->receiveCustomerEmail();
        $state = $this->result('Conversation/get', ['ids' => []], $this->agent)['state'];

        $changes = $this->pushedOf($this->pushed($this->agent, 0, ['closeafter' => 'state']), 'state');
        $this->assertSame([['@type' => 'StateChange', 'changed' => ['helpdesk' => ['Conversation' => $state]]]], $changes);
        $this->assertSame([], $this->pushedOf($this->pushed($this->outsider, 0, ['closeafter' => 'state']), 'state'));

        // Connecting: the state now, first.
        $events = $this->pushed($this->agent);
        $this->assertSame('state', $events[0]['event']);
        $this->assertSame($state, $events[0]['data']['changed']['helpdesk']['Conversation']);
        $this->assertSame([], $this->pushedOf($this->pushed($this->agent, 0, ['types' => 'Notification']), 'state'), 'Only the types asked for.');
    }

    /**
     * A browser that connects again misses nothing after the last event it heard (Last-Event-ID,
     * else ?since=) and hears nothing twice.
     */
    public function testPushResumesAfterTheLastEventHeard()
    {
        $first = $this->receiveCustomerEmail(['subject' => 'First']);
        $heard = collect($this->pushed($this->agent))->where('event', 'message')->last()['id'];
        $second = $this->receiveCustomerEmail(['subject' => 'Second', 'message_id' => 'second@customer.example.org']);

        $ids = fn ($events) => array_column($this->pushedOf($events, 'message'), 'conversationId');
        $this->assertSame([(string) $second->id], $ids($this->pushed($this->agent, $heard)));
        $this->assertSame([(string) $second->id], $ids($this->pushed($this->agent, 0, [], ['Last-Event-ID' => (string) $heard])));
        $this->assertSame([(string) $first->id, (string) $second->id], $ids($this->pushed($this->agent, 0)));
        // A cursor ahead of what's kept waits for what comes next.
        $this->assertSame([], $ids($this->pushed($this->agent, 999999)));
    }

    public function testOthersSeeWhoIsViewingAndReplying()
    {
        $conversation = $this->receiveCustomerEmail();
        $colleague = $this->createUser(['first_name' => 'Cole', 'last_name' => 'League']);
        $this->mailbox->users()->attach($colleague->id);

        // The colleague's tab reports viewing, then replying.
        $report = fn ($replying) => $this->result('Presence/report', ['conversationId' => (string) $conversation->id, 'isReplying' => $replying], $colleague);
        $this->assertSame(['conversationId' => (string) $conversation->id], $report(false));
        $report(true);

        $presence = $this->pushedOf($this->pushed($this->agent), 'presence');
        $this->assertSame([[
            'conversationId' => (string) $conversation->id,
            'userId'         => (string) $colleague->id,
            'firstName'      => 'Cole',
            'replying'       => true,
            'finished'       => false,
        ],], $presence);
        $this->assertSame([$colleague->id], array_keys(\Cache::get('conv_view')[$conversation->id]));

        $this->assertSame([], $this->pushedOf($this->pushed($this->outsider), 'presence'));
        $this->assertSame([], $this->pushedOf($this->pushed($colleague), 'presence'), 'Not one\'s own.');

        // Stopped replying: said at once.
        $report(false);
        $this->assertFalse(collect($this->pushedOf($this->pushed($this->agent), 'presence'))->last()['replying']);
    }

    /**
     * Writing a reply from the first report (the page said viewing): others hear at once.
     */
    public function testOthersSeeReplyingFromTheFirstReport()
    {
        $conversation = $this->receiveCustomerEmail();
        $colleague = $this->createUser(['first_name' => 'Cole', 'last_name' => 'League']);
        $this->mailbox->users()->attach($colleague->id);

        $this->result('Presence/report', ['conversationId' => (string) $conversation->id, 'isReplying' => true], $colleague);

        $presence = $this->pushedOf($this->pushed($this->agent), 'presence');
        $this->assertSame([[(string) $conversation->id, (string) $colleague->id, true]], array_map(fn ($item) => [$item['conversationId'], $item['userId'], $item['replying']], $presence));
    }

    /**
     * Only a conversation the user sees; regaining the focus tells modules.
     */
    public function testPresenceReport()
    {
        $conversation = $this->receiveCustomerEmail();
        $this->assertSame('notFound', $this->failure('Presence/report', ['conversationId' => (string) $conversation->id], $this->outsider));
        $this->assertSame('invalidArguments', $this->failure('Presence/report', ['conversationId' => (string) $conversation->id, 'isReplying' => 'yes'], $this->agent));

        $focused = [];
        \Eventy::addAction('conversation.view.focus', function ($conversation) use (&$focused) {
            $focused[] = $conversation->id;
        });
        $this->result('Presence/report', ['conversationId' => (string) $conversation->id, 'focusRegained' => true], $this->agent);
        $this->assertSame([$conversation->id], $focused);
        $this->assertSame(0, \Cache::get('conv_view_'.$this->agent->id.'_'.$conversation->id)['r']);
    }

    public function testOthersSeeWhenSomeoneStopsViewing()
    {
        $conversation = $this->receiveCustomerEmail();
        $colleague = $this->createUser(['first_name' => 'Cole', 'last_name' => 'League']);
        event(new \App\Events\RealtimeConvViewFinish(['conversation_id' => $conversation->id, 'user_id' => $colleague->id]));

        $this->assertSame([['conversationId' => (string) $conversation->id, 'userId' => (string) $colleague->id, 'finished' => true]], $this->pushedOf($this->pushed($this->agent), 'presence'));
        $this->assertSame([], $this->pushedOf($this->pushed($this->outsider), 'presence'));
    }

    /**
     * The agent's conversation gets a customer reply: the notifications
     * menu and the browser notification arrive right away.
     */
    protected function notifiedReply()
    {
        $conversation = $this->receiveCustomerEmail(['message_id' => 'first@customer.example.org', 'body' => 'Where is my parcel?']);
        $conversation->user_id = $this->agent->id;
        $conversation->save();
        $this->receiveCustomerEmail(['message_id' => 'second@customer.example.org', 'in_reply_to' => 'first@customer.example.org', 'body' => 'Any news on the parcel?']);

        return [$conversation, $this->pushedOf($this->pushed($this->agent), 'notification')];
    }

    public function testNotificationOfACustomerReply()
    {
        [$conversation, $notifications] = $this->notifiedReply();

        $this->assertCount(1, $notifications);
        $reply = Thread::where('message_id', 'second@customer.example.org')->first();
        $this->assertTrue($notifications[0]['web'], 'The menu fetches its notifications anew.');
        $this->assertStringContainsString('Casey Customer replied', $notifications[0]['browser']['text']);
        $this->assertStringStartsWith(url('/conversation/'.$conversation->id.'#'), $notifications[0]['browser']['url']);
        $this->assertStringEndsWith('#thread-'.$reply->id, $notifications[0]['browser']['url']);
        $this->assertSame([], $this->pushedOf($this->pushed($this->outsider), 'notification'), 'Only to the user notified.');
    }

    /**
     * The menu's entry, fetched when it comes (Notification/get), previews the new message.
     */
    public function testNotificationPreviewsTheNewMessage()
    {
        $this->notifiedReply();

        $ids = $this->result('Notification/query', [])['ids'];
        $preview = $this->result('Notification/get', ['ids' => $ids])['list'][0]['preview'];
        $this->assertStringContainsString('Any news on the parcel?', $preview);
        $this->assertStringNotContainsString('Where is my parcel?', $preview);
    }

    public function testNotificationPayloadIsOnlyFilledForUsersWhoSeeTheMailbox()
    {
        $conversation = $this->receiveCustomerEmail();
        $payload = (object) ['thread_id' => $conversation->threads()->first()->id, 'mediums' => [\App\Subscription::MEDIUM_EMAIL]];

        $this->actingAs($this->outsider);
        $this->assertSame([], \App\Notifications\BroadcastNotification::fetchPayloadData($payload));

        $this->actingAs($this->agent);
        $this->assertSame(['web'], array_keys(\App\Notifications\BroadcastNotification::fetchPayloadData($payload)), 'Only the mediums given.');
        $this->assertSame([], \App\Notifications\BroadcastNotification::fetchPayloadData((object) ['thread_id' => $payload->thread_id, 'mediums' => []]));
    }

    public function testNotificationOfAMentionInTeamChat()
    {
        $colleague = $this->createUser(['first_name' => 'Cole', 'last_name' => 'League']);
        $this->mailbox->users()->attach($colleague->id);
        $this->result('TeamMessage/set', ['create' => ['m' => ['mailboxId' => (string) $this->mailbox->id, 'body' => '@Alex can you take this?']]], $colleague);

        $notifications = $this->pushedOf($this->pushed($this->agent), 'notification');

        $this->assertCount(1, $notifications);
        $this->assertTrue($notifications[0]['web']);
        $this->assertStringContainsString('Cole League', $notifications[0]['browser']['text']);
        $this->assertSame(route('mailboxes.team_chat', ['id' => $this->mailbox->id]), $notifications[0]['browser']['url']);
    }

    public function testMentionPayloadIsEmptyForAMessageTheUserCannotSee()
    {
        $message = \App\TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->agent->id, 'body' => 'Hello']);

        $this->actingAs($this->outsider);

        $this->assertSame([], \App\Notifications\TeamMentionNotification::fetchPayloadData((object) ['team_message_id' => $message->id]));
    }
}
