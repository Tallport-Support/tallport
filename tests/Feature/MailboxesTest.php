<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\SendLog;
use App\User;
use Tests\FeatureTestCase;

/**
 * Creating and configuring mailboxes: settings, who has access and who
 * manages what, auto reply, connection settings, test emails, muting and
 * deleting.
 */
class MailboxesTest extends FeatureTestCase
{
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['password' => \Hash::make('admin-password')]);
    }

    // Creating.

    /**
     * New Mailbox: a name is enough (its email and other channels are set up in its settings); it
     * has its folders, and its General settings open.
     */
    public function testAdminCreatesMailbox()
    {
        $result = $this->mailboxApi($this->admin, 'Mailbox/set', ['create' => ['new' => ['name' => ' <b>Billing</b> ']]]);

        $mailbox = Mailbox::find($result['created']['new']['id'] ?? 0);
        $this->assertNotNull($mailbox, json_encode($result));
        $this->assertSame('Billing', $mailbox->name);
        $this->assertSame($mailbox->getSlug(), $result['created']['new']['slug']);
        $this->assertFalse($mailbox->hasEmail());
        $this->assertEqualsCanonicalizing(
            [Folder::TYPE_UNASSIGNED, Folder::TYPE_DRAFTS, Folder::TYPE_ASSIGNED, Folder::TYPE_CLOSED, Folder::TYPE_SPAM, Folder::TYPE_DELETED],
            Folder::where('mailbox_id', $mailbox->id)->whereNull('user_id')->pluck('type')->all()
        );
        $this->assertEqualsCanonicalizing(
            [Folder::TYPE_MINE, Folder::TYPE_STARRED],
            Folder::where('mailbox_id', $mailbox->id)->where('user_id', $this->admin->id)->pluck('type')->all()
        );
        $this->actingAs($this->admin)->get(route('mailboxes.general', ['id' => $mailbox->getSlug()]))->assertOk();
    }

    /**
     * A new mailbox needs a name, and only that; its email is set on its Email page, where it must
     * be no other mailbox's or user's.
     */
    public function testNewMailboxNeedsANameAndAnUnusedEmail()
    {
        $existing = $this->createMailbox();
        $user = $this->createUser();

        $result = $this->mailboxApi($this->admin, 'Mailbox/set', ['create' => [
            'nameless' => ['name' => ''], 'long' => ['name' => str_repeat('a', 41)], 'email' => ['name' => 'Billing', 'email' => 'billing@example.org'],
        ]]);
        $this->assertSame(['name'], $result['notCreated']['nameless']['properties']);
        $this->assertSame(['name'], $result['notCreated']['long']['properties']);
        $this->assertSame(['email'], $result['notCreated']['email']['properties']);
        $this->assertNull($result['created']);

        $mailbox = $this->createMailbox();
        $this->assertSame(['email'], $this->changeEmail($this->admin, $mailbox, ['email' => $existing->email])['properties']);
        $this->assertSame(
            'There is a user with such email. Users and mailboxes can not have the same email addresses.',
            $this->changeEmail($this->admin, $mailbox, ['email' => $user->email])['messages']['email']
        );
        $this->assertNotContains($mailbox->fresh()->email, [$existing->email, $user->email]);
    }

    public function testOnlyAdminsCreateMailboxes()
    {
        $agent = $this->createUser();

        $this->actingAs($agent)->get('/mailbox/new')->assertStatus(403);
        $result = $this->mailboxApi($agent, 'Mailbox/set', ['create' => ['new' => ['name' => 'Mine']]]);
        $this->assertSame('forbidden', $result['notCreated']['new']['type']);
        $this->assertFalse(Mailbox::where('name', 'Mine')->exists());
    }

    // Settings.

    public function testAdminSavesSettings()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['name' => 'Customer Support', 'defaultAssignee' => 'replying', 'undoSeconds' => 0]));
        // Its email, a channel of its own: address, aliases, what its emails say.
        $this->assertNull($this->changeEmail($this->admin, $mailbox, [
            'aliases' => 'help@example.org', 'fromName' => 'custom', 'fromNameCustom' => 'The Support Team', 'signature' => '<p>Kind regards</p>',
        ]));
        $mailbox->refresh();
        $this->assertSame('Customer Support', $mailbox->name);
        $this->assertEquals(Mailbox::TICKET_ASSIGNEE_REPLYING, $mailbox->ticket_assignee);
        $this->assertSame(0, $mailbox->undoSeconds());
        $this->assertSame('help@example.org', $mailbox->aliases);
        $this->assertEquals(Mailbox::FROM_NAME_CUSTOM, $mailbox->from_name);
        $this->assertSame('The Support Team', $mailbox->from_name_custom);
        $this->assertStringContainsString('Kind regards', $mailbox->signature);

        $refused = $this->changeMailbox($this->admin, $mailbox, ['defaultAssignee' => 'nobody', 'undoSeconds' => 7, 'signature' => 'x']);
        $this->assertSame('invalidProperties', $refused['type']);
        $this->assertSame('Customer Support', $mailbox->fresh()->name);
    }

    /**
     * The chat options are in General; the chat channels' pages together in the list beside it.
     */
    public function testChatSettingsAndChannelLinksAreTogether()
    {
        $mailbox = $this->createMailbox();
        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['chatReopenDays' => 14, 'chatStartNew' => true]));
        $this->assertSame(14, $mailbox->fresh()->getMeta('chat_reopen_days'));
        $this->assertTrue($mailbox->fresh()->getMeta('chat_start_new'));

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.general', ['id' => $mailbox->getSlug()])));
        $this->assertSame(14, $data['settings']['chatReopenDays']);
        $this->assertTrue($data['settings']['chatStartNew']);
        $channels = array_column(array_filter($data['settings']['pages'], fn ($page) => $page['group'] == 'channels'), 'url');
        foreach (['mailboxes.web_chat', 'mailboxes.telegram', 'mailboxes.matrix', 'mailboxes.nostr'] as $route) {
            $this->assertContains(route($route, ['id' => $mailbox->getSlug()]), $channels, $route);
        }

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['chatStartNew' => false]));
        $this->assertNull($mailbox->fresh()->getMeta('chat_start_new'));
    }

    /**
     * @dataProvider invalidChatWindows
     */
    public function testChatWindowMustBeAWholeNumberOfDaysWithinBounds($value)
    {
        $mailbox = $this->createMailbox();
        $mailbox->setMetaParam('chat_reopen_days', 14, true);
        $refused = $this->changeMailbox($this->admin, $mailbox, ['chatReopenDays' => $value]);
        $this->assertSame(['chatReopenDays'], $refused['properties']);
        $this->assertNotEmpty($refused['messages']['chatReopenDays']);
        $this->assertSame(14, $mailbox->fresh()->getMeta('chat_reopen_days'));
    }

    public static function invalidChatWindows()
    {
        return [[''], [null], [0], [3651], [1.5], ['several']];
    }

    /**
     * The sidebar's Mailbox Settings: name and signature in a dialog. An agent with the
     * signature permission changes only the signature; others may not open it.
     */
    /**
     * Each mailbox has a color: a new one the first free one, in turn when all are taken;
     * shown as the bar on its conversations across mailboxes and on its sidebar icon.
     */
    public function testMailboxColors()
    {
        $taken = \App\Mailbox::pluck('accent')->filter()->all();
        $mailbox = $this->createMailbox([$this->admin]);
        $this->assertSame(collect(\FruitUI\Fruit::ACCENTS)->first(fn ($accent) => !in_array($accent, $taken)) ?? \FruitUI\Fruit::ACCENTS[0], $mailbox->fresh()->accent);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['accent' => 'green']));
        $this->assertSame('green', $mailbox->fresh()->accent);
        $this->assertSame(['accent'], $this->changeMailbox($this->admin, $mailbox, ['accent' => 'chartreuse'])['properties']);
        $this->assertSame('green', $mailbox->fresh()->accent);

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $mailbox->id])));
        $this->assertSame('green', $data['settings']['accent']);
        $this->assertSame(\FruitUI\Fruit::ACCENTS, $data['settingsChoices']['accents']);
        $this->assertStringStartsWith('Marks this mailbox\'s conversations', $this->words('mailboxes')['color_help']);
        $sidebar = $this->sidebarData($this->actingAs($this->admin)->get(route('mailboxes.view', ['id' => $mailbox->id]))->assertOk());
        $this->assertSame('green', collect($sidebar['mailboxes'])->firstWhere('id', (string) $mailbox->id)['accent']);
    }

    /**
     * The sidebar's mailbox menu leads to the mailbox's settings; someone who may only edit the
     * signature gets there too (its Email), and changes only that.
     */
    public function testMailboxSettingsFromTheSidebar()
    {
        $agent = $this->createUser();
        $signer = $this->createUser();
        $mailbox = $this->createMailbox([$agent, $signer], ['name' => 'Support']);
        $mailbox->users()->updateExistingPivot($signer->id, ['access' => json_encode([Mailbox::ACCESS_PERM_SIGNATURE])]);

        $settings = fn ($user) => collect($this->sidebarData($this->actingAs($user)->get(route('mailboxes.view', ['id' => $mailbox->id]))->assertOk())['mailboxes'])
            ->firstWhere('id', (string) $mailbox->id)['settingsUrl'];
        $this->assertSame(route('mailboxes.update', ['id' => 'support']), $settings($this->admin));
        $this->assertNull($settings($agent));

        $this->assertSame(route('mailboxes.update', ['id' => 'support']), $settings($signer));
        $this->actingAs($signer)->get(route('mailboxes.update', ['id' => $mailbox->id]))->assertRedirect(route('mailboxes.email', ['id' => $mailbox->id]));
        $email = $this->mailboxesPage($this->actingAs($signer)->get(route('mailboxes.email', ['id' => $mailbox->id])))['email'];
        $this->assertSame(['mayChangeAddress' => false, 'mayChangeSettings' => false, 'mayChangeSignature' => true, 'mayChangeConnection' => false], $email['myRights']);
        $this->assertSame(['address'], array_column($email['tabs'], 'id'));
        $this->assertNull($email['aliases']);
        $this->assertSame('forbidden', $this->changeMailbox($signer, $mailbox, ['name' => 'Hijacked', 'chatReopenDays' => 7, 'chatStartNew' => true])['type']);
        $this->assertSame('forbidden', $this->changeEmail($signer, $mailbox, ['email' => 'hijacked@example.org', 'signature' => '<p>Agent</p>'])['type']);
        $this->assertSame('forbidden', $this->changeEmail($signer, $mailbox, ['aliases' => 'hijacked@example.org'])['type']);
        $this->assertNull($this->changeEmail($signer, $mailbox, ['signature' => '<p>Agent</p>']));
        $this->assertNotSame('hijacked@example.org', $mailbox->fresh()->email);
        $this->assertSame('Support', $mailbox->fresh()->name);
        $this->assertStringContainsString('Agent', $mailbox->fresh()->signature);
        $this->assertNull($mailbox->fresh()->getMeta('chat_reopen_days'));
        $this->assertNull($mailbox->fresh()->getMeta('chat_start_new'));
    }

    /**
     * A mailbox's settings are in the mailbox, beside its folders: the list column holds its pages
     * (General, then each further page the user may open with its value, its channels together, Email
     * first), the open one current, and the page shows beside it under its title. Settings › Mailboxes
     * leads there; an ID in the address works too, and the page says its address by the short name.
     */
    public function testMailboxSettingsInTheMailbox()
    {
        $manager = $this->createUser();
        $mailbox = $this->createMailbox([$manager], ['name' => 'Support']);
        $mailbox->auto_reply_enabled = true;
        $mailbox->save();
        $mailbox->users()->updateExistingPivot($manager->id, ['access' => json_encode([Mailbox::ACCESS_PERM_PERMISSIONS])]);

        $list = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes')), 'app-mailboxes-data');
        $this->assertContains(['id' => (string) $mailbox->id, 'name' => 'Support', 'slug' => 'support', 'email' => $mailbox->email, 'accent' => $mailbox->accent, 'isArchived' => false], $list['mailboxes']['list']);
        $this->assertSame(route('mailboxes.update', ['id' => 'support']), str_replace(':id', 'support', \App\Misc\BrowserApp::config($this->admin)['urls']['mailbox_settings']));

        $response = $this->actingAs($this->admin)->get('/mailbox/support/settings')->assertOk()
            // The page beside the list drawn in the browser (js/app/router.js), in place of the mailbox's other pages.
            ->assertSeeInOrder(['>Settings</h1>', 'Support', 'data-app-mailbox-menu', 'data-app-routes="mailbox:'.$mailbox->id.' mailbox:support"', '>General</h1>'], false)
            ->assertDontSee('Connection Settings')->assertDontSee('This mailbox can&#039;t receive email yet.', false)
            // The inbox sidebar, not Settings'.
            ->assertSee('class="app-sidebar-data"', false)->assertDontSee('id="settings-search"', false);
        $data = $this->mailboxesPage($response);
        $pages = collect($data['settings']['pages'])->keyBy('label');
        $this->assertSame(['General', 'Permissions', 'Email', 'Website Chat', 'Telegram', 'Matrix', 'Nostr', 'Greeting', 'Auto Reply', 'AI', 'Documentation', 'Workflows', 'Saved Replies'], $pages->keys()->all());
        $this->assertSame([null, null, 'channels', 'channels', 'channels', 'channels', 'channels', 'messages', 'messages', null, null, null, null], $pages->pluck('group')->all());
        $this->assertSame('2 people', $pages['Permissions']['value']);
        $this->assertSame(['Needs Attention', true], [$pages['Email']['value'], $pages['Email']['problem']]);
        $this->assertSame('Tallport’s', $pages['Greeting']['value']);
        $this->assertSame('On', $pages['Auto Reply']['value']);
        $this->assertSame('mailboxes.general', $data['current']);
        $this->assertSame(route('mailboxes.general', ['id' => 'support']), $pages['General']['url']);
        // Those drawn in the browser, at their addresses in the list (js/app/mailboxsettings.js and the others).
        $urls = \App\Misc\BrowserApp::config($this->admin)['urls'];
        $routed = [
            'General' => 'mailbox_general', 'Permissions' => 'mailbox_permissions', 'Website Chat' => 'mailbox_web_chat', 'Telegram' => 'mailbox_telegram', 'Matrix' => 'mailbox_matrix',
            'Nostr' => 'mailbox_nostr', 'Greeting' => 'mailbox_greeting', 'Auto Reply' => 'mailbox_auto_reply', 'AI' => 'mailbox_ai', 'Documentation' => 'mailbox_documentation',
            'Workflows' => 'mailbox_workflows', 'Saved Replies' => 'mailbox_saved_replies',
        ];
        foreach ($routed as $label => $name) {
            $this->assertSame($pages[$label]['url'], str_replace(':id', 'support', $urls[$name]), $label);
        }
        // Saved with its button: its name and image go to customers.
        $this->assertSame('replyingIfUnassigned', $data['settings']['defaultAssignee']);
        $this->assertTrue($data['settings']['myRights']['mayRename']);

        // A further page, by its ID too (an older link): its row current, its title, its address.
        $response = $this->actingAs($this->admin)->get(route('mailboxes.permissions', ['id' => $mailbox->id]))->assertOk()
            ->assertSee('>Permissions</h1>', false)->assertSee('data-page-url="'.route('mailboxes.permissions', ['id' => 'support']).'"', false);
        $this->assertSame('mailboxes.permissions', $this->mailboxesPage($response)['current']);

        // Email, a channel like the others: its tabs (address, sending, fetching), its row current on
        // each; its auto reply is with the other channels'.
        $response = $this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => 'support']))->assertOk()
            ->assertSeeInOrder(['data-app-routes="mailbox:'.$mailbox->id.' mailbox:support"', '>Email</h1>'], false);
        $data = $this->mailboxesPage($response);
        $this->assertSame(['mailboxes.email', 'address'], [$data['current'], $data['emailTab']]);
        $this->assertSame(['Address', 'Sending Emails', 'Fetching Emails'], array_column($data['email']['tabs'], 'label'));
        $this->assertSame(route('mailboxes.connection.incoming', ['id' => 'support']), $data['email']['tabs'][2]['url']);
        // Each tab drawn in the browser at its address (js/app/mailboxemail.js), with what the tabs offer.
        $this->assertSame(array_column($data['email']['tabs'], 'url'), array_map(fn ($name) => str_replace(':id', 'support', $urls[$name]), ['mailbox_email', 'mailbox_email_sending', 'mailbox_email_fetching']));
        $this->assertNotEmpty($data['emailChoices']['editorVars']);
        $this->assertSame([['label' => 'Auto Reply', 'value' => 'The Mailbox’s', 'url' => route('mailboxes.auto_reply', ['id' => 'support']).'#auto-reply-email']], $data['email']['automaticMessages']);
        $this->assertSame([$mailbox->email, 'mailbox', ''], [$data['email']['email'], $data['email']['fromName'], $data['email']['emailHeader']]);
        foreach (['mailboxes.greeting', 'mailboxes.auto_reply'] as $page) {
            $this->assertSame($page, $this->mailboxesPage($this->actingAs($this->admin)->get(route($page, ['id' => 'support'])))['current'], $page);
        }
        foreach (['mailboxes.connection' => 'sending', 'mailboxes.connection.incoming' => 'fetching'] as $route => $tab) {
            $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route($route, ['id' => 'support']))->assertOk()->assertSee('>Email</h1>', false));
            $this->assertSame(['mailboxes.email', $tab], [$data['current'], $data['emailTab']], $tab);
        }
        $this->actingAs($this->admin)->get('/mailbox/elsewhere/settings/auto-reply')->assertNotFound();

        // In a narrow window the settings start with the list (the page under it, out of sight);
        // a page shows with Back to it.
        $this->withUnencryptedCookie('tallport_narrow', '1');
        $this->actingAs($this->admin)->get('/mailbox/support/settings')->assertOk()->assertDontSee('split-view--open', false);
        $this->actingAs($this->admin)->get('/mailbox/support/settings/general')->assertOk()->assertSee('split-view--open', false)
            ->assertSee('href="'.route('mailboxes.update', ['id' => 'support']).'"', false);
        $this->withUnencryptedCookie('tallport_narrow', '0');

        // Not connected: what it can't do yet (said with a way to set it up), and the tabs that need it.
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection', ['id' => 'support'])))['email'];
        $this->assertSame([true, false], [$email['canSend'], $email['canReceive']]);
        $this->assertSame([false, false, true], array_column($email['tabs'], 'needsAttention'));

        // Workflows and Saved Replies: pages of its settings too.
        $response = $this->actingAs($this->admin)->get(route('mailboxes.workflows', ['mailbox_id' => 'support']))->assertOk()->assertSee('>Workflows</h1>', false);
        $this->assertSame('mailboxes.workflows', $this->mailboxesPage($response)['current']);
        $response = $this->actingAs($this->admin)->get(route('mailboxes.saved_replies', ['id' => 'support']))->assertOk()->assertSee('>Saved Replies</h1>', false);
        $this->assertSame('mailboxes.saved_replies', $this->mailboxesPage($response)['current']);

        // Only its permissions (and the channels anyone managing it sets up): its menu's Mailbox Settings
        // leads there, and the list holds no General or Auto Reply.
        $this->assertSame(route('mailboxes.update', ['id' => 'support']), $this->sidebarData($this->actingAs($manager)->get(route('mailboxes.view', ['id' => 'support']))->assertOk())['mailboxes'][0]['settingsUrl']);
        $response = $this->actingAs($manager)->get(route('mailboxes.permissions', ['id' => 'support']))->assertOk()->assertSee('>Permissions</h1>', false);
        $this->assertSame(['Permissions', 'Matrix', 'Nostr'], array_column($this->mailboxesPage($response)['settings']['pages'], 'label'));
        $this->actingAs($manager)->get(route('mailboxes.update', ['id' => 'support']))->assertRedirect();
    }

    /**
     * Modules' pages are in the list too (mailboxes.settings.menu), at its end; an open one marks its
     * own row and gives the title, also when its route starts like one of ours (Nostr's announcements).
     */
    public function testModulePagesInTheList()
    {
        $this->createMailbox([], ['name' => 'Support']);
        \Eventy::addAction('mailboxes.settings.menu', function () {
            echo '<a href="https://tallport.test/mailbox/settings/1/nostr/announcements?a=1&amp;b=2" aria-current="page">Announcements &amp; News</a>';
        });

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.nostr', ['id' => 'support']))->assertSee('>Announcements &amp; News</h1>', false));
        $url = 'https://tallport.test/mailbox/settings/1/nostr/announcements?a=1&b=2';
        $this->assertSame([['label' => 'Announcements & News', 'url' => $url]], $data['settings']['modulePages']);
        $this->assertSame($url, $data['currentModule']);
        $this->assertNull($data['current']);
    }

    /**
     * The older addresses of a mailbox's settings pages lead to theirs in the mailbox.
     */
    public function testOlderSettingsAddressesLeadToTheMailbox()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);
        $workflow = new \App\Workflow();
        $workflow->id = 7;
        foreach ([
            '/mailbox/settings/'.$mailbox->id                          => '/mailbox/support/settings',
            '/mailbox/connection-settings/'.$mailbox->id.'/outgoing'   => '/mailbox/support/settings/email/sending',
            '/mailbox/connection-settings/'.$mailbox->id.'/incoming'   => '/mailbox/support/settings/email/fetching',
            '/mailbox/permissions/'.$mailbox->id                       => '/mailbox/support/settings/permissions',
            '/mailbox/settings/'.$mailbox->id.'/auto-reply'            => '/mailbox/support/settings/auto-reply',
            '/mailbox/settings/'.$mailbox->id.'/website-chat'          => '/mailbox/support/settings/website-chat',
            '/mailbox/'.$mailbox->id.'/telegram'                       => '/mailbox/support/settings/telegram',
            '/mailbox/settings/'.$mailbox->id.'/matrix'                => '/mailbox/support/settings/matrix',
            '/mailbox/settings/'.$mailbox->id.'/nostr'                 => '/mailbox/support/settings/nostr',
            '/mailbox/settings/'.$mailbox->id.'/ai'                    => '/mailbox/support/settings/ai',
            '/mailbox/settings/'.$mailbox->id.'/documentation'         => '/mailbox/support/settings/documentation',
            '/mailbox/workflows/'.$mailbox->id                         => '/mailbox/support/settings/workflows',
            '/mailbox/workflows/'.$mailbox->id.'/new'                  => '/mailbox/support/settings/workflows/new',
            '/mailbox/workflows/'.$mailbox->id.'/7'                    => '/mailbox/support/settings/workflows/7',
            '/mailbox/saved-replies/'.$mailbox->id.'?from=mailbox'     => '/mailbox/support/settings/saved-replies?from=mailbox',
            '/mailbox/saved-replies/'.$mailbox->id.'/new'              => '/mailbox/support/settings/saved-replies/new',
            '/mailbox/saved-replies/'.$mailbox->id.'/12/edit'          => '/mailbox/support/settings/saved-replies/12',
            // 2.53's, before Email had a page.
            '/mailbox/support/settings/connection'                    => '/mailbox/support/settings/email/sending',
            '/mailbox/support/settings/connection/incoming'           => '/mailbox/support/settings/email/fetching',
            // 2.55's: Email's auto reply, all channels' now.
            '/mailbox/support/settings/email/auto-reply'              => '/mailbox/support/settings/auto-reply',
        ] as $old => $new) {
            $this->actingAs($this->admin)->get($old)->assertStatus(301)->assertRedirect(url($new));
        }
    }

    /**
     * A mailbox's Email and connection settings save in the background: what's wrong is said (on the
     * field's row), nothing saved then; workers restart only for connection settings that changed.
     */
    public function testSettingsSaveAsTheyChange()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);

        $this->assertSame(['email'], $this->changeEmail($this->admin, $mailbox, ['email' => 'not an address'])['properties']);
        $this->assertNotSame('not an address', $mailbox->fresh()->email);

        $sending = ['sendingMethod' => 'phpMail', 'smtpServer' => '', 'smtpPort' => null, 'smtpEncryption' => 'none'];
        $this->assertNull($this->changeEmail($this->admin, $mailbox, $sending));
        \Cache::forget('illuminate:queue:restart');
        $this->assertNull($this->changeEmail($this->admin, $mailbox, $sending));
        $this->assertFalse(\Cache::has('illuminate:queue:restart'), 'Nothing changed: the workers keep running.');
        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['smtpServer' => 'smtp.example.org']));
        $this->assertTrue(\Cache::has('illuminate:queue:restart'), 'Changed: they restart with it.');
    }

    /**
     * Signature errors and empty signatures give a page, not a 500 (M2, M3).
     */
    public function testSignatureEdgeCases()
    {
        $mailbox = $this->createMailbox([], ['signature' => '<p>Old</p>']);

        $this->assertSame(['signature'], $this->changeEmail($this->admin, $mailbox, ['signature' => ['not', 'a', 'string']])['properties']);
        $this->assertStringContainsString('Old', $mailbox->fresh()->signature);

        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['signature' => '']));
        $this->assertSame('', (string)$mailbox->fresh()->signature);
    }

    public function testMemberWithoutManagePermissionCannotChangeSettings()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent], ['name' => 'Support']);

        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id.'/settings/general')->assertStatus(403);
        $this->assertSame('notFound', $this->changeMailbox($agent, $mailbox, ['name' => 'Hijacked'])['type']);
        $this->assertSame([(string) $mailbox->id], $this->mailboxApi($agent, 'MailboxSettings/get', ['ids' => [(string) $mailbox->id]])['notFound']);
        $this->assertSame('Support', $mailbox->fresh()->name);
    }

    public function testManagerCanEditSettingsButNotNameOrEmail()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent], ['name' => 'Support']);
        $mailbox->users()->updateExistingPivot($agent->id, ['access' => json_encode([Mailbox::ACCESS_PERM_EDIT])]);

        $this->assertSame('forbidden', $this->changeMailbox($agent, $mailbox, ['name' => 'Renamed by manager'])['type']);
        $this->assertSame('forbidden', $this->changeMailbox($agent, $mailbox, ['isArchived' => true])['type']);
        $this->assertNull($this->changeMailbox($agent, $mailbox, ['accent' => 'pink', 'chatReopenDays' => 3]));
        $this->assertSame('forbidden', $this->changeEmail($agent, $mailbox, ['email' => 'other@example.org', 'aliases' => 'help@example.org'])['type']);
        $this->assertNull($this->changeEmail($agent, $mailbox, ['aliases' => 'help@example.org']));

        $mailbox->refresh();
        $this->assertSame('Support', $mailbox->name);
        $this->assertFalse($mailbox->isArchived());
        $this->assertSame('pink', $mailbox->accent);
        $this->assertNotSame('other@example.org', $mailbox->email);
        $this->assertSame('help@example.org', $mailbox->aliases);
        $rights = $this->mailboxesPage($this->actingAs($agent)->get(route('mailboxes.general', ['id' => $mailbox->getSlug()])))['settings']['myRights'];
        $this->assertSame(['mayChangeGeneral' => true, 'mayRename' => false, 'mayChangePermissions' => false, 'mayChangeOwnPermissions' => false], $rights);
    }

    public function testArchivedMailboxIsHiddenFromMembers()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent], ['name' => 'Old mailbox']);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['isArchived' => true]));

        $this->assertEquals(Mailbox::STATE_ARCHIVED, $mailbox->fresh()->state);
        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id)->assertStatus(403);
        $this->actingAs($agent)->get('/')->assertDontSee('Old mailbox');
    }

    // Access.

    /**
     * Permissions: who opens the mailbox, and everyone's settings in it; admins open every mailbox
     * and keep their other settings (mute).
     */
    public function testPermissionsGrantAndRevokeAccess()
    {
        $staying = $this->createUser();
        $leaving = $this->createUser();
        $mailbox = $this->createMailbox([$leaving]);
        $this->admin->mailboxes()->syncWithoutDetaching([$mailbox->id => ['mute' => true]]);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, [
            'access' => [(string) $staying->id],
            'people' => [
                ['id' => (string) $staying->id, 'hideFromAssign' => true, 'permissions' => [Mailbox::ACCESS_PERM_AUTO_REPLIES]],
                ['id' => (string) $this->admin->id, 'hideFromAssign' => true, 'permissions' => []],
            ],
        ]));

        $this->assertTrue($mailbox->userHasAccess($staying->id));
        $this->assertFalse($mailbox->userHasAccess($leaving->id));
        $this->assertTrue($staying->fresh()->hasManageMailboxPermission($mailbox->id, Mailbox::ACCESS_PERM_AUTO_REPLIES));
        $this->assertFalse($staying->fresh()->hasManageMailboxPermission($mailbox->id, Mailbox::ACCESS_PERM_EDIT));
        $this->assertTrue($mailbox->users()->where('users.id', $this->admin->id)->exists(), 'Admins are always attached.');
        $this->assertEquals(1, \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $this->admin->id])->value('mute'));
        $this->assertEquals(1, \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $staying->id])->value('hide'));

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.permissions', ['id' => $mailbox->id])));
        $this->assertSame([(string) $staying->id], $data['settings']['access']);
        $people = collect($data['settings']['people'])->keyBy('id');
        $this->assertSame([Mailbox::ACCESS_PERM_AUTO_REPLIES], $people[(string) $staying->id]['permissions']);
        $this->assertSame(Mailbox::$access_permissions, $people[(string) $this->admin->id]['permissions']);
        $this->assertTrue($people[(string) $this->admin->id]['isYou']);
        $this->assertSame('2 people', collect($data['settings']['pages'])->firstWhere('label', 'Permissions')['value']);

        // Not one of the users, or not a permission: nothing changes.
        foreach ([['access' => [(string) $this->admin->id]], ['access' => ['999999']], ['people' => [['id' => (string) $staying->id, 'permissions' => ['fly']]]]] as $patch) {
            $this->assertSame('invalidProperties', $this->changeMailbox($this->admin, $mailbox, $patch)['type'], json_encode($patch));
        }
        $this->assertTrue($mailbox->userHasAccess($staying->id));
    }

    /**
     * Someone with the Permissions permission changes who opens the mailbox, but not their own
     * permissions.
     */
    public function testOnlyAdminsAndPermissionManagersEditAccess()
    {
        $agent = $this->createUser();
        $other = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);

        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id.'/settings/permissions')->assertStatus(403);
        $this->assertSame('notFound', $this->changeMailbox($agent, $mailbox, ['access' => []])['type']);

        $mailbox->users()->updateExistingPivot($agent->id, ['access' => json_encode([Mailbox::ACCESS_PERM_PERMISSIONS])]);
        \Cache::flush();
        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id.'/settings/permissions')->assertStatus(200);
        $this->assertNull($this->changeMailbox($agent, $mailbox, [
            'access' => [(string) $agent->id, (string) $other->id],
            'people' => [
                ['id' => (string) $agent->id, 'hideFromAssign' => false, 'permissions' => Mailbox::$access_permissions],
                ['id' => (string) $other->id, 'hideFromAssign' => false, 'permissions' => [Mailbox::ACCESS_PERM_EDIT]],
            ],
        ]));
        $this->assertTrue($mailbox->userHasAccess($other->id));
        $this->assertTrue($other->fresh()->hasManageMailboxPermission($mailbox->id, Mailbox::ACCESS_PERM_EDIT));
        $this->assertSame([Mailbox::ACCESS_PERM_PERMISSIONS], json_decode(\DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $agent->id])->value('access'), true));
        $this->assertSame('forbidden', $this->changeMailbox($agent, $mailbox, ['accent' => 'red'])['type']);
    }

    // Auto reply.

    public function testAutoReplySettings()
    {
        $mailbox = $this->createMailbox();
        $default = fn (array $text) => $this->changeAutomaticMessages($this->admin, $mailbox, ['autoReply' => ['isEnabled' => true, 'texts' => ['default' => $text]]]);

        $this->assertSame(['autoReply/mailbox/default/subject'], array_keys($default(['message' => '<p>Thanks!</p>'])['messages']));
        $this->assertFalse((bool)$mailbox->fresh()->auto_reply_enabled);

        // Without a message: a validation error, not a 500 (M5).
        $this->assertSame(['autoReply/mailbox/default'], array_keys($default(['subject' => 'We got it'])['messages']));

        $this->assertNull($default(['subject' => 'We got it', 'message' => '<p>Thanks!</p>']));

        $mailbox->refresh();
        $this->assertTrue((bool)$mailbox->auto_reply_enabled);
        $this->assertSame('We got it', $mailbox->auto_reply_subject);
        $this->assertStringContainsString('Thanks!', $mailbox->auto_reply_message);

        // Off: the mailbox's texts stay as they are (the page sends none).
        $this->assertNull($this->changeAutomaticMessages($this->admin, $mailbox, ['autoReply' => ['isEnabled' => false]]));
        $mailbox->refresh();
        $this->assertFalse((bool)$mailbox->auto_reply_enabled);
        $this->assertSame('We got it', $mailbox->auto_reply_subject);
        $this->assertStringContainsString('Thanks!', $mailbox->auto_reply_message);
    }

    // Connection settings.

    public function testIncomingConnectionSettingsStorePasswordEncrypted()
    {
        config(['app.remote_host_white_list' => '127.0.0.1']);
        $mailbox = $this->createMailbox();

        $this->assertNull($this->changeEmail($this->admin, $mailbox, [
            'fetchingServer' => '127.0.0.1', 'fetchingPort' => 993, 'fetchingUsername' => 'support@example.org', 'fetchingPassword' => 'imap-secret',
            'fetchingProtocol' => 'imap', 'fetchingEncryption' => 'ssl', 'validateCertificate' => true,
        ]));

        $mailbox->refresh();
        $this->assertSame('127.0.0.1', $mailbox->in_server);
        $this->assertEquals(993, $mailbox->in_port);
        $this->assertSame('imap-secret', $mailbox->in_password);
        $this->assertNotSame('imap-secret', \DB::table('mailboxes')->where('id', $mailbox->id)->value('in_password'), 'Stored encrypted.');

        $this->assertTrue((bool) $mailbox->in_validate_cert);
        $this->assertEquals(Mailbox::IN_ENCRYPTION_SSL, $mailbox->in_encryption);

        // Shown masked; saving the masked password again keeps the real one.
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection.incoming', ['id' => $mailbox->id])))['email'];
        $this->assertSame([str_repeat('*', strlen('imap-secret')), 'imap', 993, 'ssl'], [$email['fetchingPassword'], $email['fetchingProtocol'], $email['fetchingPort'], $email['fetchingEncryption']]);
        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['fetchingServer' => '127.0.0.1', 'fetchingPassword' => '*****']));
        $this->assertSame('imap-secret', $mailbox->fresh()->in_password);
    }

    public function testMailDeliveredByTheMailServerNeedsNoFetching()
    {
        $mailbox = $this->createMailbox();
        $this->assertFalse($mailbox->isInActive());

        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['fetchingProtocol' => 'mailServer']));

        // Receiving is set up: no warnings, and nothing to fetch.
        $mailbox->refresh();
        $this->assertTrue($mailbox->isInActive());
        $this->assertTrue($mailbox->isDeliveredByMailServer());
        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection.incoming', ['id' => $mailbox->id])));
        $this->assertSame(['mailServer', true], [$data['email']['fetchingProtocol'], $data['email']['canReceive']]);
        $this->assertContains(['id' => 'mailServer', 'name' => 'Mail Server (Direct Delivery)'], $data['emailChoices']['protocols']);
        $this->artisan('tallport:fetch-emails')->doesntExpectOutputToContain('Mailbox: '.$mailbox->name)->assertSuccessful();
    }

    public function testIncomingServerMustNotBeInternal()
    {
        $mailbox = $this->createMailbox();

        $refused = $this->changeEmail($this->admin, $mailbox, ['fetchingServer' => '10.0.0.1', 'fetchingPort' => 993, 'fetchingUsername' => 'u', 'fetchingPassword' => 'p']);
        $this->assertSame(['fetchingServer'], $refused['properties']);

        $this->assertNull($mailbox->fresh()->in_server);
    }

    public function testOutgoingConnectionSettings()
    {
        $mailbox = $this->createMailbox();

        $this->assertNull($this->changeEmail($this->admin, $mailbox, ['sendingMethod' => 'sendmail']));
        $this->assertEquals(Mailbox::OUT_METHOD_SENDMAIL, $mailbox->fresh()->out_method);

        // SMTP needs its server and port.
        $refused = $this->changeEmail($this->admin, $mailbox, ['sendingMethod' => 'smtp', 'smtpServer' => '', 'smtpPort' => null]);
        $this->assertSame(['smtpServer', 'smtpPort'], $refused['properties']);
        $this->assertSame('The SMTP Server field is required.', $refused['messages']['smtpServer']);
        $this->assertEquals(Mailbox::OUT_METHOD_SENDMAIL, $mailbox->fresh()->out_method);
        $this->assertSame(['sendingMethod'], $this->changeEmail($this->admin, $mailbox, ['sendingMethod' => 'pigeon'])['properties']);
        $this->assertSame(['nonsense'], $this->changeEmail($this->admin, $mailbox, ['nonsense' => 1])['properties']);
    }

    public function testConnectionSettingsAreAdminOnly()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $mailbox->users()->updateExistingPivot($agent->id, ['access' => json_encode([Mailbox::ACCESS_PERM_EDIT])]);

        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id.'/settings/email/sending')->assertStatus(403);
        $this->actingAs($agent)->get('/mailbox/'.$mailbox->id.'/settings/email/fetching')->assertStatus(403);
        $this->assertSame('forbidden', $this->changeEmail($agent, $mailbox, ['sendingMethod' => 'sendmail'])['type']);
        $this->assertSame('forbidden', $this->changeEmail($agent, $mailbox, ['fetchingProtocol' => 'mailServer'])['type']);
        $email = $this->mailboxApi($agent, 'MailboxEmail/get', ['ids' => [(string) $mailbox->id]])['list'][0];
        $this->assertSame([null, null, ['address']], [$email['smtpPassword'], $email['fetchingServer'], array_column($email['tabs'], 'id')]);
        foreach (['testSending', 'testFetching', 'imapFolders', 'newWebhookUrls'] as $method) {
            $this->assertSame(['error' => 'forbidden'], $this->mailboxApi($agent, 'MailboxEmail/'.$method, ['mailboxId' => (string) $mailbox->id, 'to' => 'me@example.org']), $method);
        }
        $this->assertSame(['error' => 'forbidden'], $this->mailboxApi($agent, 'MailboxEmail/disconnect', ['mailboxId' => (string) $mailbox->id, 'from' => 'sending']));
        // A stranger doesn't see it at all.
        $stranger = $this->createUser();
        $this->assertSame([(string) $mailbox->id], $this->mailboxApi($stranger, 'MailboxEmail/get', ['ids' => [(string) $mailbox->id]])['notFound']);
        $this->assertSame('notFound', $this->changeEmail($stranger, $mailbox, ['aliases' => 'x@example.org'])['type']);
    }

    // Tests and ajax actions.

    public function testSendTestEmail()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);

        $answer = $this->mailboxApi($this->admin, 'MailboxEmail/testSending', ['mailboxId' => (string) $mailbox->id, 'to' => 'me@example.org']);

        $this->assertTrue($answer['sent'], json_encode($answer));
        $this->assertSame('me@example.org', \Option::get('send_test_to'));
        $emails = $this->sentEmailsTo('me@example.org');
        $this->assertCount(1, $emails);
        $this->assertSame('test.mailbox', $emails[0]->getHeaders()->get('X-Tallport-Mail-Type')->getFieldBody());
        $this->assertSame([$mailbox->email], array_keys($emails[0]->getFrom()));
        $this->assertEquals(SendLog::MAIL_TYPE_TEST, SendLog::where('email', 'me@example.org')->value('mail_type'));
    }

    public function testMuteMailbox()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);

        $this->mailboxApi($agent, 'Mailbox/set', ['update' => [(string) $mailbox->id => ['isMuted' => true]]]);

        $this->assertEquals(1, \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $agent->id])->value('mute'));
    }

    public function testDeleteMailboxNeedsPasswordAndRemovesEverything()
    {
        $mailbox = $this->createMailbox();
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email]));
        $conversation_id = Conversation::where('mailbox_id', $mailbox->id)->value('id');

        $id = (string) $mailbox->id;
        foreach ([[], ['password' => 'wrong']] as $password) {
            $wrong = $this->mailboxApi($this->admin, 'Mailbox/set', ['destroy' => [$id]] + $password)['notDestroyed'][$id];
            $this->assertSame('Please double check your password, and try again', $wrong['messages']['password']);
        }
        $this->assertNotNull(Mailbox::find($mailbox->id));

        $this->assertSame([$id], $this->mailboxApi($this->admin, 'Mailbox/set', ['destroy' => [$id], 'password' => 'admin-password'])['destroyed']);

        $this->assertNull(Mailbox::find($mailbox->id));
        $this->assertNull(Conversation::find($conversation_id));
        $this->assertSame(0, Folder::where('mailbox_id', $mailbox->id)->count());
        $this->assertSame('notFound', $this->mailboxApi($this->admin, 'Mailbox/set', ['destroy' => [$id], 'password' => 'admin-password'])['notDestroyed'][$id]['type']);
    }

    public function testDeletingMailboxesIsAdminOnly()
    {
        $agent = $this->createUser(['password' => \Hash::make('agent-password')]);
        $mailbox = $this->createMailbox([$agent]);
        $id = (string) $mailbox->id;

        $this->assertSame('forbidden', $this->mailboxApi($agent, 'Mailbox/set', ['destroy' => [$id], 'password' => 'agent-password'])['notDestroyed'][$id]['type']);
        $this->assertNotNull(Mailbox::find($mailbox->id));
        $this->assertSame('forbidden', $this->mailboxApi($agent, 'Mailbox/set', ['update' => [$id => ['name' => 'Mine']]])['notUpdated'][$id]['type']);
    }
}
