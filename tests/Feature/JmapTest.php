<?php

namespace Tests\Feature;

use App\Conversation;
use App\ConversationRead;
use App\Folder;
use App\Inbox\Changes;
use App\Jmap\Session;
use App\Misc\Sidebar;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The app's API (App\Jmap): JMAP's protocol (RFC 8620), and Tallport's types as the user sees
 * them; the browser's local copy of the inbox (public/js/inbox.js) syncs through it.
 */
class JmapTest extends FeatureTestCase
{
    use CallsJmap;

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

    protected function ids($filter, array $more = [], $user = null)
    {
        return $this->result('Conversation/query', array_merge(['filter' => $filter], $more), $user)['ids'];
    }

    protected function objects(array $conversations, $user = null)
    {
        $ids = array_map(fn ($conversation) => (string) $conversation->id, $conversations);

        return collect($this->result('Conversation/get', ['ids' => $ids], $user)['list'])->keyBy('id');
    }

    /**
     * A folder's conversations as the server lists them (its own query, in its order): their IDs.
     */
    protected function folderList(Folder $folder)
    {
        $query = $folder->id < 0 ? \App\Misc\AllMailboxes::query($folder, $this->agent) : Conversation::getQueryByFolder($folder, $this->agent->id);

        return $folder->queryAddOrderBy($query)->get()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Requests JMAP can't process, and calls that fail while the rest go on.
     */
    public function testTheProtocol()
    {
        $this->postJson(route('jmap.api'), ['using' => [], 'methodCalls' => []])->assertUnauthorized();
        $this->actingAs($this->agent);
        $problem = fn ($body) => $this->call('POST', route('jmap.api'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(400)->assertHeader('Content-Type', 'application/problem+json')->json('type');
        $this->assertSame('urn:ietf:params:jmap:error:notJSON', $problem('{'));
        $this->assertSame('urn:ietf:params:jmap:error:notRequest', $problem('{"using": []}'));
        $this->assertSame('urn:ietf:params:jmap:error:notRequest', $problem('{"using": [], "methodCalls": [["Core/echo", {}]]}'));
        $this->assertSame('urn:ietf:params:jmap:error:unknownCapability', $problem('{"using": ["urn:example:nothing"], "methodCalls": []}'));
        $calls = json_encode(array_fill(0, Session::MAX_CALLS_IN_REQUEST + 1, ['Core/echo', new \stdClass(), 'e']));
        $this->assertSame('urn:ietf:params:jmap:error:limit', $problem('{"using": ["'.Session::CORE.'"], "methodCalls": '.$calls.'}'));

        $conversation = $this->conversation('Where is my order?');
        $responses = $this->jmap([
            ['Core/echo', ['hello' => true], 'echo'],
            ['Nothing/get', [], 'unknown'],
            ['Conversation/get', ['accountId' => 'someone-else', 'ids' => []], 'account'],
            ['Conversation/query', ['filter' => ['isUnread' => true]], 'query'],
            ['Conversation/get', ['#ids' => ['resultOf' => 'query', 'name' => 'Conversation/query', 'path' => '/ids'], 'properties' => ['subject']], 'get'],
            ['Conversation/get', ['#ids' => ['resultOf' => 'nothing', 'name' => 'Conversation/query', 'path' => '/ids']], 'reference'],
            ['Conversation/get', ['ids' => [], '#ids' => ['resultOf' => 'query', 'name' => 'Conversation/query', 'path' => '/ids']], 'both'],
            ['Conversation/get', ['ids' => null], 'all'],
        ]);
        $this->assertSame(['Core/echo', ['accountId' => Session::ACCOUNT_ID, 'hello' => true], 'echo'], $responses['echo']);
        $this->assertSame('unknownMethod', $responses['unknown'][1]['type']);
        $this->assertSame('accountNotFound', $responses['account'][1]['type']);
        $this->assertSame([['id' => (string) $conversation->id, 'subject' => 'Where is my order?']], $responses['get'][1]['list'], 'A result reference, the properties asked for.');
        $this->assertSame('invalidResultReference', $responses['reference'][1]['type']);
        $this->assertSame('invalidArguments', $responses['both'][1]['type']);
        $this->assertSame('requestTooLarge', $responses['all'][1]['type'], 'Not all conversations at once.');

        // A method of a capability not in "using".
        $this->postJson(route('jmap.api'), ['using' => [Session::CORE], 'methodCalls' => [['Conversation/get', ['accountId' => Session::ACCOUNT_ID, 'ids' => []], 'c']]])
            ->assertOk()->assertJsonPath('methodResponses.0.1.type', 'unknownMethod')->assertJsonPath('sessionState', Session::state($this->agent));

        // The session: found at the well-known address.
        $this->get('/.well-known/jmap')->assertRedirect(route('jmap.session'));
        $session = $this->getJson(route('jmap.session'))->assertOk()->assertJsonPath('apiUrl', route('jmap.api'))
            ->assertJsonPath('primaryAccounts', [Session::TALLPORT => Session::ACCOUNT_ID])
            ->assertJsonPath('capabilities.'.Session::CORE.'.maxObjectsInGet', Session::MAX_OBJECTS_IN_GET)->json();
        $this->assertSame(config('app.version'), $session['capabilities'][Session::TALLPORT]['version']);
        // The version running is in the session's state: after an update, a browser app loads anew
        // (public/js/app/api.js).
        $state = Session::state($this->agent);
        config(['app.version' => '0.0.1']);
        $this->assertNotSame($state, Session::state($this->agent));
    }

    /**
     * What a first sync asks for: the folder in view (in its list's order), and what's kept
     * (unread, theirs and open, starred, open, recent); only what the user may see.
     */
    public function testAFirstSync()
    {
        $unread = $this->conversation('Unread question');
        $mine = $this->conversation('Mine, read');
        $mine->changeUser($this->agent->id, $this->agent);
        ConversationRead::markRead([$mine->id], $this->agent);
        $old = $this->conversation('Old and closed');
        $old->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        ConversationRead::markRead([$old->id], $this->agent);
        Conversation::where('id', $old->id)->update(['last_activity_at' => now()->subDays(30)]);
        $elsewhere = $this->conversation('Another mailbox', $this->createMailbox([], ['name' => 'Private']));
        $open = $this->conversation('Old, read and open');
        ConversationRead::markRead([$open->id], $this->agent);
        Conversation::where('id', $open->id)->update(['last_activity_at' => now()->subDays(30)]);
        $old->star($this->agent);
        $id = fn ($conversation) => (string) $conversation->id;

        $this->assertSame([$id($old)], $this->ids(['folderId' => (string) $this->folder(Folder::TYPE_CLOSED)->id]), 'The folder in view.');
        $this->assertSame([$id($unread)], $this->ids(['isUnread' => true]));
        $this->assertSame([$id($mine)], $this->ids(['assigneeId' => $id($this->agent), 'isOpen' => true]));
        $this->assertSame([$id($old)], $this->ids(['isStarred' => true]));
        $this->assertEqualsCanonicalizing([$id($unread), $id($mine), $id($open)], $this->ids(['isOpen' => true]));
        $this->assertSame([$id($mine), $id($unread)], $this->ids(['lastActivityAfter' => now()->subDays(7)->toIso8601ZuluString()]), 'Newest activity first.');
        $this->assertNotContains($id($elsewhere), $this->ids(null), 'Not theirs to see.');
        $this->assertSame([], $this->ids(['folderId' => (string) $elsewhere->folder_id]), 'Nor its folders.');

        $objects = $this->objects([$unread, $mine, $old, $elsewhere]);
        $this->assertSame([$id($unread), $id($mine), $id($old)], $objects->pluck('id')->values()->all());
        $this->assertSame([], (array) $objects[$id($unread)]['keywords'], 'Unread, not starred.');
        $this->assertSame(['$seen' => true, '$flagged' => true], (array) $objects[$id($old)]['keywords']);
        $this->assertSame('Unread question', $objects[$id($unread)]['subject']);
        $this->assertSame($id($this->agent), $objects[$id($mine)]['assigneeId']);
        $this->assertSame(Conversation::STATUS_CLOSED, $objects[$id($old)]['status']);
        $this->assertSame([$id($elsewhere)], $this->result('Conversation/get', ['ids' => [$id($elsewhere)]])['notFound']);
    }

    /**
     * Filters combine (AND, OR, NOT), and a query has pages and a total; what JMAP knows but this
     * doesn't is said so.
     */
    public function testQueries()
    {
        $first = $this->conversation('First');
        $second = $this->conversation('Second');
        $third = $this->conversation('Third');
        $second->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        $third->star($this->agent);
        $id = fn ($conversation) => (string) $conversation->id;
        $newest = ['sort' => [['property' => 'createdAt', 'isAscending' => false]]];

        $this->assertSame([$id($third), $id($second)], $this->ids(['operator' => 'OR', 'conditions' => [['isStarred' => true], ['isOpen' => false]]], $newest));
        $this->assertSame([$id($first)], $this->ids(['operator' => 'NOT', 'conditions' => [['isStarred' => true], ['isOpen' => false]]], $newest));
        $this->assertSame([$id($third)], $this->ids(['operator' => 'AND', 'conditions' => [['isStarred' => true], ['isOpen' => true]]], $newest));
        $this->assertSame([$id($first), $id($third)], $this->ids(['isOpen' => true, 'mailboxId' => $id($this->mailbox)], ['sort' => [['property' => 'number']]]));

        // The number shown: the ID, unless numbers are custom (App\Misc\Addresses::findConversation()).
        $this->assertSame([$id($second)], $this->ids(['number' => $id($second)]));
        $this->assertSame([], $this->ids(['number' => '99999999']));
        $this->assertSame([], $this->ids(['number' => $second->id]), 'A string.');
        Conversation::where('id', $second->id)->update(['number' => 5000]);
        config(['app.custom_number' => true]);
        $this->assertSame([$id($second)], $this->ids(['number' => '5000']));
        config(['app.custom_number' => false]);

        $page = $this->result('Conversation/query', ['filter' => null, 'position' => 1, 'limit' => 1, 'calculateTotal' => true] + $newest);
        $this->assertSame([$id($second)], $page['ids']);
        $this->assertSame(3, $page['total']);
        $this->assertSame([$id($first)], $this->result('Conversation/query', ['position' => -1] + $newest)['ids'], 'From the end.');

        $this->assertSame('unsupportedFilter', $this->failure('Conversation/query', ['filter' => ['inMailbox' => '1']]));
        $this->assertSame('unsupportedSort', $this->failure('Conversation/query', ['sort' => [['property' => 'size']]]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['isUnread' => 'yes']]));
    }

    /**
     * A conversation's folders are those whose lists show it, for this user, and a folder's
     * total is its list's.
     */
    public function testConversationsAreInTheFoldersTheirListsShow()
    {
        $other = $this->createUser(['first_name' => 'Sam']);
        $this->mailbox->users()->attach($other->id);
        $this->mailbox->syncPersonalFolders([$this->agent->id, $other->id]);
        $conversations = [];
        foreach (['unassigned', 'mine', 'theirs', 'closed', 'spam', 'deleted', 'starred', 'starred and deleted'] as $name) {
            $conversations[$name] = $this->conversation(ucfirst($name));
        }
        $conversations['mine']->changeUser($this->agent->id, $this->agent);
        $conversations['theirs']->changeUser($other->id, $this->agent);
        $conversations['closed']->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        $conversations['spam']->changeStatus(Conversation::STATUS_SPAM, $this->agent);
        $conversations['deleted']->deleteToFolder($this->agent);
        $conversations['starred']->star($this->agent);
        $conversations['starred and deleted']->star($this->agent);
        $conversations['starred and deleted']->deleteToFolder($this->agent);
        $this->actingAs($this->agent);

        $objects = $this->objects(array_values($conversations));
        $folders = collect($this->result('Folder/get', ['ids' => null])['list'])->keyBy('id');
        foreach ($this->mailbox->folders()->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $this->agent->id))->get() as $folder) {
            $listed = collect($this->folderList($folder))->sort()->values()->all();
            $in = $objects->filter(fn ($object) => isset($object['folderIds'][$folder->id]))->pluck('id')->sort()->values()->all();
            $this->assertSame($listed, $in, 'Folder '.$folder->type);
            $this->assertSame(count($listed), $folders[$folder->id]['totalConversations'], 'Total of folder '.$folder->type);
            $this->assertSame($folder->getTypeName(), $folders[$folder->id]['name']);
        }
        $this->assertFalse($folders->contains(fn ($folder) => $folder['userId'] == $other->id), "Not another's personal folders.");
    }

    /**
     * With more than one mailbox, conversations are in All Mailboxes' folders too (not Sent: the
     * server's list).
     */
    public function testConversationsAreInAllMailboxesFolders()
    {
        $sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $conversations = [$this->conversation('Unassigned'), $this->conversation('Mine', $sales), $this->conversation('Closed'), $this->conversation('Starred', $sales)];
        $conversations[1]->changeUser($this->agent->id, $this->agent);
        $conversations[2]->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        $conversations[3]->star($this->agent);
        $this->actingAs($this->agent);

        $objects = $this->objects($conversations);
        $folders = collect($this->result('Folder/get', ['ids' => null])['list'])->keyBy('id');
        foreach (\App\Misc\AllMailboxes::folders($this->agent) as $folder) {
            if ($folder->type == \App\Misc\AllMailboxes::TYPE_SENT) {
                $this->assertNull($folders[$folder->id]['sort'], "Sent: the server's list.");
                // How the app knows not to look for it in folderIds (inFolder() in public/js/app/list.js).
                $this->assertNull($folders[$folder->id]['totalConversations']);
                continue;
            }
            $listed = collect($this->folderList($folder))->sort()->values()->all();
            $in = $objects->filter(fn ($object) => isset($object['folderIds'][$folder->id]))->pluck('id')->sort()->values()->all();
            $this->assertSame($listed, $in, 'All Mailboxes folder '.$folder->type);
            $this->assertSame(count($listed), $folders[$folder->id]['totalConversations'], 'Total of All Mailboxes folder '.$folder->type);
            $this->assertNull($folders[$folder->id]['mailboxId']);
        }
    }

    /**
     * A folder says its list's order (public/js/inbox.js sorts a copy by it): the same as the
     * server's list, also as the user sorted it; and a folder's own query is in that order.
     */
    public function testFoldersSayTheirListsOrder()
    {
        foreach (range(1, 6) as $i) {
            $conversation = $this->conversation('Question '.$i);
            if ($i % 2) {
                $conversation->changeStatus(Conversation::STATUS_PENDING, $this->agent);
            }
            \DB::table('conversations')->where('id', $conversation->id)->update([
                'last_reply_at'    => now()->subHours(($i * 7) % 6),
                'last_activity_at' => now()->subHours($i),
                'updated_at'       => now()->subMinutes($i * 3),
            ]);
        }
        $this->actingAs($this->agent);
        $folder = $this->folder(Folder::TYPE_UNASSIGNED);
        $check = function () use ($folder) {
            $object = collect($this->result('Folder/get', ['ids' => [(string) $folder->id]])['list'])->first();
            $conversations = $this->objects(Conversation::all()->all())->values()->all();
            usort($conversations, function ($a, $b) use ($object) {
                foreach ($object['sort'] as $comparator) {
                    $result = $a[$comparator['property']] <=> $b[$comparator['property']];
                    if ($result) {
                        return $comparator['isAscending'] ? $result : -$result;
                    }
                }

                return 0;
            });
            $listed = $this->folderList($folder);
            $this->assertSame($listed, array_column($conversations, 'id'));
            $this->assertSame($listed, $this->ids(['folderId' => (string) $folder->id]));

            return $object;
        };
        $object = $check();
        $this->assertSame([['property' => 'status', 'isAscending' => true], ['property' => 'lastReplyAt', 'isAscending' => false]], $object['sort']);
        $this->assertSame('lastReplyAt', $object['timeProperty']);

        Conversation::saveSorting($this->agent, Folder::TYPE_UNASSIGNED, ['sort_by' => 'activity', 'order' => 'asc']);
        $object = $check();
        $this->assertSame([['property' => 'lastActivityAt', 'isAscending' => true]], $object['sort']);
        $this->assertSame('lastActivityAt', $object['timeProperty']);
    }

    /**
     * After a state: what changed (created, updated), and what left the user's view (destroyed);
     * a state the server can't follow (what they may see changed, older than the log keeps):
     * from the start.
     */
    public function testChangesSinceAState()
    {
        $conversation = $this->conversation('Question');
        $gone = $this->conversation('Moving away');
        $state = $this->result('Conversation/get', ['ids' => []])['state'];

        $conversation->changeStatus(Conversation::STATUS_PENDING, $this->agent);
        $private = $this->createMailbox([], ['name' => 'Private']);
        $gone->moveToMailbox($private, $this->agent);
        $this->travel(1)->seconds();
        $new = $this->conversation('New');
        $changes = $this->result('Conversation/changes', ['sinceState' => $state]);
        $this->assertSame([(string) $new->id], $changes['created']);
        $this->assertSame([(string) $conversation->id], $changes['updated']);
        $this->assertSame([(string) $gone->id], $changes['destroyed']);
        $this->assertFalse($changes['hasMoreChanges']);
        $nothing = $this->result('Conversation/changes', ['sinceState' => $changes['newState']]);
        $this->assertSame([[], [], []], [$nothing['created'], $nothing['updated'], $nothing['destroyed']], 'Nothing new.');

        // A page at a time.
        $page = $this->result('Conversation/changes', ['sinceState' => $state, 'maxChanges' => 1]);
        $this->assertTrue($page['hasMoreChanges']);
        $this->assertCount(1, array_merge($page['created'], $page['updated'], $page['destroyed']));

        // What they may see changes.
        $private->users()->attach($this->agent->id);
        $this->assertSame('cannotCalculateChanges', $this->failure('Conversation/changes', ['sinceState' => $changes['newState']], User::find($this->agent->id)));
        $private->users()->detach($this->agent->id);

        // The change log keeps 30 days.
        \DB::table('inbox_changes')->update(['created_at' => now()->subDays(31)]);
        $this->conversation('Newer');
        Changes::prune();
        $this->assertSame('cannotCalculateChanges', $this->failure('Conversation/changes', ['sinceState' => $state], User::find($this->agent->id)));
        $this->assertSame('cannotCalculateChanges', $this->failure('Conversation/changes', ['sinceState' => 'nonsense']));
    }

    /**
     * Someone who sees only conversations assigned to them: one assigned to someone else is
     * destroyed for them, as it leaves their view.
     */
    public function testAConversationLeavingTheirViewIsDestroyed()
    {
        $restricted = $this->createUser();
        $this->mailbox->users()->attach($restricted->id);
        $restricted->permissions = [User::PERM_ONLY_ASSIGNED_TICKETS => true];
        $restricted->save();
        $conversation = $this->conversation('Assigned to them');
        $conversation->changeUser($restricted->id, $this->agent);
        $this->conversation('Not theirs');
        $restricted = User::find($restricted->id);

        $this->assertSame([(string) $conversation->id], $this->ids(null, [], $restricted));
        $state = $this->result('Conversation/get', ['ids' => []], $restricted)['state'];
        $conversation->changeUser($this->agent->id, $this->agent);
        $changes = $this->result('Conversation/changes', ['sinceState' => $state], $restricted);
        $this->assertSame([(string) $conversation->id], $changes['destroyed']);
        $this->assertSame([], $changes['updated']);
    }

    /**
     * The mailboxes the user may see, and the people of them (by ID also an assignee without access
     * now).
     */
    /**
     * Folders and mailboxes count what's unread for the user as the sidebar does, and say where
     * active conversations wait for them (its dot): the sidebar's counts come from them.
     */
    public function testFoldersAndMailboxesCountWhatsUnreadForTheUser()
    {
        $teammate = $this->createUser(['first_name' => 'Sam']);
        $this->mailbox->users()->attach($teammate->id);
        $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $conversation = $this->conversation('Question');
        $unassigned = (string) $this->folder(Folder::TYPE_UNASSIGNED)->id;
        $mailbox = (string) $this->mailbox->id;
        $get = function () {
            $responses = $this->jmap([['Folder/get', ['ids' => null], 'f'], ['Mailbox/get', ['ids' => null], 'm']]);

            return [collect($responses['f'][1]['list'])->keyBy('id'), collect($responses['m'][1]['list'])->keyBy('id'), $responses['f'][1]['state']];
        };

        [$folders, $mailboxes, $state] = $get();
        $this->assertSame(1, $folders[$unassigned]['unreadConversations']);
        $this->assertSame(1, $folders[(string) -Folder::TYPE_UNASSIGNED]['unreadConversations'], 'All Mailboxes too.');
        $this->assertTrue($folders[$unassigned]['hasActiveForUser']);
        $this->assertSame(1, $mailboxes[$mailbox]['unreadConversations']);
        $this->assertTrue($mailboxes[$mailbox]['hasActiveForUser']);
        $counts = Sidebar::unreadCounts($this->agent);
        foreach ($counts['folders'] as $id => $count) {
            $this->assertSame($count, $folders[(string) $id]['unreadConversations'], 'As the sidebar counts folder '.$id);
            $this->assertSame(!empty($counts['for_you']['folders'][$id]), $folders[(string) $id]['hasActiveForUser'], 'As the sidebar dots folder '.$id);
        }

        // Read: not counted, the dot stays (active, for them); a new state.
        Changes::forget();
        ConversationRead::markRead($conversation->id, $this->agent);
        [$folders, $mailboxes, $read_state] = $get();
        $this->assertNotSame($state, $read_state);
        $this->assertSame(0, $folders[$unassigned]['unreadConversations']);
        $this->assertSame(0, $mailboxes[$mailbox]['unreadConversations']);
        $this->assertTrue($folders[$unassigned]['hasActiveForUser']);
        $this->assertSame(1, collect($this->result('Folder/get', ['ids' => [$unassigned]], $teammate)['list'])->first()['unreadConversations'], 'Still unread for the teammate.');

        // Someone else's: not for them.
        Changes::forget();
        $conversation->changeUser($teammate->id, $this->agent);
        [$folders, $mailboxes] = $get();
        $this->assertFalse($folders[$unassigned]['hasActiveForUser']);
        $this->assertFalse($folders[(string) $this->folder(Folder::TYPE_ASSIGNED)->id]['hasActiveForUser'], 'Assigned has no dot.');
        $this->assertFalse($mailboxes[$mailbox]['hasActiveForUser']);
        $this->assertSame(['id' => $mailbox, 'unreadConversations' => 0], $this->result('Mailbox/get', ['ids' => [$mailbox], 'properties' => ['unreadConversations']])['list'][0]);
    }

    public function testMailboxesAndUsers()
    {
        $other = $this->createUser(['first_name' => 'Sam', 'last_name' => 'Agent']);
        $this->mailbox->users()->attach($other->id);
        $private = $this->createMailbox([$stranger = $this->createUser(['first_name' => 'Stranger'])], ['name' => 'Private']);
        $conversation = $this->conversation('Question');
        $conversation->changeUser($other->id, $this->agent);
        $this->mailbox->users()->detach($other->id);

        $mailboxes = $this->result('Mailbox/get', ['ids' => null])['list'];
        $this->assertSame([(string) $this->mailbox->id], array_column($mailboxes, 'id'));
        $this->assertSame('Support', $mailboxes[0]['name']);
        $this->assertNotEmpty($mailboxes[0]['accent']);
        // The list's heading: muted for the user, and its settings' link.
        $this->assertSame([false, false], [$mailboxes[0]['isMuted'], $mailboxes[0]['maySeeSettings']]);
        $this->assertArrayHasKey((string) $this->mailbox->id, $this->result('Mailbox/set', ['update' => [(string) $this->mailbox->id => ['isMuted' => true]]])['updated']);
        // The user's mailbox settings are cached for a request (App\MailboxUser).
        \Cache::driver('array')->flush();
        $this->assertTrue($this->result('Mailbox/get', ['ids' => [(string) $this->mailbox->id], 'properties' => ['isMuted']])['list'][0]['isMuted']);
        $this->assertTrue($this->result('Mailbox/get', ['ids' => [(string) $this->mailbox->id], 'properties' => ['maySeeSettings']], $this->createAdmin())['list'][0]['maySeeSettings']);
        $this->assertSame([(string) $private->id], $this->result('Mailbox/get', ['ids' => [(string) $private->id]])['notFound']);

        $users = collect($this->result('User/get', ['ids' => null])['list'])->keyBy('id');
        $this->assertTrue($users->has((string) $this->agent->id));
        $this->assertFalse($users->has((string) $stranger->id), 'Not of their mailboxes.');
        $this->assertFalse($users->has((string) $other->id));
        $assignee = $this->result('User/get', ['ids' => [(string) $other->id, (string) $stranger->id]]);
        $this->assertSame([['id' => (string) $other->id, 'name' => 'Sam Agent', 'firstName' => 'Sam', 'initials' => 'SA', 'photoUrl' => null]], $assignee['list'], 'An assignee without access now.');
        $this->assertSame([(string) $stranger->id], $assignee['notFound']);
        $this->assertSame($users->count(), count($this->result('User/get', [])['list']), 'No ids: all.');
    }
}
