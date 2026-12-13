<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use Illuminate\Support\Str;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The user's notifications in the API (App\Jmap\Types\Notifications), as the sidebar's bell shows
 * them (js/app/notifications.js): newest first, what happened and the message's start; read one
 * by one or all at once.
 */
class NotificationsTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'last_name' => 'Agent']);
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function receiveConversation(array $options = [])
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(array_merge([
            'from'    => 'Casey Customer <casey@customer.example.org>',
            'to'      => $this->mailbox->email,
            'subject' => 'Question about my order',
        ], $options)));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    /**
     * A notification of a conversation's first message, as WebsiteNotification stores it.
     */
    protected function notification(Conversation $conversation, $created_at, $read = false, $user = null)
    {
        $id = (string) Str::uuid();
        \DB::table('notifications')->insert([
            'id'              => $id,
            'type'            => 'App\Notifications\WebsiteNotification',
            'notifiable_type' => 'App\User',
            'notifiable_id'   => ($user ?: $this->agent)->id,
            'data'            => json_encode(['thread_id' => $conversation->threads()->first()->id, 'conversation_id' => $conversation->id, 'data' => []]),
            'conversation_id' => $conversation->id,
            'read_at'         => $read ? $created_at : null,
            'created_at'      => $created_at,
            'updated_at'      => $created_at,
        ]);

        return $id;
    }

    protected function notifications(array $arguments = [])
    {
        return $this->result('Notification/query', $arguments + ['calculateTotal' => true]);
    }

    public function testACustomersReplySaysWhatHappenedWithItsStart()
    {
        // The customer answering the agent's reply notifies the agent.
        $conversation = $this->receiveConversation(['message_id' => 'first@customer.example.org']);
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>On its way</p>']);
        $reply_id = $this->sentEmailsTo('casey@customer.example.org')[0]->getId();
        $this->receiveConversation(['in_reply_to' => $reply_id, 'body' => 'Follow-up: still nothing']);

        $query = $this->notifications();
        $this->assertSame(1, $query['total']);
        $notification = $this->result('Notification/get', ['ids' => $query['ids']])['list'][0];

        $answer = Thread::where('conversation_id', $conversation->id)->where('type', Thread::TYPE_CUSTOMER)->orderBy('id', 'desc')->first();
        $this->assertSame('conversation', $notification['kind']);
        $this->assertFalse($notification['isRead']);
        $this->assertSame('Casey Customer replied to conversation #'.$conversation->number, $notification['text']);
        $this->assertSame('Casey Customer', $notification['personName']);
        $this->assertSame(['name' => 'Casey Customer', 'initials' => 'CC', 'photoUrl' => null], $notification['person']);
        $this->assertStringStartsWith('Follow-up: still nothing', $notification['preview']);
        $this->assertSame([(string) $conversation->id, (string) $answer->id, (string) $this->mailbox->id], [$notification['conversationId'], $notification['messageId'], $notification['mailboxId']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $notification['createdAt']);
        $this->assertSame(1, $this->notifications(['filter' => ['isRead' => false], 'limit' => 0])['total']);
    }

    public function testNewestFirstAPageAtATime()
    {
        $conversation = $this->receiveConversation();
        $oldest = $this->notification($conversation, now()->subDays(2), true);
        $middle = $this->notification($conversation, now()->subDay());
        $newest = $this->notification($conversation, now());
        $this->notification($conversation, now(), false, $this->createUser());

        $this->assertSame(['ids' => [$newest, $middle], 'total' => 3], array_intersect_key($this->notifications(['limit' => 2]), ['ids' => 1, 'total' => 1]));
        $this->assertSame([$oldest], $this->notifications(['position' => 2])['ids']);
        $this->assertSame([$newest, $middle], $this->notifications(['filter' => ['isRead' => false]])['ids']);
        $this->assertSame([$oldest], $this->notifications(['filter' => ['isRead' => true]])['ids']);
        $this->assertSame([$newest, $middle, $oldest], $this->notifications(['sort' => [['property' => 'createdAt', 'isAscending' => false]]])['ids']);
    }

    public function testReadOneThenAll()
    {
        $conversation = $this->receiveConversation();
        $first = $this->notification($conversation, now()->subMinute());
        $second = $this->notification($conversation, now());
        $theirs = $this->notification($conversation, now(), false, $other = $this->createUser());
        $this->assertSame(2, $this->agent->unreadNotificationsCount());
        $state = $this->result('Notification/get', ['ids' => [$first]])['state'];

        $set = $this->result('Notification/set', ['update' => [$first => ['isRead' => true], $theirs => ['isRead' => true], 'nope' => ['isRead' => true]]]);

        $this->assertSame([$first => null], $set['updated']);
        $this->assertSame(['notFound', 'notFound'], [$set['notUpdated'][$theirs]['type'], $set['notUpdated']['nope']['type']]);
        $this->assertSame($state, $set['oldState']);
        $this->assertNotSame($state, $set['newState']);
        $this->assertSame(1, $this->agent->unreadNotificationsCount(), 'The cached count follows.');
        $this->assertNull(\DB::table('notifications')->where('id', $theirs)->value('read_at'));

        $all = $this->result('Notification/readAll', []);

        $this->assertSame(1, $all['count']);
        $this->assertSame(0, $this->agent->unreadNotificationsCount());
        $this->assertSame([true, true], array_column($this->result('Notification/get', ['ids' => [$second, $first]])['list'], 'isRead'));
        $this->assertSame(1, $other->unreadNotificationsCount(), 'Only the user\'s own.');

        // And unread again.
        $this->assertSame([$second => null], $this->result('Notification/set', ['update' => [$second => ['isRead' => false]]])['updated']);
        $this->assertSame(1, $this->agent->unreadNotificationsCount());
    }

    public function testOnlyTheUsersOwnAreFound()
    {
        $conversation = $this->receiveConversation();
        $theirs = $this->notification($conversation, now(), false, $this->createUser());

        $this->assertSame([$theirs, 'not-a-uuid'], $this->result('Notification/get', ['ids' => [$theirs, 'not-a-uuid']])['notFound']);
    }

    public function testOneWhoseConversationIsNoLongerSeenKeepsItsLineWithoutTheMessage()
    {
        $conversation = $this->receiveConversation(['body' => 'My account number is 1234']);
        $id = $this->notification($conversation, now());
        $this->mailbox->users()->detach($this->agent->id);

        $notification = $this->result('Notification/get', ['ids' => [$id]])['list'][0];

        $this->assertSame('…', $notification['preview']);
        $this->assertStringContainsString('#'.$conversation->number, $notification['text']);
    }

    public function testRefusals()
    {
        $id = $this->notification($this->receiveConversation(), now());

        $this->assertSame('unsupportedFilter', $this->failure('Notification/query', ['filter' => ['conversationId' => '1']]));
        $this->assertSame('unsupportedFilter', $this->failure('Notification/query', ['filter' => ['isRead' => 'no']]));
        $this->assertSame('unsupportedSort', $this->failure('Notification/query', ['sort' => [['property' => 'createdAt']]]));
        $this->assertSame('invalidArguments', $this->failure('Notification/query', ['position' => -1]));
        $this->assertSame('invalidArguments', $this->failure('Notification/set', ['destroy' => [$id]]));
        $this->assertSame('invalidArguments', $this->failure('Notification/set', ['create' => ['n' => ['isRead' => true]]]));
        $this->assertSame('requestTooLarge', $this->failure('Notification/get', []));
        $set = $this->result('Notification/set', ['update' => [$id => ['isRead' => true, 'text' => 'Mine']]]);
        $this->assertSame('invalidProperties', $set['notUpdated'][$id]['type']);
        $this->assertNull(\DB::table('notifications')->where('id', $id)->value('read_at'));
    }

    public function testTheSidebarsBellCarriesTheUnreadCount()
    {
        $conversation = $this->receiveConversation();
        $this->notification($conversation, now());
        $this->notification($conversation, now()->subMinute());

        $this->actingAs($this->agent)->get(route('conversations.search'))->assertOk()
            ->assertSee('data-app-notifications data-unread="2"', false)
            ->assertSee('web-notifications-trigger has-unread', false);
    }
}
