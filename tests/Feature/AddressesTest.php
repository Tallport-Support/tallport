<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\Thread;
use Tests\FeatureTestCase;

/**
 * The inbox's addresses (App\Misc\Addresses): /mailbox/support/drafts/1042/58231.
 */
class AddressesTest extends FeatureTestCase
{
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
    }

    protected function conversation($subject)
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function page($url)
    {
        return $this->actingAs($this->agent)->get($url)->assertOk();
    }

    public function testShortNames()
    {
        $this->assertSame('support', $this->mailbox->slug);
        $this->assertSame('support-2', $this->createMailbox([], ['name' => 'Support'])->slug, 'Another mailbox\'s.');
        $this->assertSame('settings-mailbox', $this->createMailbox([], ['name' => 'Settings'])->slug, 'A word of the app\'s own addresses.');
        $this->assertSame('2024-mailbox', $this->createMailbox([], ['name' => '2024'])->slug, 'Not a number: those are IDs.');

        // Renamed: the new name, and the old one still leads to it.
        $this->mailbox->name = 'Customer Care';
        $this->mailbox->save();
        $this->assertSame('customer-care', $this->mailbox->fresh()->slug);
        $this->assertSame($this->mailbox->id, \App\Misc\Addresses::findMailbox('support')->id);
        $this->actingAs($this->agent)->get('/mailbox/support/unassigned?a=1')->assertRedirect(url('/mailbox/customer-care/unassigned?a=1'));

        // Its settings' pages too, for those who may open them.
        $admin = $this->createAdmin();
        $this->actingAs($admin)->get('/mailbox/support/settings/workflows/new?a=1')->assertRedirect('/mailbox/customer-care/settings/workflows/new?a=1');
        $this->actingAs($admin)->get('/mailbox/customer-care/settings/workflows/new')->assertOk();
        $this->actingAs($admin)->get('/mailbox/'.$this->mailbox->id.'/settings/workflows/new')->assertOk();
        $this->actingAs($this->agent)->get('/mailbox/support/settings/workflows/new')->assertForbidden();
    }

    /**
     * The short names' migration runs again after a run that stopped half way (the column there
     * already): short names a mailbox has already stay, missing or broken ones are made. (Without
     * changing the table: on MariaDB that would end the test's transaction.)
     */
    public function testShortNamesMigrationRunsAgain()
    {
        $sales = $this->createMailbox([], ['name' => 'Sales']);
        $billing = $this->createMailbox([], ['name' => 'Billing']);
        \DB::table('mailboxes')->where('id', $this->mailbox->id)->update(['slug' => null]);
        \DB::table('mailboxes')->where('id', $sales->id)->update(['slug' => 'sales-team']);
        \DB::table('mailboxes')->where('id', $billing->id)->update(['slug' => 'Not A Slug!']);

        require_once base_path('database/migrations/2026_11_28_010101_add_mailboxes_slug.php');
        (new \AddMailboxesSlug())->up();
        (new \AddMailboxesSlug())->up();

        $this->assertSame(['support', 'sales-team', 'billing'], [$this->mailbox->fresh()->slug, $sales->fresh()->slug, $billing->fresh()->slug]);
        $this->assertTrue(collect(\Schema::getIndexes('mailboxes'))->contains(fn ($index) => $index['unique'] && $index['columns'] === ['slug']));
    }

    /**
     * A folder, and a conversation beside its list (not its own folder's), perhaps at a message.
     */
    public function testFolderConversationAndMessage()
    {
        $conversation = $this->conversation('Where is my order?');
        $conversation->star($this->agent);
        $starred = $this->mailbox->folders()->where('type', Folder::TYPE_STARRED)->where('user_id', $this->agent->id)->first();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();

        $this->assertSame((string) $starred->id, $this->inboxData($this->page('/mailbox/support/starred'))['folderId']);
        $page = $this->page('/mailbox/support/starred/'.$conversation->number.'/'.$thread->id);
        $this->assertSame('Where is my order?', $this->paneData($page)['conversation']['subject']);
        $data = $this->inboxData($page);
        $this->assertSame(
            [(string) $starred->id, (string) $conversation->id, (string) $thread->id, url('/mailbox/support/starred/'.$conversation->number.'/'.$thread->id)],
            [$data['folderId'], $data['conversationId'], $data['threadId'], $data['address']]
        );
        // Its rows link to addresses beside the folder too (public/js/app/list.js: the folder's, then the number).
        $folder = collect($this->listData($page)['folders']['list'])->firstWhere('id', (string) $starred->id);
        $this->assertSame(url('/mailbox/support/starred'), $folder['url']);
        $this->assertSame($conversation->number, $this->listed($page, $conversation->id)['number']);

        $this->actingAs($this->agent)->get('/mailbox/support/starred/999999')->assertNotFound();

        // The number shown: the ID, unless numbers are custom (then the stored one).
        Conversation::where('id', $conversation->id)->update(['number' => 5000]);
        $opened = fn ($number) => $this->inboxData($this->page('/mailbox/support/starred/'.$number))['conversationId'];
        $this->assertSame((string) $conversation->id, $opened($conversation->id));
        config(['app.custom_number' => true]);
        Conversation::$custom_number_cache = null;
        $this->assertSame((string) $conversation->id, $opened(5000));
        config(['app.custom_number' => false]);
        Conversation::$custom_number_cache = null;
        $this->actingAs($this->agent)->get('/mailbox/nonexistent/unassigned')->assertNotFound();
        $this->actingAs($this->agent)->get('/mailbox/support/nonsense')->assertNotFound();

        // Not in the folder its address names: on to its own folder's address.
        $this->actingAs($this->agent)->get('/mailbox/support/closed/'.$conversation->number.'/'.$thread->id)
            ->assertRedirect(url('/mailbox/support/unassigned/'.$conversation->number.'/'.$thread->id));
    }

    /**
     * The link to share: its own folder for whoever opens it, at the message; the page then
     * shows its full address. Each message's menu copies it.
     */
    public function testTheLinkToShare()
    {
        $conversation = $this->conversation('Broken zipper');
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $page = $this->page('/conversation/'.$conversation->id.'/'.$thread->id);
        $data = $this->inboxData($page);
        $this->assertSame([(string) $thread->id, url('/mailbox/support/unassigned/'.$conversation->number.'/'.$thread->id)], [$data['threadId'], $data['address']]);
        $this->assertSame(1, preg_match('#<script type="application/json" id="app-config">(.*?)</script>#s', $page->getContent(), $match));
        $this->assertSame(url('/conversation/0'), json_decode($match[1], true)['share_url'], 'Copy Link: the ID in place of 0, then the message.');
    }

    /**
     * Older addresses (IDs) go to the ones now, with what they ask for. All Mailboxes by word.
     */
    public function testOlderAddressesAndAllMailboxes()
    {
        $conversation = $this->conversation('Question');
        $unassigned = $this->mailbox->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();

        foreach (['', '/'.$unassigned->id, '/unassigned'] as $older) {
            $this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id.$older)->assertRedirect(url('/mailbox/support/unassigned'));
        }
        $this->get('/mailbox/support/'.$unassigned->id.'/'.$conversation->number.'?mark_as_read=1')->assertRedirect(url('/mailbox/support/unassigned/'.$conversation->number.'?mark_as_read=1'));
        $this->assertSame((string) $unassigned->id, $this->inboxData($this->page('/mailbox/support'))['folderId'], 'Without a folder: its Unassigned.');
        $this->assertSame(url('/mailbox/support/mine'), $this->mailbox->folders()->where('type', Folder::TYPE_MINE)->where('user_id', $this->agent->id)->first()->url($this->mailbox->id));

        $sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $data = $this->inboxData($this->page('/mailbox/all/unassigned/'.$conversation->number));
        $this->assertSame([(string) -Folder::TYPE_UNASSIGNED, url('/mailbox/all/unassigned/'.$conversation->number)], [$data['folderId'], $data['address']]);
        $this->actingAs($this->agent)->get('/mailbox/all/closed/'.$conversation->number)->assertRedirect(url('/mailbox/all/unassigned/'.$conversation->number));
        $this->actingAs($this->agent)->get('/mailbox/all/'.-Folder::TYPE_UNASSIGNED.'/'.$conversation->number)->assertRedirect(url('/mailbox/all/unassigned/'.$conversation->number));
        $this->assertSame((string) -\App\Misc\AllMailboxes::TYPE_SENT, $this->inboxData($this->page('/mailbox/all/sent'))['folderId'], 'All Mailboxes\' own.');
        $this->actingAs($this->agent)->get('/mailbox/support/sent')->assertNotFound();
    }
}
