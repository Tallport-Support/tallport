<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A folder's page and the list beside a conversation (drawn by the browser: public/js/app/list.js):
 * where a folder opens, the columns' widths, and a conversation fetched before it's shown.
 */
class ConversationListTest extends FeatureTestCase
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

    protected function conversation($subject, $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function folder($type)
    {
        return $this->mailbox->folders()->where('type', $type)->first();
    }

    /**
     * A folder's page is the app's shell, the same whatever is in it: its list (and in a wide window
     * the conversation beside it) is the browser's (js/app/inboxpage.js). Older addresses (IDs) go
     * to its own.
     */
    public function testAFoldersPageAndItsList()
    {
        $older = $this->conversation('Older question');
        $newer = $this->conversation('Newer question');
        $folder = $this->folder(Folder::TYPE_UNASSIGNED);

        $page = $this->actingAs($this->agent)->get($folder->url($this->mailbox->id))->assertOk()->assertDontSee('Newer question');
        $this->assertEqualsCanonicalizing([$older->id, $newer->id], $this->listedIds($page));
        $this->assertNull($this->inboxData($page)['conversationId']);
        $this->assertSame(\App\Misc\Addresses::conversationUrl($older->folder, $older), $this->inboxData($this->get($older->url($folder->id))->assertOk())['address']);

        $this->get($this->folder(Folder::TYPE_CLOSED)->url($this->mailbox->id))->assertOk();
        $this->get(route('mailboxes.view.folder', ['id' => $this->mailbox->id, 'folder_id' => $folder->id]).'?print=1')->assertRedirect($folder->url($this->mailbox->id).'?print=1');
        // One mailbox: no All Mailboxes.
        $this->get(route('mailboxes.all'))->assertRedirect(route('dashboard', ['dashboard' => 1]));
    }

    public function testColumnsOpenAtTheirResizedWidths()
    {
        $url = $this->folder(Folder::TYPE_UNASSIGNED)->url($this->mailbox->id);

        $this->withUnencryptedCookie('tallport_columns', json_encode(['--f-list-width' => 412, '--f-sidebar-width' => 5000, 'color' => 'red']));
        $this->actingAs($this->agent)->get($url)->assertOk()
            ->assertSee('style="--f-sidebar-width: 1000px; --f-list-width: 412px;"', false)
            ->assertDontSee('color: red', false);
    }

    public function testAConversationIsSeenWhenShown()
    {
        $conversation = $this->conversation('Seen question');
        $folder = $this->folder(Folder::TYPE_UNASSIGNED);
        $notification = function () use ($conversation) {
            \DB::table('notifications')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\WebsiteNotification', 'notifiable_id' => $this->agent->id,
                'notifiable_type' => \App\User::class, 'data' => '{}', 'conversation_id' => $conversation->id, 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $unread = fn () => \DB::table('notifications')->where('conversation_id', $conversation->id)->whereNull('read_at')->count();

        // Its page asked for (perhaps ahead, by the browser): not seen yet. The browser says when it's
        // shown (Conversation/open).
        $notification();
        $this->actingAs($this->agent)->get($conversation->url($folder->id))->assertOk();
        $this->assertSame(1, $unread());
        $this->result('Conversation/open', ['id' => (string) $conversation->id, 'folderId' => (string) $folder->id]);
        $this->assertSame(0, $unread());

        $this->assertSame('notFound', $this->failure('Conversation/open', ['id' => (string) $conversation->id], $this->createUser()));
    }
}
