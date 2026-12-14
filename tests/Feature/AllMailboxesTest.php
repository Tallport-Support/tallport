<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Misc\AllMailboxes;
use App\Thread;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * All Mailboxes: the folders of every mailbox of a user together, first in
 * the sidebar, with each mailbox below it.
 */
class AllMailboxesTest extends FeatureTestCase
{
    use CallsJmap;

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
        // Each mailbox below All Mailboxes (js/app/sidebar.js), folded.
        $sidebar = $this->sidebarData($response);
        $this->assertSame('-1', $this->sidebarFolder($sidebar, 'Unassigned', -1)['id']);
        $this->assertEqualsCanonicalizing([(string) $this->support->id, (string) $this->sales->id], array_column($sidebar['mailboxes'], 'id'));
        $this->assertSame(2, $sidebar['counts']['folders'][-1], 'Unassigned has two unread messages.');
        $this->assertSame('-1', $sidebar['open']);

        // Its list (Conversation/query): both mailboxes'.
        $listed = $this->result('Conversation/query', ['filter' => ['folderId' => (string) -Folder::TYPE_UNASSIGNED]])['ids'];
        $this->assertEqualsCanonicalizing(Conversation::whereIn('subject', ['Sales question', 'Support question'])->pluck('id')->map(fn ($id) => (string) $id)->all(), $listed);

        // In a mailbox, the tree has it open.
        $this->assertSame((string) $this->sales->id, $this->sidebarData($this->get(route('mailboxes.view', ['id' => $this->sales->id]))->assertOk())['open']);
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
        $sidebar = $this->sidebarData($page);
        $this->assertSame(url('/mailbox/all/unassigned'), $sidebar['current']);
        $this->assertSame('-1', $sidebar['open']);
        // Older and newer across the mailboxes (the list's rows, public/js/app/toolbar.js), still in All Mailboxes.
        $this->assertSame([$newer->id, $older->id], $this->listedIds($page));
        $this->assertSame([$newer->id, $older->id], $this->listedIds($this->get($older->url())->assertOk()));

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
        $current = function ($response, $folder_id) {
            $sidebar = $this->sidebarData($response);
            $folders = array_merge($sidebar['all'] ?: [], ...array_column($sidebar['mailboxes'], 'folders'));
            $this->assertSame(collect($folders)->firstWhere('id', (string) $folder_id)['url'], $sidebar['current']);

            return $sidebar;
        };

        $this->actingAs($this->agent)->get(route('mailboxes.all', ['folder_id' => $unassigned]))->assertOk();

        // A conversation of a mailbox, opened from a link: All Mailboxes stays current.
        $sidebar = $current($this->get($sales->url())->assertOk(), $unassigned);
        // Its folders at their addresses by word, as the app's (js/app/inboxpage.js marks the one shown by it).
        $this->assertSame(url('/mailbox/all/unassigned'), $this->sidebarFolder($sidebar, 'Unassigned', -1)['url']);
        $this->assertSame('-1', $sidebar['open']);

        // Assigned to the user: All Mailboxes' Mine.
        $support->changeUser($this->agent->id, $this->agent);
        $current($this->get($support->url())->assertOk(), -Folder::TYPE_MINE);

        // Deleted: All Mailboxes stays (the browser opens the next conversation there).
        $this->agent->permissions = [User::PERM_DELETE_CONVERSATIONS => true];
        $this->agent->save();
        $this->result('Conversation/set', ['update' => [(string) $sales->id => ['state' => Conversation::STATE_DELETED]]]);
        $this->assertSame(AllMailboxes::MAILBOX_ID, \App\Misc\Sidebar::scope($this->agent));

        // A folder of Support selected: Support it is, even for a conversation of Sales.
        $support_unassigned = $this->support->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        $this->get($support_unassigned->url($this->support->id))->assertOk();
        $other = $this->conversation($this->sales, 'Another sales question');
        $sidebar = $this->sidebarData($this->get($other->url())->assertOk());
        $this->assertSame((string) $this->support->id, $sidebar['open']);
        $this->assertNull($sidebar['current'], 'No folder of Support has it.');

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

        $this->assertSame([$theirs->id], $this->listedIds($this->get(route('mailboxes.all', ['folder_id' => -AllMailboxes::TYPE_SENT]))->assertOk()));
        $this->get(route('mailboxes.all', ['folder_id' => -999]))->assertNotFound();
    }

    public function testEmptyTrashOfEveryMailbox()
    {
        $admin = $this->createAdmin();
        $first = $this->conversation($this->support, 'First');
        $second = $this->conversation($this->sales, 'Second');
        $first->deleteToFolder($admin);
        $second->deleteToFolder($admin);

        $this->result('Folder/empty', ['id' => (string) -Folder::TYPE_DELETED], $admin);

        $this->assertNull(Conversation::find($first->id));
        $this->assertNull(Conversation::find($second->id));
        $this->assertSame('notFound', $this->failure('Folder/empty', ['id' => (string) -Folder::TYPE_CLOSED], $admin));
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
        $response = $this->actingAs($this->agent)->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk();
        $folders = collect($this->sidebarData($response)['mailboxes'])->firstWhere('id', (string) $this->support->id)['folders'];
        $this->assertSame(['Deleted', 'Spam'], array_column(array_filter($folders, fn ($folder) => $folder['more']), 'name'));
        $account = $this->accountData($response);
        $this->assertSame(['Knowledge Base', route('kb')], [$account['app'][0]['label'], $account['app'][0]['url']]);
        $this->assertSame(['Settings', 'app-sidebar__settings'], [end($account['app'])['label'], end($account['app'])['class']]);

        // Spam current: More opens for it (js/app/sidebar.js).
        $spam = $this->support->folders()->where('type', Folder::TYPE_SPAM)->first();
        $response = $this->get(route('mailboxes.view.folder', ['id' => $this->support->id, 'folder_id' => $spam->id]))->assertOk();
        $this->assertSame($spam->url($this->support->id), $this->sidebarData($response)['current']);
    }

    /**
     * Drafts and Deleted are there when empty too, for the browser to show only when something is
     * in them (the local inbox's syncs give their totals) or open (js/app/sidebar.js).
     */
    public function testEmptyDraftsAndDeletedAreHidden()
    {
        $this->actingAs($this->agent);
        $sidebar = $this->sidebarData($this->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk());
        foreach (['Drafts', 'Deleted'] as $name) {
            $folder = $this->sidebarFolder($sidebar, $name, $this->support->id);
            $this->assertSame([true, 0], [$folder['hideEmpty'], $folder['total']], $name);
        }
        $this->assertFalse($this->sidebarFolder($sidebar, 'Unassigned', $this->support->id)['hideEmpty']);
    }

    public function testSettingsPagesListTheSettingsInTheSidebar()
    {
        $admin = $this->createAdmin();
        $this->support->users()->attach($admin->id);

        // Settings: back to the inbox, the account, the app's settings and Manage; no mailboxes.
        $html = $this->actingAs($admin)->get(route('settings', ['section' => 'emails']))->assertOk()->getContent();
        $sidebar = substr($html, strpos($html, 'id="app-sidebar"'));
        $this->assertStringContainsString('app-sidebar__back', $html);
        $this->assertMatchesRegularExpression('#<a aria-current="page" class="f-sidebar__item" data-search="[^"]*" href="'.preg_quote(route('settings', ['section' => 'emails']), '#').'">#', $sidebar);
        $this->assertStringContainsString('app-sidebar__account-card', $sidebar);
        $this->assertStringContainsString(route('own.preferences'), substr($sidebar, 0, strpos($sidebar, 'app-sidebar__footer')));
        $this->assertStringNotContainsString('app-sidebar__mailbox', $sidebar);

        // A mailbox's settings are in the mailbox, beside its folders (its pages in the list, not in the
        // sidebar); an agent sees only the account.
        $html = $this->get(route('mailboxes.update', ['id' => $this->support->id]))->getContent();
        $this->assertStringNotContainsString('app-sidebar__back', $html);
        $this->assertContains(route('mailboxes.permissions', ['id' => $this->support->getSlug()]), array_column($this->mailboxesPage($this->get(route('mailboxes.update', ['id' => $this->support->id])))['settings']['pages'], 'url'));
        $this->assertStringNotContainsString('<a class="f-sidebar__item" wire:navigate href="'.route('mailboxes.permissions', ['id' => $this->support->id]).'"', $html);
        $html = $this->actingAs($this->agent)->get(route('own.preferences'))->assertOk()->getContent();
        $this->assertStringContainsString('app-sidebar__back', $html);
        $this->assertStringNotContainsString(route('settings', ['section' => 'general']), $html);

        // Workflows and Saved Replies aren't settings: they're in the account menu. Logs is under Manage.
        $this->assertStringNotContainsString(route('workflows'), substr($sidebar, 0, strpos($sidebar, 'app-sidebar__footer')));
        $this->assertStringContainsString(route('logs'), $sidebar);
        $links = array_column($this->accountData($this->actingAs($admin)->get(route('mailboxes.view', ['id' => $this->support->id])))['app'], 'url', 'label');
        $this->assertSame(route('workflows'), $links['Workflows']);
        $this->assertMatchesRegularExpression('#^'.preg_quote(url('/mailbox'), '#').'/[a-z0-9-]+/settings/saved-replies$#', $links['Saved Replies']);
        $this->assertStringNotContainsString('app-sidebar__back', $this->get(route('workflows'))->getContent());
        $this->assertMatchesRegularExpression('#<a (?=[^>]*href="'.preg_quote(route('logs'), '#').'")[^>]*aria-current="true"#', $this->get(route('logs'))->getContent());
        // An agent without the permission sees neither.
        $this->assertNotContains(route('workflows'), array_column($this->accountData($this->actingAs($this->agent)->get(route('mailboxes.view', ['id' => $this->support->id])))['app'], 'url'));

        // Elsewhere the mailboxes, as ever.
        $this->assertStringNotContainsString('app-sidebar__back', $this->get(route('mailboxes.view', ['id' => $this->support->id]))->getContent());
    }

    /**
     * New Conversation is in the list's toolbar (public/js/app/listbar.js): in the mailbox being viewed;
     * from All Mailboxes in the one the user used last, else their first. A mailbox's commands are in
     * the toolbar while one of its folders is open, and on each mailbox's row in the sidebar (a context
     * menu); the sidebar holds only mailboxes and folders. A muted mailbox's row shows a bell-slash and
     * says so.
     */
    public function testNewConversationAndMailboxCommandsInTheToolbar()
    {
        $admin = $this->createAdmin();
        $response = $this->actingAs($admin)->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk();
        $this->assertStringContainsString('app-workspace__list-toolbar', $response->getContent());
        $mailboxes = collect($this->sidebarData($response)['mailboxes'])->keyBy('id');
        foreach ([$this->support, $this->sales] as $mailbox) {
            $this->assertSame(route('mailboxes.update', ['id' => $mailbox->getSlug()]), $mailboxes[$mailbox->id]['settingsUrl']);
        }

        // From All Mailboxes: the first, then the one used last.
        $first = \App\Misc\Sidebar::mailboxes($admin)[0][0];
        $other = $first->id == $this->support->id ? $this->sales : $this->support;
        $new_in = function () {
            $this->assertSame(1, preg_match('#<script type="application/json" id="app-config">(.*?)</script>#s', $this->get(route('mailboxes.all'))->assertOk()->getContent(), $match));

            return json_decode($match[1], true)['new_conversation_mailbox_id'];
        };
        $this->assertSame((string) $first->id, $new_in());
        $data = $this->newData($this->get(route('conversations.create', ['mailbox_id' => $other->id]))->assertOk());
        $this->assertSame((string) $other->id, $data['composer']['mailboxId']);
        $this->assertEqualsCanonicalizing([(string) $this->support->id, (string) $this->sales->id], array_column($data['mailboxes'], 'id'));
        $this->assertSame((string) $other->id, $new_in());

        // Muted: the row's bell-slash, and its name for screen readers.
        $this->assertArrayHasKey((string) $this->support->id, $this->result('Mailbox/set', ['update' => [(string) $this->support->id => ['isMuted' => true]]], $admin)['updated']);
        // (Per-user mailbox settings are cached for the request: one app serves this test's requests.)
        \Cache::store('array')->flush();
        $mailboxes = collect($this->sidebarData($this->get(route('mailboxes.view', ['id' => $this->support->id])))['mailboxes'])->keyBy('id');
        $this->assertSame([true, false], [$mailboxes[$this->support->id]['isMuted'], $mailboxes[$this->sales->id]['isMuted']]);
    }

    public function testOneMailboxNoTree()
    {
        $single = $this->createUser();
        $this->support->users()->attach($single->id);

        $this->actingAs($single)->get('/')->assertOk();
        $this->get(route('mailboxes.all'))->assertRedirect();
        $sidebar = $this->sidebarData($this->get(route('mailboxes.view', ['id' => $this->support->id]))->assertOk());
        $this->assertNull($sidebar['all']);
        $this->assertSame([(string) $this->support->id], array_column($sidebar['mailboxes'], 'id'));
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
