<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Misc\AllMailboxes;
use App\Misc\Sidebar;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Another conversation or folder opens in place, run by the browser (public/js/app/navigate.js):
 * what opening it does (Conversation/open) and the mailbox the user works in (Folder/select),
 * without loading the page.
 */
class ConversationOpenInPlaceTest extends FeatureTestCase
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

    protected function conversation($subject, $from)
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => $from, 'to' => $this->mailbox->email, 'subject' => $subject]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    public function testOpeningCountsAsViewed()
    {
        $first = $this->conversation('Broken zipper', 'Casey Customer <casey@customer.example.org>');
        $second = $this->conversation('Lost parcel', 'Sam Shopper <sam@customer.example.org>');
        \DB::table('notifications')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\WebsiteNotification', 'notifiable_id' => $this->agent->id,
            'notifiable_type' => \App\User::class, 'data' => '{}', 'conversation_id' => $second->id, 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $open = fn ($conversation, $folder_id = null) => $this->result('Conversation/open', ['id' => (string) $conversation->id, 'folderId' => $folder_id]);

        // It was unread: the browser's local inbox syncs (the list's dot goes).
        $this->assertSame(['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'id' => (string) $second->id, 'wasUnread' => true], $open($second, (string) $first->folder_id));
        $this->assertSame([], \App\ConversationRead::unreadIds([$second], $this->agent));
        $this->assertFalse($open($second, (string) $first->folder_id)['wasUnread']);
        // Its notifications are read once the answer is sent (the request's end).
        $this->assertSame(0, \DB::table('notifications')->where('conversation_id', $second->id)->whereNull('read_at')->count());
        // The folder it was opened from opens at it again.
        $this->assertSame($second->id, session('folder_conversation.'.$first->folder_id));

        // Without a folder: its own, in the mailbox the user works in (Mine, when it's theirs).
        $first->changeUser($this->agent->id, $this->agent);
        $mine = $this->mailbox->folders()->where('type', Folder::TYPE_MINE)->where('user_id', $this->agent->id)->first();
        $open($first);
        $this->assertSame($first->id, session('folder_conversation.'.$mine->id));

        // Someone else's conversation, or not an ID.
        $other = $this->createMailbox();
        $this->receiveEmail($other, $this->makeEmail(['from' => 'pat@customer.example.org', 'to' => $other->email, 'subject' => 'Not yours']));
        $this->assertSame('notFound', $this->failure('Conversation/open', ['id' => (string) Conversation::where('mailbox_id', $other->id)->first()->id]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/open', ['id' => $second->id]));
    }

    /**
     * Another folder opened in place: its mailbox (or All Mailboxes) is where the user works now
     * (App\Misc\Sidebar), a folder they can't see changes nothing.
     */
    public function testAnotherFolderIsSelected()
    {
        $sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $select = fn ($folder_id) => $this->result('Folder/select', ['id' => (string) $folder_id]);

        $this->assertSame((string) $sales->folders()->first()->id, $select($sales->folders()->first()->id)['id']);
        $this->assertSame($sales->id, Sidebar::scope($this->agent));
        $select(-Folder::TYPE_MINE);
        $this->assertSame(AllMailboxes::MAILBOX_ID, Sidebar::scope($this->agent));

        $this->assertSame('notFound', $this->failure('Folder/select', ['id' => (string) $this->createMailbox()->folders()->first()->id]));
        $this->assertSame('notFound', $this->failure('Folder/select', ['id' => null]));
        $this->assertSame(AllMailboxes::MAILBOX_ID, Sidebar::scope($this->agent));
    }

    /**
     * An empty folder's page has the places the browser draws the conversation's parts in, so another
     * folder or a conversation opens there in place.
     */
    public function testAnEmptyFoldersPageOpensInPlace()
    {
        $this->conversation('Broken zipper', 'casey@customer.example.org');
        $closed_folder = $this->mailbox->folders()->where('type', Folder::TYPE_CLOSED)->first();

        $this->actingAs($this->agent)->get($closed_folder->url($this->mailbox->id))->assertOk()
            ->assertSee('app-workspace--empty', false)->assertSee('data-app-list-toolbar', false)->assertSee('data-app-toolbar', false)
            ->assertSee('data-app-inspector', false)->assertSee('data-app-pane', false);
    }
}
