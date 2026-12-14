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

    public function testFolderOpensAtAConversationInAWideWindow()
    {
        $older = $this->conversation('Older question');
        $newer = $this->conversation('Newer question');
        $folder = $this->folder(Folder::TYPE_UNASSIGNED);
        $url = route('mailboxes.view.folder', ['id' => $this->mailbox->id, 'folder_id' => $folder->id]);

        // Narrow: the list goes first.
        $this->actingAs($this->agent)->get($url)->assertOk()->assertSee('Newer question');

        // Wide: the first conversation, then the one last opened from the folder, shown at
        // the folder's URL (no redirect) with the conversation beside that folder for the page.
        $this->withUnencryptedCookie('tallport_narrow', '0');
        $first = $this->get($url)->assertOk();
        $this->assertContains($this->inboxData($first)['conversationId'], [(string) $older->id, (string) $newer->id]);
        $this->assertSame(\App\Misc\Addresses::conversationUrl($older->folder, $older), $this->inboxData($this->get($older->url($folder->id))->assertOk())['address']);
        $data = $this->inboxData($this->get($url)->assertOk());
        $this->assertSame([(string) $older->id, \App\Misc\Addresses::conversationUrl($folder, $older)], [$data['conversationId'], $data['address']]);

        // An empty folder, and the All Mailboxes one.
        $this->get(route('mailboxes.view.folder', ['id' => $this->mailbox->id, 'folder_id' => $this->folder(Folder::TYPE_CLOSED)->id]))->assertOk();
        $this->get(route('mailboxes.all', ['folder_id' => -Folder::TYPE_UNASSIGNED]))->assertRedirect();
    }

    public function testColumnsOpenAtTheirResizedWidths()
    {
        $url = route('mailboxes.view.folder', ['id' => $this->mailbox->id, 'folder_id' => $this->folder(Folder::TYPE_UNASSIGNED)->id]);

        $this->withUnencryptedCookie('tallport_columns', json_encode(['--f-list-width' => 412, '--f-sidebar-width' => 5000, 'color' => 'red']));
        $this->actingAs($this->agent)->get($url)->assertOk()
            ->assertSee('style="--f-sidebar-width: 1000px; --f-list-width: 412px;"', false)
            ->assertDontSee('color: red', false);
    }

    public function testAPrefetchedConversationIsSeenOnlyWhenShown()
    {
        $conversation = $this->conversation('Prefetched question');
        $folder = $this->folder(Folder::TYPE_UNASSIGNED);
        $notification = function () use ($conversation) {
            \DB::table('notifications')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\WebsiteNotification', 'notifiable_id' => $this->agent->id,
                'notifiable_type' => \App\User::class, 'data' => '{}', 'conversation_id' => $conversation->id, 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $unread = fn () => \DB::table('notifications')->where('conversation_id', $conversation->id)->whereNull('read_at')->count();

        // Fetched by wire:navigate (maybe on hover): nothing happens yet.
        $notification();
        $this->actingAs($this->agent)->get($conversation->url($folder->id), ['X-Livewire-Navigate' => '1'])->assertOk();
        $this->assertSame(1, $unread());
        $this->assertNull(session('folder_conversation.'.$folder->id));

        // Shown (Conversation/open): read, and the folder opens at it again.
        $this->result('Conversation/open', ['id' => (string) $conversation->id, 'folderId' => (string) $folder->id]);
        $this->assertSame(0, $unread());
        $this->assertSame($conversation->id, session('folder_conversation.'.$folder->id));

        // Loaded in full: at once.
        $notification();
        $this->actingAs($this->agent)->get($conversation->url($folder->id))->assertOk();
        $this->assertSame(0, $unread());

        $this->assertSame('notFound', $this->failure('Conversation/open', ['id' => (string) $conversation->id], $this->createUser()));
    }
}
