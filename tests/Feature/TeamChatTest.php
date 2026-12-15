<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Events\RealtimeTeamMessage;
use App\Jmap\Blobs;
use App\Jmap\Session;
use App\Notifications\TeamMentionNotification;
use App\TeamMessage;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A mailbox's team chat: one room for the users who can see the mailbox, with
 * unread counts in the sidebar, mentions as notifications and links to
 * conversations. The browser draws it (js/app/teamchat.js) from the API's
 * TeamRoom and TeamMessage.
 */
class TeamChatTest extends FeatureTestCase
{
    use CallsJmap;

    protected $ann;
    protected $bob;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ann = $this->createUser(['first_name' => 'Ann', 'last_name' => 'Lee']);
        $this->bob = $this->createUser(['first_name' => 'Bob', 'last_name' => 'Ray']);
        $this->mailbox = $this->createMailbox([$this->ann, $this->bob]);
    }

    public function testTheRoomIsForThoseWhoSeeTheMailbox()
    {
        $id = (string) $this->mailbox->id;
        // Drawn in the browser (js/app/teamchat.js).
        $this->asks($this->actingAs($this->ann)->get(route('mailboxes.team_chat', ['id' => $id])), []);
        $config = \App\Misc\BrowserApp::config($this->ann);
        $this->assertSame(['first' => 60, 'window' => \App\Jmap\Types\TeamMessages::WINDOW, 'page' => 100, 'maxFileSize' => Blobs::maxSize(), 'current' => ['id' => $id, 'name' => 'Support']], $config['team_chat']);
        $this->assertNull(\App\Misc\BrowserApp::config($this->createUser())['team_chat']['current'], 'No mailbox: no room.');
        $this->assertSame([route('team_chat'), route('mailboxes.team_chat', ['id' => ':id'])], [$config['urls']['chat'], $config['urls']['team_chat']]);

        $room = $this->result('TeamRoom/get', ['ids' => [$id]], $this->ann)['list'][0];
        $this->assertSame(['Support', 0, null], [$room['name'], $room['unread'], $room['lastReadId']]);
        $this->assertSame([['Ann Lee', 'Ann', 'Ann'], ['Bob Ray', 'Bob', 'Bob']], array_map(fn ($member) => [$member['name'], $member['firstName'], $member['mentionName']], $room['members']));
        $this->assertSame([], $room['recentFiles']);

        $message = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Hello']);
        $outsider = $this->createUser();
        $this->actingAs($outsider)->get(route('mailboxes.team_chat', ['id' => $id]))->assertForbidden();
        $this->assertSame([$id], $this->result('TeamRoom/get', ['ids' => [$id]], $outsider)['notFound']);
        $this->assertSame([], $this->result('TeamMessage/query', ['filter' => ['mailboxId' => $id]], $outsider)['ids']);
        $this->assertSame([(string) $message->id], $this->result('TeamMessage/get', ['ids' => [(string) $message->id]], $outsider)['notFound']);
        $refused = $this->result('TeamMessage/set', ['create' => ['m' => ['mailboxId' => $id, 'body' => 'Hi']]], $outsider)['notCreated']['m'];
        $this->assertSame(['invalidProperties', ['mailboxId']], [$refused['type'], $refused['properties']]);
    }

    public function testTeamChatOpensTheRoomChosenLast()
    {
        $billing = $this->createMailbox([$this->ann, $this->bob], ['name' => 'Billing']);
        TeamMessage::create(['mailbox_id' => $billing->id, 'user_id' => $this->bob->id, 'body' => 'Invoice?']);
        $first = TeamMessage::roomFor($this->ann);

        $this->actingAs($this->ann)->get(route('team_chat'))->assertRedirect(route('mailboxes.team_chat', ['id' => $first->id]));

        // One entry in the sidebar, current in any room (read once the browser shows it); the switcher lists the rooms with their unread messages.
        $sidebar = $this->sidebarData($this->get(route('mailboxes.team_chat', ['id' => $billing->id]))->assertOk());
        $this->assertSame([1, route('team_chat')], [$sidebar['teamUnread'], $sidebar['current']]);
        $rooms = $this->result('TeamRoom/get', ['ids' => null, 'properties' => ['name', 'unread']], $this->ann)['list'];
        $this->assertEqualsCanonicalizing([['Support', 0], ['Billing', 1]], array_map(fn ($room) => [$room['name'], $room['unread']], $rooms));
        $this->assertSame(['id', 'name', 'unread'], array_keys($rooms[0]));

        // A room opened (js/app/teamchat.js): the API makes it the one Team Chat opens.
        $this->result('TeamRoom/set', ['update' => [(string) $billing->id => ['isCurrent' => true]]], $this->ann);
        $this->assertSame($billing->id, $this->ann->fresh()->team_chat_mailbox_id);
        $this->assertSame(['id' => (string) $billing->id, 'name' => 'Billing'], \App\Misc\BrowserApp::config($this->ann->fresh())['team_chat']['current']);
        $this->get(route('team_chat'))->assertRedirect(route('mailboxes.team_chat', ['id' => $billing->id]));
        $current = fn () => array_column($this->result('TeamRoom/get', ['ids' => null, 'properties' => ['isCurrent']], $this->ann)['list'], 'isCurrent', 'id');
        $this->assertEquals([(string) $this->mailbox->id => false, (string) $billing->id => true], $current());
        $support = (string) $this->mailbox->id;
        $this->assertSame([$support => null], $this->result('TeamRoom/set', ['update' => [$support => ['isCurrent' => true]]], $this->ann)['updated']);
        $this->assertEquals([$support => true, (string) $billing->id => false], $current());
        $this->get(route('team_chat'))->assertRedirect(route('mailboxes.team_chat', ['id' => $support]));
        $refused = $this->result('TeamRoom/set', ['update' => [(string) $billing->id => ['isCurrent' => false]]], $this->ann)['notUpdated'][(string) $billing->id];
        $this->assertSame(['invalidProperties', ['isCurrent']], [$refused['type'], $refused['properties']]);
        $this->assertSame($this->mailbox->id, $this->ann->fresh()->team_chat_mailbox_id);

        // One mailbox: one room (no switcher).
        $solo = $this->createUser();
        $this->createMailbox([$solo]);
        $this->actingAs($solo)->followingRedirects()->get(route('team_chat'))->assertOk();
        $this->assertCount(1, $this->result('TeamRoom/get', ['ids' => null], $solo)['list']);
    }

    public function testPinnedMessagesForEveryone()
    {
        \Event::fake([RealtimeTeamMessage::class]);
        $first = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Deploy at 5.']);
        $second = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'The VPN key is in the vault.']);
        $id = (string) $second->id;

        $this->assertSame([$id => null], $this->result('TeamMessage/set', ['update' => [$id => ['isPinned' => true]]], $this->bob)['updated']);
        $this->assertSame($this->bob->id, $second->fresh()->pinned_by_user_id);
        \Event::assertDispatched(RealtimeTeamMessage::class);

        // Pinned for everyone: the details list it.
        $this->assertTrue($this->result('TeamMessage/get', ['ids' => [$id]], $this->ann)['list'][0]['isPinned']);
        $this->assertSame([$id], $this->result('TeamMessage/query', ['filter' => ['mailboxId' => (string) $this->mailbox->id, 'isPinned' => true]], $this->ann)['ids']);
        $this->assertSame([(string) $first->id], $this->result('TeamMessage/query', ['filter' => ['mailboxId' => (string) $this->mailbox->id, 'isPinned' => false]], $this->ann)['ids']);

        $this->result('TeamMessage/set', ['update' => [$id => ['isPinned' => false]]], $this->ann);
        $this->assertNull($second->fresh()->pinned_at);
        $refused = $this->result('TeamMessage/set', ['update' => [$id => ['body' => 'Changed']]], $this->ann)['notUpdated'][$id];
        $this->assertSame('invalidProperties', $refused['type']);
        $this->assertSame('The VPN key is in the vault.', $second->fresh()->body);
    }

    public function testOlderMessagesAndPinsOpenInABoundedWindow()
    {
        $old = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'historic-exclusive', 'pinned_at' => now()]);
        $rows = [];
        for ($i = 1; $i < 620; $i++) {
            $rows[] = [
                'mailbox_id' => $this->mailbox->id,
                'user_id' => $this->ann->id,
                'body' => \Crypt::encryptString($i == 619 ? 'latest-exclusive' : 'Middle '.$i),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        \DB::table('team_messages')->insert($rows);
        $all = TeamMessage::where('mailbox_id', $this->mailbox->id)->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $query = fn ($arguments) => $this->result('TeamMessage/query', ['filter' => ['mailboxId' => (string) $this->mailbox->id], 'calculateTotal' => true] + $arguments, $this->bob);

        // The newest window: from the end.
        $newest = $query(['position' => -300, 'limit' => 300]);
        $this->assertSame([320, 620, array_slice($all, 320)], [$newest['position'], $newest['total'], $newest['ids']]);
        $this->assertSame('latest-exclusive', $this->result('TeamMessage/get', ['ids' => [end($all)]], $this->bob)['list'][0]['body']);
        // Older: a page back, then the first.
        $this->assertSame(array_slice($all, 220, 300), $query(['position' => 220, 'limit' => 300])['ids']);
        $this->assertSame($old->id, (int) $query(['position' => 0, 'limit' => 300])['ids'][0]);
        // Around a pinned message (and never more than a window).
        $around = $query(['anchor' => (string) $old->id, 'anchorOffset' => -150, 'limit' => 300]);
        $this->assertSame([0, (string) $old->id, 300], [$around['position'], $around['ids'][0], count($around['ids'])]);
        $this->assertSame([469, 151], [$query(['anchor' => end($all), 'anchorOffset' => -150])['position'], count($query(['anchor' => end($all), 'anchorOffset' => -150])['ids'])]);
        $this->assertSame([300, 300], [$query(['limit' => 1000])['limit'], count($query(['limit' => 1000])['ids'])]);
        $this->assertSame('unsupportedSort', $this->failure('TeamMessage/query', ['filter' => ['mailboxId' => (string) $this->mailbox->id], 'sort' => [['property' => 'createdAt', 'isAscending' => false]]], $this->bob));
        $this->assertSame('unsupportedFilter', $this->failure('TeamMessage/query', ['filter' => ['text' => 'x']], $this->bob));
    }

    public function testAnotherMailboxsMessagesStayOutOfReach()
    {
        $other = $this->createMailbox([$this->ann]);
        $foreign = TeamMessage::create(['mailbox_id' => $other->id, 'user_id' => $this->ann->id, 'body' => 'private message', 'pinned_at' => now()]);
        $id = (string) $foreign->id;
        $own = (string) $this->mailbox->id;

        $this->assertSame('anchorNotFound', $this->failure('TeamMessage/query', ['filter' => ['mailboxId' => $own], 'anchor' => $id], $this->bob));
        $this->assertSame([$id], $this->result('TeamMessage/get', ['ids' => [$id]], $this->bob)['notFound']);
        $this->assertSame('notFound', $this->result('TeamMessage/set', ['update' => [$id => ['isPinned' => false]]], $this->bob)['notUpdated'][$id]['type']);
        $this->assertNotNull($foreign->fresh()->pinned_at);
        $refused = $this->result('TeamRoom/set', ['update' => [$own => ['lastReadId' => $id]]], $this->bob)['notUpdated'][$own];
        $this->assertSame(['invalidProperties', ['lastReadId']], [$refused['type'], $refused['properties']]);
        $this->assertSame('notFound', $this->result('TeamRoom/set', ['update' => [(string) $other->id => ['lastReadId' => $id]]], $this->bob)['notUpdated'][(string) $other->id]['type']);
    }

    public function testNewMessagesStayUnreadUntilReadInTheRoom()
    {
        $first = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => '@Bob first']);
        $second = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => '@Bob second']);
        $this->bob->notify(new TeamMentionNotification($first));
        $this->bob->notify(new TeamMentionNotification($second));
        $room = (string) $this->mailbox->id;
        $read = fn ($message) => $this->result('TeamRoom/set', ['update' => [$room => ['lastReadId' => (string) $message->id]]], $this->bob);
        $unread = fn () => $this->result('TeamRoom/get', ['ids' => [$room], 'properties' => ['unread', 'lastReadId']], $this->bob)['list'][0];

        $this->assertSame(['id' => $room, 'unread' => 2, 'lastReadId' => null], $unread());
        $this->assertSame([$room => null], $read($first)['updated']);
        $this->assertSame(['id' => $room, 'unread' => 1, 'lastReadId' => (string) $first->id], $unread());
        $this->assertSame([$second->id], $this->bob->unreadNotifications()->get()->pluck('data.team_message_id')->all());
        $read($second);
        // The marker doesn't move back.
        $read($first);
        $this->assertSame(['id' => $room, 'unread' => 0, 'lastReadId' => (string) $second->id], $unread());
        $this->assertSame(0, $this->bob->unreadNotifications()->count());
        $this->assertSame('invalidProperties', $this->result('TeamRoom/set', ['update' => [$room => ['unread' => 0]]], $this->bob)['notUpdated'][$room]['type']);
        $this->assertSame('invalidArguments', $this->failure('TeamRoom/set', ['create' => ['r' => ['name' => 'Lounge']]], $this->bob));
    }

    public function testMessagesAreStoredEncrypted()
    {
        $created = $this->send($this->ann, 'The refund went out.')['created']['m'];
        $this->assertSame(['The refund went out.', 'The refund went out.', 'Ann Lee', (string) $this->ann->id, false, []], [
            $created['body'], $created['bodyHtml'], $created['author']['name'], $created['userId'], $created['isPinned'], $created['attachments'],
        ]);

        $stored = \DB::table('team_messages')->where('mailbox_id', $this->mailbox->id)->value('body');
        $this->assertStringNotContainsString('refund', $stored);
        $this->assertSame('The refund went out.', TeamMessage::where('mailbox_id', $this->mailbox->id)->first()->body);
    }

    public function testUnreadCounts()
    {
        $read = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Morning.']);
        TeamMessage::markRead($this->mailbox->id, $this->bob->id);
        TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Anyone on #42?']);
        TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Never mind.']);

        // Others' messages count, not one's own.
        $this->assertSame([$this->mailbox->id => 2], TeamMessage::unreadCounts($this->bob, [$this->mailbox->id]));
        $this->assertSame([], TeamMessage::unreadCounts($this->ann, [$this->mailbox->id]));
        $this->assertSame(2, $this->sidebarData($this->actingAs($this->bob)->get($this->mailbox->url())->assertOk())['teamUnread']);

        // Opening the room: the browser puts "New" after the last one read.
        $room = $this->result('TeamRoom/get', ['ids' => [(string) $this->mailbox->id]], $this->bob)['list'][0];
        $this->assertSame([2, (string) $read->id], [$room['unread'], $room['lastReadId']]);
    }

    public function testTheNewestUnreadMessageShowsBesideTheLogo()
    {
        $billing = $this->createMailbox([$this->ann, $this->bob], ['name' => 'Billing']);
        $closed = $this->createMailbox([$this->ann], ['name' => 'Closed']);
        $write = fn ($mailbox, $user, $body) => TeamMessage::create(['mailbox_id' => $mailbox->id, 'user_id' => $user->id, 'body' => $body]);
        // As the page (js/app/sidebar.js) and the API have it.
        $newest = fn () => $this->sidebarData($this->actingAs($this->bob)->get($this->mailbox->url())->assertOk())['teamNewest'];
        $texts = fn () => array_map(fn ($room) => $room['newestUnread']['text'] ?? null, array_column($this->result('TeamRoom/get', ['ids' => null, 'properties' => ['name', 'newestUnread']], $this->bob)['list'], null, 'name'));
        $this->assertNull($newest());

        $write($billing, $this->ann, "Can someone\ntake the  refund?");
        $write($this->mailbox, $this->ann, 'Morning.');
        $write($this->mailbox, $this->ann, str_repeat('long ', 100));
        $last = $write($billing, $this->ann, "Never\n\n mind.");
        // One's own, and a room they can't open.
        $write($this->mailbox, $this->bob, 'Hi!');
        $write($closed, $this->ann, 'Between us.');

        $this->assertSame(['id' => (string) $last->id, 'mailboxId' => (string) $billing->id, 'mailboxName' => 'Billing', 'author' => 'Ann', 'text' => 'Never mind.'], $newest());
        $this->assertEquals(['Billing' => 'Never mind.', 'Support' => trim(str_repeat('long ', 60)).'…'], $texts());

        // Muted: not shown there, still counted. Read: the next newest.
        $this->result('Mailbox/set', ['update' => [(string) $billing->id => ['isMuted' => true]]], $this->bob);
        $this->assertSame((string) $this->mailbox->id, $newest()['mailboxId']);
        $this->assertEquals(['Billing' => null, 'Support' => trim(str_repeat('long ', 60)).'…'], $texts());
        $this->assertSame(4, TeamMessage::unreadTotal($this->bob));
        TeamMessage::markRead($this->mailbox->id, $this->bob->id);
        $this->assertNull($newest());

        // Only a file: its name.
        \Storage::fake(Blobs::DISK);
        \Storage::fake(Attachment::getDiskName());
        $this->send($this->ann, '', [['blobId' => $this->upload($this->ann, 'hello')->json()['blobId'], 'name' => 'notes.txt']]);
        $this->assertSame('notes.txt', $newest()['text']);
    }

    public function testRetentionDeletesOldMessagesWithTheirFiles()
    {
        \Storage::fake(Attachment::getDiskName());
        $old = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Long ago']);
        $old->created_at = now()->subMonths(13);
        $old->save();
        $file = Attachment::create('old.txt', 'text/plain', null, \Crypt::encryptString('x'), null, false, null, $this->ann->id);
        $file->team_message_id = $old->id;
        $file->save();
        $recent = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Recent']);

        \Option::set('retention_enabled', true);
        $this->assertSame(1, \App\Retention\Retention::run(true)['team_chat']);
        $this->assertSame(1, \App\Retention\Retention::run()['team_chat']);
        $this->assertSame([$recent->id], TeamMessage::where('mailbox_id', $this->mailbox->id)->pluck('id')->all());
        $this->assertNull(Attachment::find($file->id));
        \Storage::disk(Attachment::getDiskName())->assertMissing($file->getStorageFilePath());
    }

    public function testLinksAndMentions()
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Broken zipper']));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $other = Conversation::where('mailbox_id', '!=', $this->mailbox->id)->value('number') ?: 999999;
        $members = TeamMessage::members($this->mailbox);

        $html = TeamMessage::html("#{$conversation->number} and #{$other} for @bob, not @nobody <b>", $this->mailbox, $this->ann, $members);
        $this->assertStringContainsString('<a href="'.e($conversation->url()).'" title="Broken zipper">#'.$conversation->number.'</a>', $html);
        $this->assertStringContainsString(' #'.$other.' ', $html);
        $this->assertStringContainsString('<strong class="team-mention">@bob</strong>', $html);
        $this->assertStringContainsString('@nobody &lt;b&gt;', $html);
        $this->assertSame([$this->bob->id], TeamMessage::mentioned('hi @Bob. Mail @ann@example.org', $members)->pluck('id')->all());

        // As the API gives it.
        $message = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->bob->id, 'body' => "See #{$conversation->number}, @Ann"]);
        $this->assertSame(TeamMessage::html($message->body, $this->mailbox, $this->ann, $members), $this->result('TeamMessage/get', ['ids' => [(string) $message->id]], $this->ann)['list'][0]['bodyHtml']);
    }

    public function testAMentionNotifiesUntilTheRoomIsRead()
    {
        $created = $this->send($this->ann, '@Bob can you take this?')['created']['m'];

        $notification = $this->bob->unreadNotifications()->first();
        $this->assertSame(TeamMentionNotification::class, $notification->type);
        $this->assertCount(0, $this->ann->unreadNotifications()->get());
        $mention = $this->result('Notification/get', ['ids' => [$notification->id]], $this->bob)['list'][0];
        $this->assertSame(['mention', 'Ann Lee mentioned you in Support Team Chat', 'Ann Lee', (string) $this->mailbox->id, null, false], [
            $mention['kind'], $mention['text'], $mention['personName'], $mention['mailboxId'], $mention['conversationId'], $mention['isRead'],
        ]);
        $this->assertSame('@Bob can you take this?', $mention['preview']);
        // The writer has read the room.
        $this->assertSame([], TeamMessage::unreadCounts($this->ann, [$this->mailbox->id]));

        $this->result('TeamRoom/set', ['update' => [(string) $this->mailbox->id => ['lastReadId' => $created['id']]]], $this->bob);
        $this->assertCount(0, $this->bob->unreadNotifications()->get());
    }

    public function testRealtimeCarriesEachUsersUnreadCount()
    {
        $message = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Hello']);
        // The unread messages of all the user's rooms.
        $billing = $this->createMailbox([$this->ann, $this->bob], ['name' => 'Billing']);
        $invoice = TeamMessage::create(['mailbox_id' => $billing->id, 'user_id' => $this->ann->id, 'body' => 'Invoice?']);
        $pushed = RealtimeTeamMessage::push($this->bob, (object) ['mailbox_id' => $this->mailbox->id, 'team_message_id' => $message->id, 'user_id' => $this->ann->id]);
        $this->assertSame(['teamMessage', [
            'mailboxId' => (string) $this->mailbox->id, 'messageId' => (string) $message->id, 'userId' => (string) $this->ann->id, 'unread' => 2,
            'newest' => ['id' => (string) $invoice->id, 'mailboxId' => (string) $billing->id, 'mailboxName' => 'Billing', 'author' => 'Ann', 'text' => 'Invoice?'],
        ]], $pushed);

        $this->assertNull(RealtimeTeamMessage::push($this->createUser(), (object) ['mailbox_id' => $this->mailbox->id]));
    }

    public function testFilesAreSentAndGoWithTheMailbox()
    {
        \Storage::fake(Blobs::DISK);
        \Storage::fake(Attachment::getDiskName());

        $blob = $this->upload($this->ann, 'hello')->assertCreated()->json();
        $this->assertSame([Session::ACCOUNT_ID, 'text/plain', 5], [$blob['accountId'], $blob['type'], $blob['size']]);
        $created = $this->send($this->ann, '', [['blobId' => $blob['blobId'], 'name' => 'notes.txt']])['created']['m'];
        $this->assertSame(['notes.txt', 5, 'text/plain'], [$created['attachments'][0]['name'], $created['attachments'][0]['size'], $created['attachments'][0]['type']]);
        $message = TeamMessage::where('mailbox_id', $this->mailbox->id)->first();
        $attachment = $message->attachments->first();
        $this->assertSame($attachment->url(), $created['attachments'][0]['url']);
        // Used: the upload is gone.
        $this->assertNull(Blobs::get($this->ann, $blob['blobId']));
        $this->assertSame([['notes.txt', 5, 'Ann Lee']], array_map(fn ($file) => [$file['name'], $file['size'], $file['authorName']], $this->result('TeamRoom/get', ['ids' => [(string) $this->mailbox->id]], $this->bob)['list'][0]['recentFiles']));

        // Stored encrypted, sent as it was.
        $this->assertStringNotContainsString('hello', \Storage::disk(Attachment::getDiskName())->get($attachment->getStorageFilePath()));
        $this->get($attachment->url())->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame('hello', $this->get($attachment->url())->getContent());

        $this->mailbox->deleteMailbox();
        $this->assertSame(0, TeamMessage::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertSame(0, Attachment::where('team_message_id', $message->id)->count());
    }

    public function testSvgFileIsSanitizedBeforeEncryption()
    {
        \Storage::fake(Blobs::DISK);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><circle r="5" onload="alert(2)"/></svg>';

        $blob = $this->upload($this->ann, $svg, 'image/svg+xml')->json();
        $this->send($this->ann, '', [['blobId' => $blob['blobId'], 'name' => 'logo.svg']]);

        $attachment = TeamMessage::where('mailbox_id', $this->mailbox->id)->first()->attachments->first();
        $this->assertNotNull($attachment);
        $response = $this->get($attachment->url());
        $response->assertOk();
        $this->assertStringContainsString('<circle', $response->getContent());
        $this->assertStringNotContainsString('script', $response->getContent());
        $this->assertStringNotContainsString('onload', $response->getContent());
    }

    public function testUnsafeSvgDoesNotSendTeamMessage()
    {
        \Storage::fake(Blobs::DISK);
        $svg = '<!DOCTYPE svg [<!ENTITY Tab "#">]><svg xmlns="http://www.w3.org/2000/svg"><a href="&Tab;javascript:alert(1)"/></svg>';

        $blob = $this->upload($this->ann, $svg, 'image/svg+xml')->json();
        $refused = $this->send($this->ann, 'See file', [['blobId' => $blob['blobId'], 'name' => 'unsafe.svg']])['notCreated']['m'];

        $this->assertSame(['invalidProperties', 'Unsupported file type', ['attachments']], [$refused['type'], $refused['description'], $refused['properties']]);
        $this->assertSame(0, TeamMessage::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertSame(0, Attachment::whereNotNull('team_message_id')->count());
    }

    public function testAnAttachmentFailureKeepsTheFilesForRetry()
    {
        \Storage::fake(Blobs::DISK);
        $files = [
            ['blobId' => $this->upload($this->ann, 'a')->json('blobId'), 'name' => 'a.txt'],
            ['blobId' => $this->upload($this->ann, 'b')->json('blobId'), 'name' => 'b.txt'],
        ];
        $created = 0;
        $fail_second_attachment = function () use (&$created) {
            if (++$created == 2) {
                throw new \RuntimeException('Disk write failed');
            }
        };
        \Eventy::addAction('attachment.created', $fail_second_attachment);

        try {
            $response = $this->jmap([['TeamMessage/set', ['create' => ['m' => ['mailboxId' => (string) $this->mailbox->id, 'body' => '@Bob Please check this.', 'attachments' => $files]]], 's']], $this->ann)['s'];
        } finally {
            \Eventy::removeAction('attachment.created', $fail_second_attachment);
        }

        $this->assertSame(['error', ['type' => 'serverFail']], [$response[0], $response[1]]);
        $this->assertSame(0, TeamMessage::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertSame(0, Attachment::whereNotNull('team_message_id')->count());
        $this->assertSame([], Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
        $this->assertSame(0, $this->bob->notifications()->count());
        // Sent again, they go.
        $this->assertSame('a', Blobs::get($this->ann, $files[0]['blobId']));
        $this->assertCount(2, $this->send($this->ann, '@Bob Please check this.', $files)['created']['m']['attachments']);
    }

    /**
     * Uploads: to the account, within the size limit, for their uploader only, until used or a
     * day old. A message has something to send; it isn't deleted.
     */
    public function testUploadsAndWhatIsRefused()
    {
        \Storage::fake(Blobs::DISK);
        $session = $this->actingAs($this->ann)->getJson(route('jmap.session'))->assertOk()->json();
        $this->assertSame(url('/jmap/upload/{accountId}'), $session['uploadUrl']);
        $this->assertSame(20 * 1024 * 1024, $session['capabilities'][Session::CORE]['maxSizeUpload']);

        $this->actingAs($this->ann)->call('POST', route('jmap.upload', ['accountId' => 'other']), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'x')->assertNotFound();
        config(['app.max_message_size' => 1]);
        $this->upload($this->ann, str_repeat('x', 1024 * 1024 + 1))->assertStatus(413)->assertJson(['limit' => 'maxSizeUpload']);
        $this->assertSame([], \Storage::disk(Blobs::DISK)->allFiles());

        $blob = $this->upload($this->ann, 'mine')->json('blobId');
        $refused = $this->send($this->bob, 'Yours?', [['blobId' => $blob, 'name' => 'a.txt']])['notCreated']['m'];
        $this->assertSame('blobNotFound', $refused['type']);
        $this->assertSame(['body'], $this->send($this->ann, '  ')['notCreated']['m']['properties']);
        $this->assertSame(['attachments'], $this->send($this->ann, 'Many', array_fill(0, 11, ['blobId' => $blob, 'name' => 'a.txt']))['notCreated']['m']['properties']);
        $this->assertSame(['body'], $this->send($this->ann, str_repeat('x', 20001))['notCreated']['m']['properties']);
        $refused = $this->result('TeamMessage/set', ['create' => ['m' => ['mailboxId' => (string) $this->mailbox->id, 'body' => 'Hi', 'pinned' => true]]], $this->ann)['notCreated']['m'];
        $this->assertSame(['invalidProperties', ['pinned']], [$refused['type'], $refused['properties']]);
        $message = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $this->ann->id, 'body' => 'Stays']);
        $this->assertSame('forbidden', $this->result('TeamMessage/set', ['destroy' => [(string) $message->id]], $this->ann)['notDestroyed'][(string) $message->id]['type']);
        $this->assertSame(1, TeamMessage::where('mailbox_id', $this->mailbox->id)->count());

        // A day later, an upload nothing used is gone; a newer one stays.
        $this->travel(25)->hours();
        $newer = $this->upload($this->ann, 'newer')->json('blobId');
        touch(\Storage::disk(Blobs::DISK)->path('jmap-blobs/'.$this->ann->id.'/'.$newer), now()->getTimestamp());
        touch(\Storage::disk(Blobs::DISK)->path('jmap-blobs/'.$this->ann->id.'/'.$blob), now()->subHours(25)->getTimestamp());
        Blobs::prune();
        $this->assertNull(Blobs::get($this->ann, $blob));
        $this->assertSame('newer', Blobs::get($this->ann, $newer));
    }

    protected function upload($user, $contents, $type = 'text/plain')
    {
        return $this->actingAs($user)->call('POST', route('jmap.upload', ['accountId' => Session::ACCOUNT_ID]), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $contents);
    }

    protected function send($user, $body, array $attachments = [])
    {
        return $this->result('TeamMessage/set', ['create' => ['m' => ['mailboxId' => (string) $this->mailbox->id, 'body' => $body, 'attachments' => $attachments]]], $user);
    }
}
