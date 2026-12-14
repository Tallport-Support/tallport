<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Inbox\Changes;
use App\Jmap\Session;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * What the conversation list drawn in the browser asks of the API (App\Jmap): where a folder is,
 * how its list is sorted and filtered, whom its conversations can be assigned to, who else has
 * them open, and what the user may do.
 */
class JmapListTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'last_name' => 'Agent']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
        Changes::forget();
    }

    protected function conversation($subject)
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => $subject,
        ]));
        Changes::forget();

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function folder($type)
    {
        $folder = $this->mailbox->folders()->where('type', $type)->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $this->agent->id))->first();

        return collect($this->result('Folder/get', ['ids' => [(string) $folder->id]])['list'])->first();
    }

    public function testFoldersSayWhereTheyAreAndHowTheirListsAreSortedAndFiltered()
    {
        $unassigned = $this->folder(Folder::TYPE_UNASSIGNED);
        $this->assertSame(url('/mailbox/'.$this->mailbox->getSlug().'/unassigned'), $unassigned['url']);
        $this->assertSame(['date', false], [$unassigned['sortBy'], $unassigned['isSortAscending']]);
        $this->assertSame([Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING], $unassigned['statuses']);
        $this->assertSame('activity', $this->folder(Folder::TYPE_MINE)['sortBy'], 'Mine: by last activity.');
        $this->assertSame([], $this->folder(Folder::TYPE_CLOSED)['statuses'], 'All closed: no status to filter by.');
        $this->assertSame([Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING, Conversation::STATUS_CLOSED], $this->folder(Folder::TYPE_STARRED)['statuses']);
    }

    /**
     * Folder/set changes a list's order for every folder of its kind, as the Sort By menu does.
     */
    public function testAListsOrderIsTheUsersForItsKindOfFolder()
    {
        $other = $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $unassigned = $this->folder(Folder::TYPE_UNASSIGNED);
        $state = $this->result('Folder/get', ['ids' => []])['state'];

        $result = $this->result('Folder/set', ['ifInState' => $state, 'update' => [$unassigned['id'] => ['sortBy' => 'activity', 'isSortAscending' => true]]]);
        $this->assertSame($state, $result['oldState']);
        $this->assertNotSame($state, $result['newState']);
        $this->assertSame([
            'sort'         => [['property' => 'lastActivityAt', 'isAscending' => true]],
            'timeProperty' => 'lastActivityAt',
        ], $result['updated'][$unassigned['id']], 'What else changed with it.');
        $this->assertSame(['activity', true], [$this->folder(Folder::TYPE_UNASSIGNED)['sortBy'], $this->folder(Folder::TYPE_UNASSIGNED)['isSortAscending']]);
        $sales = $other->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        $this->assertSame('activity', collect($this->result('Folder/get', ['ids' => [(string) $sales->id]])['list'])->first()['sortBy'], 'Every Unassigned folder.');
        $this->assertSame('date', $this->folder(Folder::TYPE_CLOSED)['sortBy'], 'Not other kinds.');
        $this->assertSame('date', collect($this->result('Folder/get', ['ids' => [$unassigned['id']]], $this->createUser())['list'])->first()['sortBy'] ?? 'date', "Not someone else's.");

        // One property alone keeps the other.
        $this->result('Folder/set', ['update' => [$unassigned['id'] => ['isSortAscending' => false]]]);
        $this->assertSame(['activity', false], [$this->folder(Folder::TYPE_UNASSIGNED)['sortBy'], $this->folder(Folder::TYPE_UNASSIGNED)['isSortAscending']]);

        $hidden = $this->createMailbox([], ['name' => 'Hidden'])->folders()->first();
        $result = $this->result('Folder/set', [
            'create'  => ['new' => ['name' => 'Mine Too']],
            'update'  => [
                $unassigned['id']      => ['sortBy' => 'size'],
                (string) $hidden->id   => ['sortBy' => 'date'],
                '999999'               => ['sortBy' => 'date'],
                $this->folder(Folder::TYPE_CLOSED)['id'] => ['name' => 'Done', 'isSortAscending' => 'yes'],
            ],
            'destroy' => [$unassigned['id']],
        ]);
        $this->assertNull($result['updated']);
        $this->assertSame(['type' => 'invalidProperties', 'properties' => ['sortBy']], $result['notUpdated'][$unassigned['id']]);
        $this->assertSame('notFound', $result['notUpdated'][(string) $hidden->id]['type'], 'Not their mailbox.');
        $this->assertSame('notFound', $result['notUpdated']['999999']['type']);
        $this->assertSame(['type' => 'invalidProperties', 'properties' => ['name']], $result['notUpdated'][$this->folder(Folder::TYPE_CLOSED)['id']]);
        $this->assertSame('forbidden', $result['notCreated']['new']['type']);
        $this->assertSame('forbidden', $result['notDestroyed'][$unassigned['id']]['type']);
        $this->assertSame('activity', $this->folder(Folder::TYPE_UNASSIGNED)['sortBy'], 'Nothing changed.');
        $this->assertSame('stateMismatch', $this->failure('Folder/set', ['ifInState' => 'old', 'update' => []]));
    }

    /**
     * A folder's list (Conversation/query by folderId) in its order: Mine by the last activity (a
     * colleague's note counts), or by Date Sent (the latest message's Date header) either way.
     */
    public function testAFoldersListIsInItsOrder()
    {
        $older = $this->conversation('Older question');
        $newer = $this->conversation('Newer question');
        $older->changeUser($this->agent->id, $this->agent);
        $newer->changeUser($this->agent->id, $this->agent);
        \DB::table('conversations')->where('id', $older->id)->update(['last_reply_at' => now()->subHours(14), 'last_activity_at' => now()->subHours(14)]);
        \DB::table('conversations')->where('id', $newer->id)->update(['last_reply_at' => now()->subHour(), 'last_activity_at' => now()->subHour()]);
        $colleague = $this->createUser(['first_name' => 'Sam']);
        $this->mailbox->users()->attach($colleague->id);
        $this->sendReply($colleague, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $older->id, 'body' => '<p>Over to you</p>', 'is_note' => 1,
        ]);
        \DB::table('conversations')->where('id', $older->id)->update(['last_sent_at' => now()->subHour()]);
        \DB::table('conversations')->where('id', $newer->id)->update(['last_sent_at' => now()->subDays(3)]);
        $mine = $this->folder(Folder::TYPE_MINE)['id'];
        $list = fn () => $this->result('Conversation/query', ['filter' => ['folderId' => $mine]])['ids'];
        $older_first = [(string) $older->id, (string) $newer->id];
        $newer_first = array_reverse($older_first);

        $this->assertSame($older_first, $list(), 'The note put it on top, though nobody replied.');
        $this->result('Folder/set', ['update' => [$mine => ['sortBy' => 'date']]]);
        $this->assertSame($newer_first, $list(), 'Waiting Since: the latest reply first.');
        $this->result('Folder/set', ['update' => [$mine => ['sortBy' => 'sent']]]);
        $this->assertSame($older_first, $list());
        $this->result('Folder/set', ['update' => [$mine => ['isSortAscending' => true]]]);
        $this->assertSame($newer_first, $list());

        $this->assertSame([], $this->result('Conversation/query', ['filter' => ['folderId' => $mine]], $this->createUser())['ids'], "Not someone else's.");
    }

    public function testWhomAMailboxsConversationsCanBeAssignedToAndUsersFirstNames()
    {
        $zoe = $this->createUser(['first_name' => 'Zoe', 'last_name' => 'Zed']);
        $bea = $this->createUser(['first_name' => 'Bea', 'last_name' => 'Bee']);
        $hidden = $this->createAdmin(['first_name' => 'Hidden', 'last_name' => 'Admin']);
        $this->mailbox->users()->attach([$zoe->id, $bea->id]);
        $this->mailbox->users()->attach($hidden->id, ['hide' => true]);

        $mailbox = $this->result('Mailbox/get', ['ids' => [(string) $this->mailbox->id]])['list'][0];
        $this->assertSame([(string) $this->agent->id, (string) $bea->id, (string) $zoe->id], $mailbox['assignableUserIds'], 'By name; not a hidden admin.');
        $users = collect($this->result('User/get', ['ids' => [(string) $zoe->id]])['list']);
        $this->assertSame([['id' => (string) $zoe->id, 'name' => 'Zoe Zed', 'firstName' => 'Zoe', 'initials' => 'ZZ', 'photoUrl' => null]], $users->all());
    }

    public function testConversationsByStatusAndExpired()
    {
        $active = $this->conversation('Active');
        $pending = $this->conversation('Pending');
        $pending->changeStatus(Conversation::STATUS_PENDING, $this->agent);
        $this->assertSame([(string) $pending->id], $this->result('Conversation/query', ['filter' => ['status' => Conversation::STATUS_PENDING]])['ids']);
        $this->assertSame([(string) $active->id], $this->result('Conversation/query', ['filter' => ['status' => Conversation::STATUS_ACTIVE]])['ids']);
        // In a folder, filtered: in the folder's order.
        $unassigned = $this->folder(Folder::TYPE_UNASSIGNED);
        $this->assertSame([(string) $active->id, (string) $pending->id], $this->result('Conversation/query', ['filter' => ['folderId' => $unassigned['id']]])['ids'], 'Active first.');
        $this->assertSame([(string) $pending->id], $this->result('Conversation/query', ['filter' => ['folderId' => $unassigned['id'], 'status' => Conversation::STATUS_PENDING], 'calculateTotal' => true])['ids']);
        $this->assertSame(1, $this->result('Conversation/query', ['filter' => ['folderId' => $unassigned['id'], 'isUnread' => true, 'status' => Conversation::STATUS_ACTIVE], 'calculateTotal' => true])['total']);
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['status' => '2']]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['status' => 99]]));

        $active->deleteToFolder($this->agent);
        \DB::table('conversations')->where('id', $active->id)->update(['expired_at' => now()]);
        \DB::table('conversations')->where('id', $pending->id)->update(['expired_at' => now()]);
        $objects = collect($this->result('Conversation/get', ['ids' => [(string) $active->id, (string) $pending->id], 'properties' => ['isExpired']])['list'])->keyBy('id');
        $this->assertTrue($objects[(string) $active->id]['isExpired']);
        $this->assertFalse($objects[(string) $pending->id]['isExpired'], 'Only a deleted one: expired_at alone says nothing.');
    }

    /**
     * Who else has a conversation open: replying first; not the user themselves, and only in
     * conversations they may see.
     */
    public function testWhoElseHasAConversationOpen()
    {
        $conversation = $this->conversation('Question');
        $quiet = $this->conversation('Quiet');
        $mia = $this->createUser(['first_name' => 'Mia']);
        $noah = $this->createUser(['first_name' => 'Noah']);
        $this->mailbox->users()->attach([$mia->id, $noah->id]);
        $private = $this->createMailbox([$mia], ['name' => 'Private']);
        $this->receiveEmail($private, $this->makeEmail(['from' => 'someone@customer.example.org', 'to' => $private->email, 'subject' => 'Private']));
        $hidden = Conversation::where('mailbox_id', $private->id)->first();
        $now = now()->toDateTimeString();
        \Cache::put('conv_view', [
            $conversation->id => [
                $mia->id         => ['t' => $now, 'r' => false],
                $noah->id        => ['t' => $now, 'r' => true],
                $this->agent->id => ['t' => $now, 'r' => false],
            ],
            $quiet->id  => [$mia->id => ['t' => now()->subMinutes(5)->toDateTimeString(), 'r' => false]],
            $hidden->id => [$mia->id => ['t' => $now, 'r' => false]],
        ]);

        $result = $this->result('Presence/get', ['ids' => [(string) $conversation->id, (string) $quiet->id, (string) $hidden->id]]);
        $this->assertSame([
            ['id' => (string) $conversation->id, 'viewers' => [['userId' => (string) $noah->id, 'isReplying' => true], ['userId' => (string) $mia->id, 'isReplying' => false]]],
            ['id' => (string) $quiet->id, 'viewers' => []],
        ], $result['list'], 'Replying first; a stale viewer is gone.');
        $this->assertSame([(string) $hidden->id], $result['notFound']);
        $this->assertSame('requestTooLarge', $this->failure('Presence/get', ['ids' => null]));
    }

    public function testTheSessionSaysWhoTheUserIsAndWhetherTheyMayDelete()
    {
        $capability = fn ($user) => $this->actingAs($user)->getJson(route('jmap.session'))->assertOk()->json('accounts.'.Session::ACCOUNT_ID.'.accountCapabilities')[Session::TALLPORT];
        $this->assertSame(['userId' => (string) $this->agent->id, 'mayDeleteConversations' => false], $capability($this->agent));
        $deleter = $this->createUser(['permissions' => [User::PERM_DELETE_CONVERSATIONS => true]]);
        $this->assertTrue($capability($deleter)['mayDeleteConversations']);
        $this->assertTrue($capability($this->createAdmin())['mayDeleteConversations']);
    }
}
