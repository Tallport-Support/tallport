<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Misc\AllMailboxes;
use App\Thread;
use App\User;
use Tests\FeatureTestCase;

/**
 * All Mailboxes: the folders of every mailbox of a user together, first in
 * the sidebar, with each mailbox below it.
 */
class AllMailboxesTest extends FeatureTestCase
{
    protected $agent;
    protected $support;
    protected $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->support = $this->createMailbox([$this->agent], ['name' => 'Support']);
        $this->sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);
    }

    protected function conversation($mailbox, $subject)
    {
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
    }

    public function testUnassignedOfEveryMailbox()
    {
        $support = $this->conversation($this->support, 'Support question');
        $sales = $this->conversation($this->sales, 'Sales question');
        $hidden_mailbox = $this->createMailbox([], ['name' => 'Hidden']);
        $this->conversation($hidden_mailbox, 'Hidden question');

        $this->actingAs($this->agent)->get('/')->assertRedirect(route('mailboxes.all'));
        $this->get('/?dashboard=1')->assertOk()->assertSee('Dashboard');

        $response = $this->get(route('mailboxes.all'))->assertOk()
            ->assertSee('Support question')->assertSee('Sales question')->assertDontSee('Hidden question')
            ->assertSee('All Mailboxes');
        // Each mailbox below All Mailboxes, folded.
        $html = $response->getContent();
        $this->assertLessThan(strpos($html, 'data-mailbox_id="'.$this->support->id.'"'), strpos($html, 'data-mailbox_id="-1"'));
        $this->assertMatchesRegularExpression('#data-folder_id="-1" data-mailbox_id="-1" data-unread-count="2">.*?<span class="f-badge active-count">2</span>#s', $html, 'Unassigned has two unread messages.');
        $this->assertMatchesRegularExpression('#<details class="f-sidebar__group app-sidebar__mailbox" data-mailbox_id="'.$this->sales->id.'"\s*>#', $html);

        // Next pages.
        \Livewire\Livewire::actingAs($this->agent)->test(\App\Livewire\ConversationList::class, [
            'folder' => AllMailboxes::folder($this->agent, -Folder::TYPE_UNASSIGNED), 'params' => ['show_mailbox' => 1],
        ])->call('gotoPage', 1)->assertSee('Sales question')->assertSee('Support question');

        // In a mailbox, the tree has it open.
        $this->assertMatchesRegularExpression('#data-mailbox_id="'.$this->sales->id.'"\s+open\s*>#', $this->get(route('mailboxes.view', ['id' => $this->sales->id]))->assertOk()->getContent());
    }

    /**
     * Like a mail app: a conversation opened in All Mailboxes stays there.
     */
    public function testConversationOpenedInAllMailboxes()
    {
        $older = $this->conversation($this->support, 'Support question');
        $newer = $this->conversation($this->sales, 'Sales question');
        Conversation::where('id', $older->id)->update(['last_reply_at' => now()->subHour()]);
        $folder_id = -Folder::TYPE_UNASSIGNED;

        // Working in All Mailboxes (its folder selected), conversations stay there.
        $this->actingAs($this->agent)->get(route('mailboxes.all', ['folder_id' => $folder_id]))->assertOk();
        $page = $this->get($newer->url())->assertOk();
        $html = $page->getContent();
        $this->assertMatchesRegularExpression('#aria-current="page"[^>]*data-folder_id="'.$folder_id.'" data-mailbox_id="-1"#', $html);
        $this->assertDoesNotMatchRegularExpression('#data-mailbox_id="'.$this->sales->id.'"\s+open#', $html);
        // Older and newer across the mailboxes, still in All Mailboxes.
        $page->assertSee('href="'.$older->url().'" class="f-button f-button--ghost f-button--icon" title="Older"', false);
        $this->get($older->url())->assertOk()->assertSee('href="'.$newer->url().'" class="f-button f-button--ghost f-button--icon" title="Newer"', false);

        // Back to the list after an action.
        $this->get(route('mailboxes.view.folder', ['id' => $this->sales->id, 'folder_id' => $folder_id]))
            ->assertRedirect(route('mailboxes.all', ['folder_id' => $folder_id]));
    }

    /**
     * The mailbox the user works in is the one whose folder they selected: deleting,
     * assigning or opening conversations (from a notification, of another mailbox)
     * doesn't change it, only selecting a folder elsewhere does. Not in URLs.
     */
    public function testWorkingMailboxStaysUntilAnotherFolderIsSelected()
    {
        $support = $this->conversation($this->support, 'Support question');
        $sales = $this->conversation($this->sales, 'Sales question');
        $unassigned = -Folder::TYPE_UNASSIGNED;
        $current = fn ($html, $folder_id, $mailbox_id) => $this->assertMatchesRegularExpression('#aria-current="page"[^>]*data-folder_id="'.$folder_id.'"( data-mailbox_id="'.$mailbox_id.'")?#', $html);

        $this->actingAs($this->agent)->get(route('mailboxes.all', ['folder_id' => $unassigned]))->assertOk();

        // A conversation of a mailbox, opened from a link: All Mailboxes stays current.
        $html = $this->get($sales->url())->assertOk()->getContent();
        $current($html, $unassigned, -1);
        $this->assertDoesNotMatchRegularExpression('#data-mailbox_id="'.$this->sales->id.'"\s+open#', $html);

        // Assigned to the user: All Mailboxes' Mine.
        $support->changeUser($this->agent->id, $this->agent);
        $current($this->get($support->url())->assertOk()->getContent(), -Folder::TYPE_MINE, -1);

        // Deleted: back to All Mailboxes.
        $this->agent->permissions = [User::PERM_DELETE_CONVERSATIONS => true];
        $this->agent->save();
        \Livewire\Livewire::actingAs($this->agent)->test(\App\Livewire\ConversationToolbar::class, ['conversation' => $sales])
            ->call('delete')->assertRedirect(route('mailboxes.all', ['folder_id' => $unassigned]));

        // A folder of Support selected: Support it is, even for a conversation of Sales.
        $support_unassigned = $this->support->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        $this->get($support_unassigned->url($this->support->id))->assertOk();
        $other = $this->conversation($this->sales, 'Another sales question');
        $html = $this->get($other->url())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mailbox_id="'.$this->support->id.'"\s+open#', $html);
        $this->assertDoesNotMatchRegularExpression('#data-mailbox_id="'.$this->sales->id.'"\s+open#', $html);
        $this->assertDoesNotMatchRegularExpression('#class="f-sidebar__item app-folder-link"[^>]*aria-current="page"[^>]*data-folder_id="[0-9]+"#', $html, 'No folder of Support has it.');

        // Old links with a folder: without it.
        $this->get($other->url().'?folder_id='.$unassigned)->assertRedirect($other->url());
    }

    public function testMineAssignedStarredSent()
    {
        $colleague = $this->createUser();
        $this->support->users()->attach($colleague->id);
        $mine = $this->conversation($this->support, 'Mine');
        $theirs = $this->conversation($this->sales, 'Theirs');
        $mine->changeUser($this->agent->id, $this->agent);
        $theirs->changeUser($colleague->id, $this->agent);
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->sales->id, 'conversation_id' => $theirs->id, 'body' => '<p>Answer</p>',
        ]);
        Conversation::find($mine->id)->star($this->agent);
        $this->assertSame(1, Thread::where('conversation_id', $theirs->id)->where('type', Thread::TYPE_MESSAGE)->count(), 'The reply was sent.');

        $ids = function ($type) {
            return AllMailboxes::query(AllMailboxes::folder($this->agent, -$type), $this->agent)->pluck('conversations.id')->all();
        };
        $this->actingAs($this->agent);
        $this->assertSame([$mine->id], $ids(Folder::TYPE_MINE));
        $this->assertSame([$theirs->id], $ids(Folder::TYPE_ASSIGNED));
        $this->assertSame([$mine->id], $ids(Folder::TYPE_STARRED));
        $this->assertSame([$theirs->id], $ids(AllMailboxes::TYPE_SENT));

        $this->get(route('mailboxes.all', ['folder_id' => -AllMailboxes::TYPE_SENT]))->assertOk()->assertSee('data-conversation_id="'.$theirs->id.'"', false)->assertDontSee('data-conversation_id="'.$mine->id.'"', false);
        $this->get(route('mailboxes.all', ['folder_id' => -999]))->assertNotFound();
    }

    public function testEmptyTrashOfEveryMailbox()
    {
        $admin = $this->createAdmin();
        $first = $this->conversation($this->support, 'First');
        $second = $this->conversation($this->sales, 'Second');
        $first->deleteToFolder($admin);
        $second->deleteToFolder($admin);

        $this->postAjax($admin, '/conversation/ajax', [
            'action' => 'empty_folder', 'mailbox_id' => AllMailboxes::MAILBOX_ID, 'folder_id' => -Folder::TYPE_DELETED,
        ])->assertJsonPath('status', 'success');

        $this->assertNull(Conversation::find($first->id));
        $this->assertNull(Conversation::find($second->id));
        $this->postAjax($admin, '/conversation/ajax', [
            'action' => 'empty_folder', 'mailbox_id' => AllMailboxes::MAILBOX_ID, 'folder_id' => -Folder::TYPE_CLOSED,
        ])->assertJsonPath('status', 'error');
    }

    public function testUsersWhoSeeOnlyTheirConversations()
    {
        $restricted = $this->createUser();
        $this->support->users()->attach($restricted->id);
        $this->sales->users()->attach($restricted->id);
        $restricted->permissions = [User::PERM_ONLY_ASSIGNED_TICKETS => true];
        $restricted->save();

        $mine = $this->conversation($this->support, 'Assigned to me');
        $this->conversation($this->sales, 'Not mine');
        $mine->changeUser($restricted->id, $restricted);

        $this->assertTrue($restricted->fresh()->canSeeOnlyAssignedConversations());
        $this->actingAs($restricted->fresh())->get(route('mailboxes.all'))->assertDontSee('Not mine');
        $this->get(route('mailboxes.all', ['folder_id' => -Folder::TYPE_MINE]))->assertSee('Assigned to me');
    }

    /**
     * Spam and Deleted are under More, open where one of them is the current folder; the rest of
     * the app is in the account menu.
     */
    public function testMoreFoldersAndTheAccountMenu()
    {
        $conversation = $this->conversation($this->support, 'Support question');
        $conversation->deleteToFolder($this->agent);
        $html = $this->actingAs($this->agent)->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk()->getContent();
        $sidebar = substr($html, strpos($html, 'id="app-sidebar"'));
        $this->assertMatchesRegularExpression('#<details class="f-sidebar__group app-sidebar__more">\s*<summary[^>]*>.*?More</span>.*?</summary>.*?>Spam<.*?>Deleted<.*?</details>#s', $sidebar);
        $footer = substr($sidebar, strpos($sidebar, 'app-sidebar__footer'));
        $this->assertStringContainsString('href="'.route('kb').'"', $footer);
        $this->assertStringContainsString('app-sidebar__settings', $footer);
        $this->assertStringNotContainsString('href="'.route('kb').'"', substr($sidebar, 0, strpos($sidebar, 'app-sidebar__footer')));

        $spam = $this->support->folders()->where('type', Folder::TYPE_SPAM)->first();
        $html = $this->get(route('mailboxes.view.folder', ['id' => $this->support->id, 'folder_id' => $spam->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<details class="f-sidebar__group app-sidebar__more" open="open">#', $html);
    }

    /**
     * Drafts and Deleted are there when empty too, hidden, for the local inbox's sync to show
     * when something is in them (tallportSidebarCounts(), public/js/tallport.js); open, shown.
     */
    public function testEmptyDraftsAndDeletedAreHidden()
    {
        $this->actingAs($this->agent);
        $html = $this->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk()->getContent();
        foreach ([Folder::TYPE_DRAFTS, Folder::TYPE_DELETED] as $type) {
            $folder = $this->support->folders()->where('type', $type)->first();
            $this->assertMatchesRegularExpression('#data-hide-empty="1" hidden\s+data-folder_id="'.$folder->id.'"#', $html, 'Folder '.$type);
        }
        $unassigned = $this->support->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        $this->assertMatchesRegularExpression('#all read" data-folder_id="'.$unassigned->id.'"#', $html);

        $html = $this->get(route('mailboxes.view.folder', ['id' => $this->support->id, 'folder_id' => $folder->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-hide-empty="1"\s+data-folder_id="'.$folder->id.'"#', $html);
    }

    public function testSettingsPagesListTheSettingsInTheSidebar()
    {
        $admin = $this->createAdmin();
        $this->support->users()->attach($admin->id);

        // Settings: back to the inbox, the account, the app's settings and Manage; no mailboxes.
        $html = $this->actingAs($admin)->get(route('settings', ['section' => 'emails']))->assertOk()->getContent();
        $sidebar = substr($html, strpos($html, 'id="app-sidebar"'));
        $this->assertStringContainsString('app-sidebar__back', $html);
        $this->assertMatchesRegularExpression('#<a aria-current="page" class="f-sidebar__item" wire:navigate="" data-search="[^"]*" href="'.preg_quote(route('settings', ['section' => 'emails']), '#').'">#', $sidebar);
        $this->assertStringContainsString('app-sidebar__account-card', $sidebar);
        $this->assertStringContainsString(route('own.preferences'), substr($sidebar, 0, strpos($sidebar, 'app-sidebar__footer')));
        $this->assertStringNotContainsString('app-sidebar__mailbox', $sidebar);

        // A mailbox's settings are in the mailbox, beside its folders (its pages in the list, not in the
        // sidebar); an agent sees only the account.
        $html = $this->get(route('mailboxes.update', ['id' => $this->support->id]))->getContent();
        $this->assertStringNotContainsString('app-sidebar__back', $html);
        $this->assertStringContainsString('<a wire:navigate class="f-form-row f-form-row--link" href="'.route('mailboxes.permissions', ['id' => $this->support->getSlug()]).'"', $html);
        $this->assertStringNotContainsString('<a class="f-sidebar__item" wire:navigate href="'.route('mailboxes.permissions', ['id' => $this->support->id]).'"', $html);
        $html = $this->actingAs($this->agent)->get(route('own.preferences'))->assertOk()->getContent();
        $this->assertStringContainsString('app-sidebar__back', $html);
        $this->assertStringNotContainsString(route('settings', ['section' => 'general']), $html);

        // Workflows and Saved Replies aren't settings: they're in the account menu. Logs is under Manage.
        $this->assertStringNotContainsString(route('workflows'), substr($sidebar, 0, strpos($sidebar, 'app-sidebar__footer')));
        $this->assertStringContainsString(route('logs'), $sidebar);
        $html = $this->actingAs($admin)->get(route('mailboxes.view', ['id' => $this->support->id]))->getContent();
        $this->assertStringContainsString('href="'.route('workflows').'"', $html);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(url('/mailbox'), '#').'/[a-z0-9-]+/settings/saved-replies"#', $html);
        $this->assertStringNotContainsString('app-sidebar__back', $this->get(route('workflows'))->getContent());
        $this->assertMatchesRegularExpression('#<a (?=[^>]*href="'.preg_quote(route('logs'), '#').'")[^>]*aria-current="true"#', $this->get(route('logs'))->getContent());
        // An agent without the permission sees neither.
        $this->assertStringNotContainsString('href="'.route('workflows').'"', $this->actingAs($this->agent)->get(route('mailboxes.view', ['id' => $this->support->id]))->getContent());

        // Elsewhere the mailboxes, as ever.
        $this->assertStringNotContainsString('app-sidebar__back', $this->get(route('mailboxes.view', ['id' => $this->support->id]))->getContent());
    }

    /**
     * New Conversation is in the list's toolbar: in the mailbox being viewed; from All Mailboxes in the
     * one the user used last, else their first. A mailbox's commands are in the toolbar while one of its
     * folders is open, and on each mailbox's row in the sidebar (a context menu); the sidebar holds only
     * mailboxes and folders. A muted mailbox's row shows a bell-slash and says so.
     */
    public function testNewConversationAndMailboxCommandsInTheToolbar()
    {
        $admin = $this->createAdmin();
        $html = $this->actingAs($admin)->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk()->getContent();
        // The keyboard shortcut's New Conversation: the open mailbox's, once.
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('conversations.create', ['mailbox_id' => $this->support->id]), '#').'" class="[^"]*new-conversation-link[^"]*" aria-label="New Conversation"#', $html);
        $this->assertSame(1, substr_count($html, 'new-conversation-link'));
        $this->assertStringContainsString('aria-label="More for '.$this->support->name.'"', $html);
        foreach ([$this->support, $this->sales] as $mailbox) {
            $this->assertStringContainsString('details.app-sidebar__mailbox[data-mailbox_id=&#039;'.$mailbox->id.'&#039;] &gt; summary', $html);
            $this->assertStringContainsString(route('mailboxes.update', ['id' => $mailbox->getSlug()]), $html);
        }
        $this->assertStringNotContainsString('app-sidebar__mailbox-actions', $html);

        // From All Mailboxes: the first, then the one used last; no mailbox's commands in its toolbar.
        $first = \App\Misc\Sidebar::mailboxes($admin)[0][0];
        $other = $first->id == $this->support->id ? $this->sales : $this->support;
        $all = $this->get(route('mailboxes.all'))->assertOk()->assertDontSee('aria-label="More for', false);
        $all->assertSee('href="'.route('conversations.create', ['mailbox_id' => $first->id]).'" class="f-button f-button--ghost f-button--icon new-conversation-link"', false);
        $this->get(route('conversations.create', ['mailbox_id' => $other->id]))->assertOk()
            ->assertSee('id="new-mailbox"', false)->assertSee($this->support->name.' · '.$this->support->email)->assertSee($this->sales->name.' · '.$this->sales->email)
            ->assertSee('<option value="'.$other->id.'" selected>', false);
        $this->get(route('mailboxes.all'))->assertSee('href="'.route('conversations.create', ['mailbox_id' => $other->id]).'"', false);

        // Muted: the row's bell-slash, and its name for screen readers.
        $this->postAjax($admin, route('mailboxes.ajax'), ['action' => 'mute', 'mailbox_id' => $this->support->id, 'mute' => 1])->assertJson(['status' => 'success']);
        // (Per-user mailbox settings are cached for the request: one app serves this test's requests.)
        \Cache::store('array')->flush();
        $this->get(route('mailboxes.view', ['id' => $this->support->id]))
            ->assertSee('aria-label="'.$this->support->name.', notifications muted"', false)
            ->assertSee('data-muted="1"', false);
    }

    public function testOneMailboxNoTree()
    {
        $single = $this->createUser();
        $this->support->users()->attach($single->id);

        $this->actingAs($single)->get('/')->assertOk();
        $this->get(route('mailboxes.all'))->assertRedirect();
        $this->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk()->assertDontSee('All Mailboxes');
    }

    public function testMailboxMenu()
    {
        $this->actingAs($this->agent)->get(route('mailboxes.view', ['id' => $this->support->id]))
            ->assertSee('class="app-sidebar__brand" href="'.route('dashboard', ['dashboard' => 1]).'"', false)
            ->assertSee('id="app-sidebar"', false);
    }

    public function testSettingsSearchFindsSettings()
    {
        $admin = $this->createAdmin();
        $this->support->users()->attach($admin->id);

        // In Settings, the sidebar's search is for settings: pages carry what's on them.
        $html = $this->actingAs($admin)->get(route('settings', ['section' => 'emails']))->assertOk()->getContent();
        $this->assertStringContainsString('app-settings-search', $html);
        $this->assertStringNotContainsString('action="'.route('conversations.search').'"', substr($html, strpos($html, 'id="app-sidebar"'), 4000));
        $this->assertMatchesRegularExpression('#data-search="[^"]*accent color[^"]*" href="'.preg_quote(route('own.preferences'), '#').'"#', $html);
        $this->assertStringContainsString(e(\App\Misc\Sidebar::settingsKeywords('settings/retention')), $html);

        // Elsewhere it searches conversations.
        $this->assertStringNotContainsString('app-settings-search', $this->get(route('reports.conversations'))->getContent());
    }
}
