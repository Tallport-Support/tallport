<?php

namespace Tests\Feature;

use App\Conversation;
use App\ConversationRead;
use App\Folder;
use App\Misc\Sidebar;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Read and unread, per user (App\ConversationRead): unread while someone else has added to a
 * conversation since the user last opened it.
 */
class ConversationReadTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $teammate;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->teammate = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent, $this->teammate]);
    }

    protected function conversation($subject = 'Unread question')
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function unread($conversation, $user)
    {
        return ConversationRead::unreadIds([$conversation], $user) == [$conversation->id];
    }

    public function testOpeningReadsItForThatUserOnly()
    {
        $conversation = $this->conversation();
        $this->assertTrue($this->unread($conversation, $this->agent));

        // Its page alone doesn't read it: the browser says when it's shown (Conversation/open).
        $page = $this->actingAs($this->agent)->get($conversation->url())->assertOk();
        $this->assertTrue($this->unread($conversation, $this->agent));
        $this->inboxData($page);
        $this->assertFalse($this->unread($conversation, $this->agent));
        $this->assertTrue($this->unread($conversation, $this->teammate));

        $open = fn () => $this->result('Conversation/open', ['id' => (string) $conversation->id], $this->teammate);
        // It was unread: the browser's local inbox syncs (the sidebar's counts with it).
        $this->assertTrue($open()['wasUnread']);
        $this->assertFalse($this->unread($conversation, $this->teammate));
        $this->assertFalse($open()['wasUnread']);
    }

    public function testOwnRepliesAndEventsDontMakeItUnread()
    {
        $conversation = $this->conversation();
        ConversationRead::markRead($conversation->id, $this->agent);
        ConversationRead::markRead($conversation->id, $this->teammate);

        $conversation->createUserThread($this->agent, 'On its way.');
        $conversation->changeStatus(Conversation::STATUS_PENDING, $this->agent);
        $this->assertSame(Thread::TYPE_LINEITEM, (int) $conversation->threads()->orderBy('id', 'desc')->value('type'));
        $this->assertFalse($this->unread($conversation, $this->agent));
        // A teammate's reply is new to them.
        $this->assertTrue($this->unread($conversation, $this->teammate));

        $conversation->createUserThread($this->teammate, 'Checked the warehouse.', ['type' => Thread::TYPE_NOTE]);
        $this->assertTrue($this->unread($conversation, $this->agent));
    }

    public function testWhatCameBeforeIsRead()
    {
        $conversation = $this->conversation();
        \Option::set(ConversationRead::OPTION_READ_UP_TO, (int) Thread::max('id'));

        $this->assertFalse($this->unread($conversation, $this->agent));
        $this->assertSame([], ConversationRead::unreadMessageCounts($this->agent)->all());
    }

    /**
     * The sidebar counts unread conversations, not their messages: several new ones in a row (a
     * chat's) count once.
     */
    public function testSidebarCountsUnreadConversationsForEachUserAndMailbox()
    {
        $conversation = $this->conversation();
        $unassigned = $this->mailbox->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        ConversationRead::markRead($conversation->id, $this->agent);

        $conversation->createUserThread($this->teammate, 'First update.');
        $conversation->createUserThread($this->teammate, 'Second update.');
        $this->assertSame(1, Sidebar::unreadCounts($this->agent)['folders'][$unassigned->id]);
        $this->assertSame(1, Sidebar::unreadCounts($this->teammate)['folders'][$unassigned->id], 'Unread for the teammate by the customer\'s message, not their own replies.');
        $this->assertSame(2, (int) ConversationRead::unreadMessageCounts($this->agent)->first()->unread_count);

        $second_mailbox = $this->createMailbox([$this->agent]);
        $this->receiveEmail($second_mailbox, $this->makeEmail([
            'from' => 'other@customer.example.org', 'to' => $second_mailbox->email, 'subject' => 'Other question',
        ]));
        $counts = Sidebar::unreadCounts($this->agent);
        $this->assertSame(2, $counts['folders'][-Folder::TYPE_UNASSIGNED]);
        $this->assertSame(1, $counts['mailboxes'][$this->mailbox->id]);
        $this->assertSame(1, $counts['mailboxes'][$second_mailbox->id]);

        // The sidebar's, drawn by the browser (js/app/sidebar.js).
        $sidebar = $this->sidebarData($this->actingAs($this->agent)->get('/?dashboard=1')->assertOk());
        $this->assertSame(1, $sidebar['counts']['folders'][$unassigned->id]);
        $this->assertSame(2, $sidebar['counts']['folders'][-Folder::TYPE_UNASSIGNED]);

        $this->result('Conversation/open', ['id' => (string) $conversation->id], $this->agent);
        $this->assertSame(0, Sidebar::unreadCounts($this->agent)['folders'][$unassigned->id]);
        ConversationRead::markUnread($conversation->id, $this->agent);
        $this->assertSame(1, Sidebar::unreadCounts($this->agent)['folders'][$unassigned->id], 'Marked unread: counted again.');
    }

    public function testSidebarMovesUnreadMessagesWithTheirConversation()
    {
        $conversation = $this->conversation();
        $folder_ids = $this->mailbox->folders()->whereIn('type', [Folder::TYPE_UNASSIGNED, Folder::TYPE_MINE, Folder::TYPE_ASSIGNED, Folder::TYPE_STARRED, Folder::TYPE_CLOSED, Folder::TYPE_DELETED])->get()
            ->filter(fn ($folder) => !$folder->user_id || $folder->user_id == $this->agent->id)
            ->pluck('id', 'type');

        $conversation->changeUser($this->agent->id, $this->agent);
        $counts = Sidebar::unreadCounts($this->agent);
        $this->assertSame(0, $counts['folders'][$folder_ids[Folder::TYPE_UNASSIGNED]]);
        $this->assertSame(1, $counts['folders'][$folder_ids[Folder::TYPE_MINE]]);
        $this->assertSame(0, $counts['folders'][$folder_ids[Folder::TYPE_ASSIGNED]]);

        $conversation->star($this->agent);
        $this->assertSame(1, Sidebar::unreadCounts($this->agent)['folders'][$folder_ids[Folder::TYPE_STARRED]]);

        $conversation->changeStatus(Conversation::STATUS_CLOSED, $this->agent);
        $counts = Sidebar::unreadCounts($this->agent);
        $this->assertSame(0, $counts['folders'][$folder_ids[Folder::TYPE_MINE]]);
        $this->assertSame(1, $counts['folders'][$folder_ids[Folder::TYPE_CLOSED]]);
        $this->assertSame(1, $counts['mailboxes'][$this->mailbox->id]);

        $conversation->deleteToFolder($this->agent);
        $counts = Sidebar::unreadCounts($this->agent);
        $this->assertSame(0, $counts['folders'][$folder_ids[Folder::TYPE_CLOSED]]);
        $this->assertSame(1, $counts['folders'][$folder_ids[Folder::TYPE_DELETED]]);
        $this->assertSame(1, $counts['folders'][$folder_ids[Folder::TYPE_STARRED]], 'The mailbox Starred list includes deleted conversations.');
        // An unread folder stays visible before background totals catch up (js/app/sidebar.js: its count shows it).
        Folder::whereKey($folder_ids[Folder::TYPE_DELETED])->update(['total_count' => 0]);
        $sidebar = $this->sidebarData($this->actingAs($this->agent)->get('/?dashboard=1')->assertOk());
        $deleted = collect($sidebar['mailboxes'][0]['folders'])->firstWhere('id', (string) $folder_ids[Folder::TYPE_DELETED]);
        $this->assertSame([true, 0, 1], [$deleted['hideEmpty'], $deleted['total'], $sidebar['counts']['folders'][$folder_ids[Folder::TYPE_DELETED]]]);
    }

    /**
     * Conversations assigned to someone else don't concern the user: no folder (nor the mailbox)
     * counts them, until they're assigned to the user or to nobody.
     */
    public function testOthersConversationsAreNotCounted()
    {
        $conversation = $this->conversation();
        $conversation->star($this->agent);
        $conversation->changeUser($this->teammate->id, $this->teammate);
        foreach ([Conversation::STATUS_ACTIVE, Conversation::STATUS_CLOSED] as $status) {
            $conversation->changeStatus($status, $this->teammate);
            $counts = Sidebar::unreadCounts($this->agent);
            $this->assertSame(0, array_sum($counts['folders']), 'Status '.$status);
            $this->assertSame(0, $counts['mailboxes'][$this->mailbox->id]);
        }
        $conversation->deleteToFolder($this->teammate);
        $this->assertSame(0, array_sum(Sidebar::unreadCounts($this->agent)['folders']));

        // Unassigned again: counted.
        $other = $this->conversation('Another question');
        $other->changeUser($this->teammate->id, $this->teammate);
        $this->assertSame(0, Sidebar::unreadCounts($this->agent)['mailboxes'][$this->mailbox->id]);
        $other->changeUser(-1, $this->teammate);
        $this->assertGreaterThan(0, Sidebar::unreadCounts($this->agent)['mailboxes'][$this->mailbox->id]);
    }

    /**
     * With nothing unread, a dot where active conversations for the user (theirs or nobody's)
     * are all read: not for pending ones, nor for someone else's.
     */
    public function testDotForReadActiveConversationsForTheUser()
    {
        $folders = $this->mailbox->folders()->get()->filter(fn ($folder) => !$folder->user_id || $folder->user_id == $this->agent->id)->pluck('id', 'type');
        $conversation = $this->conversation();
        $for_you = fn () => Sidebar::unreadCounts($this->agent)['for_you'];

        // Unread: the count, and the dot's place taken.
        $this->assertSame(1, Sidebar::unreadCounts($this->agent)['folders'][$folders[Folder::TYPE_UNASSIGNED]]);
        ConversationRead::markRead([$conversation->id], $this->agent);
        $this->assertTrue($for_you()['folders'][$folders[Folder::TYPE_UNASSIGNED]]);
        $this->assertTrue($for_you()['mailboxes'][$this->mailbox->id]);
        $sidebar = $this->sidebarData($this->actingAs($this->agent)->get('/?dashboard=1'));
        $this->assertSame(0, $sidebar['counts']['folders'][$folders[Folder::TYPE_UNASSIGNED]]);
        $this->assertTrue($sidebar['counts']['for_you']['folders'][$folders[Folder::TYPE_UNASSIGNED]]);

        $conversation->changeUser($this->agent->id, $this->agent);
        $this->assertArrayHasKey($folders[Folder::TYPE_MINE], $for_you()['folders']);
        $this->assertArrayNotHasKey($folders[Folder::TYPE_UNASSIGNED], $for_you()['folders']);
        $conversation->star($this->agent);
        $this->assertArrayHasKey($folders[Folder::TYPE_STARRED], $for_you()['folders']);

        // Someone else's, or pending: no dot.
        $conversation->changeUser($this->teammate->id, $this->agent);
        $this->assertSame([], $for_you()['folders']);
        $this->assertSame([], $for_you()['mailboxes']);
        $conversation->changeUser(-1, $this->agent);
        $conversation->changeStatus(Conversation::STATUS_PENDING, $this->agent);
        $this->assertSame([], $for_you()['folders']);
    }

    /**
     * Sent is a record of what the user did, not work waiting: never a dot. All Mailboxes'
     * other folders follow their mailboxes'.
     */
    public function testNoDotForSent()
    {
        $this->createMailbox([$this->agent]);
        $conversation = $this->conversation();
        $this->sendReply($this->agent, ['conversation_id' => $conversation->id, 'mailbox_id' => $this->mailbox->id, 'body' => '<p>On it.</p>', 'status' => Conversation::STATUS_ACTIVE, 'user_id' => -1]);
        ConversationRead::markRead([$conversation->id], $this->agent);

        $for_you = Sidebar::unreadCounts($this->agent)['for_you']['folders'];
        $this->assertArrayHasKey(-Folder::TYPE_UNASSIGNED, $for_you);
        $this->assertArrayNotHasKey(-\App\Misc\AllMailboxes::TYPE_SENT, $for_you);
    }

    public function testStarredDraftsAndSentCountUnreadMessagesWithoutDuplicatingTheMailboxTotal()
    {
        $this->createMailbox([$this->agent]);
        $conversation = $this->conversation();
        $conversation->createUserThread($this->agent, 'My reply.');
        ConversationRead::markRead($conversation->id, $this->agent);
        $conversation->createUserThread($this->teammate, 'New note.', ['type' => Thread::TYPE_NOTE]);
        $conversation->star($this->agent);
        $conversation->addToFolder(Folder::TYPE_DRAFTS);

        $starred = $this->mailbox->folders()->where('type', Folder::TYPE_STARRED)->where('user_id', $this->agent->id)->first();
        $drafts = $this->mailbox->folders()->where('type', Folder::TYPE_DRAFTS)->first();
        $counts = Sidebar::unreadCounts($this->agent);

        $this->assertSame(1, $counts['folders'][$starred->id]);
        $this->assertSame(1, $counts['folders'][$drafts->id]);
        $this->assertSame(1, $counts['folders'][-Folder::TYPE_STARRED]);
        $this->assertSame(1, $counts['folders'][-Folder::TYPE_DRAFTS]);
        $this->assertSame(1, $counts['folders'][-\App\Misc\AllMailboxes::TYPE_SENT]);
        $this->assertSame(1, $counts['mailboxes'][$this->mailbox->id]);

        $conversation->deleteToFolder($this->agent);
        $counts = Sidebar::unreadCounts($this->agent);
        $this->assertSame(1, $counts['folders'][$starred->id]);
        $this->assertSame(0, $counts['folders'][-Folder::TYPE_STARRED], 'All Mailboxes Starred excludes deleted conversations.');
    }

    /**
     * Mark as Read and Unread (the list's menus: keyword $seen). Unread stays until the
     * conversation is opened again.
     */
    public function testMarkAsReadAndUnread()
    {
        $first = $this->conversation('First question');
        $second = $this->conversation('Second question');
        $seen = fn ($seen, $user = null) => $this->result('Conversation/set', ['update' => [
            (string) $first->id => ['keywords/$seen' => $seen], (string) $second->id => ['keywords/$seen' => $seen],
        ]], $user);

        $seen(true);
        $this->assertFalse($this->unread($first, $this->agent));
        $this->assertFalse($this->unread($second, $this->agent));

        $seen(false);
        $this->assertTrue($this->unread($first, $this->agent));
        $this->assertTrue($this->unread($second, $this->agent), 'Nothing new, still unread.');

        $this->result('Conversation/open', ['id' => (string) $first->id], $this->agent);
        $this->assertFalse($this->unread($first, $this->agent));

        // Only conversations the user may see.
        $outsider = $this->createUser();
        $this->assertSame('notFound', $seen(true, $outsider)['notUpdated'][(string) $second->id]['type']);
        $this->assertSame(0, ConversationRead::where('user_id', $outsider->id)->count());
    }

    public function testReadsGoWithTheirConversationOrUser()
    {
        $conversation = $this->conversation();
        ConversationRead::markRead($conversation->id, $this->agent);
        ConversationRead::markRead($conversation->id, $this->teammate);

        $this->teammate->delete();
        $this->assertSame(1, ConversationRead::where('conversation_id', $conversation->id)->count());

        Conversation::deleteConversationsForever([$conversation->id]);
        $this->assertSame(0, ConversationRead::where('conversation_id', $conversation->id)->count());
    }
}
