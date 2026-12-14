<?php

namespace Tests\Feature;

use App\Misc\BrowserApp;
use App\User;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The app the browser runs (public/js/app): what a page gives it to start (its modules, what it
 * needs to know, a folder's first conversations) and the words and icons it shows.
 */
class BrowserAppTest extends FeatureTestCase
{
    use CallsJmap;

    public function testThePageStartsTheApp()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $page = $this->actingAs($agent)->get('/mailbox/'.$mailbox->id)->assertOk()->getContent();

        // The libraries, FruitUI's components and the app's own modules, each versioned by its file.
        $this->assertTrue((bool) preg_match('#<script type="importmap"[^>]*>(.*?)</script>#s', $page, $match));
        $imports = json_decode($match[1], true)['imports'];
        foreach (['preact', 'preact/hooks', '@preact/signals', 'htm/preact', 'fruitui/preact'] as $module) {
            $this->assertArrayHasKey($module, $imports);
        }
        $this->assertStringContainsString('/vendor/fruitui/preact.js?v=', $imports['fruitui/preact']);
        $this->assertSame(asset('js/app/list.js').'?v='.filemtime(public_path('js/app/list.js')), $imports[asset('js/app/list.js')]);
        $this->assertStringContainsString('<link rel="modulepreload" href="'.$imports['preact'].'"', $page);
        $this->assertStringContainsString('<script type="module" src="'.BrowserApp::entry().'"', $page);
        $this->assertSame(BrowserApp::wordsUrl(), $imports['tallport/labels'], 'Its words, a module of their own.');

        // Who the user is, their words, the API.
        $this->assertTrue((bool) preg_match('#<script type="application/json" id="app-config">(.*?)</script>#s', $page, $match));
        $config = json_decode($match[1], true);
        $this->assertSame((string) $agent->id, $config['user']);
        $this->assertSame(route('jmap.api'), $config['api']['url']);
        $this->assertFalse($config['may_delete'], 'An agent may not delete conversations by default.');
        $this->assertSame(url('/conversation/0'), $config['share_url']);
        $this->assertSame('5m', $config['times']['m'][5]);

        // A folder's list starts with the API's answers (an empty folder: none).
        $this->assertSame([], $this->listedIds($this->actingAs($agent)->get('/mailbox/'.$mailbox->id)));
        // The inbox's addresses (js/app/inboxpage.js): folders by their words.
        $this->assertSame(array_values(\App\Misc\Addresses::FOLDER_WORDS), $config['folder_words']);
        $this->assertSame('unassigned', $config['folder_words'][0], 'A mailbox\'s address alone: its Unassigned.');
    }

    /**
     * The alerts above the inbox's list: what the last request said (once), and what modules and
     * the app add (flash_messages.flashes) on every page, the app's too (its config).
     */
    public function testTheInboxGivesItsAlerts()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        \Eventy::addFilter('flash_messages.flashes', fn ($flashes) => array_merge($flashes ?: [], [
            ['type' => 'warning', 'text' => 'Sending <fails>', 'title' => 'Check the mailbox', 'action' => ['url' => url('/mailboxes'), 'label' => 'Fix It']],
        ]));

        $page = $this->actingAs($agent)->withSession(['flash_success' => 'Saved & done'])->get('/mailbox/'.$mailbox->id)->assertOk();
        $this->assertSame([
            ['tone' => 'success', 'html' => 'Saved &amp; done'],
            ['tone' => 'warning', 'html' => '<p><strong>Check the mailbox</strong></p><p>Sending &lt;fails&gt;</p>', 'action' => ['url' => url('/mailboxes'), 'label' => 'Fix It']],
        ], $this->inboxData($page)['alerts']);
        $this->assertSame([['tone' => 'warning', 'html' => '<p><strong>Check the mailbox</strong></p><p>Sending &lt;fails&gt;</p>', 'action' => ['url' => url('/mailboxes'), 'label' => 'Fix It']]], BrowserApp::config($agent)['alerts']);
    }

    /**
     * The sidebar (js/app/sidebar.js) as the server decides it: the mailboxes and folders modules
     * leave (menu.mailboxes, mailbox.folders), and what their hooks print, each in its place; in
     * Settings only its footer is drawn by the browser.
     */
    public function testTheSidebarCarriesWhatModulesAdd()
    {
        $agent = $this->createUser();
        $support = $this->createMailbox([$agent], ['name' => 'Support']);
        $sales = $this->createMailbox([$agent], ['name' => 'Sales']);
        \Eventy::addFilter('menu.mailboxes', fn ($mailboxes) => $mailboxes->reject(fn ($mailbox) => $mailbox->id == $sales->id));
        \Eventy::addFilter('mailbox.folders', fn ($folders) => $folders->reject(fn ($folder) => $folder->type == \App\Folder::TYPE_CLOSED));
        $printed = [
            'menu.mailbox_single.before_name' => '<b>before</b>', 'menu.mailbox_single.after_name' => '<b>after</b>',
            'mailbox.sidebar.buttons' => '<li>button</li>', 'mailbox.after_sidebar_buttons' => '<p>below</p>', 'menu.append' => '<li>appended</li>',
            'menu.user.name_append' => '<i>name</i>', 'menu_right.user.after_profile' => '<li>profile</li>',
        ];
        foreach ($printed as $hook => $html) {
            \Eventy::addAction($hook, function () use ($html) {
                echo $html;
            });
        }

        $page = $this->actingAs($agent)->get('/mailbox/'.$support->id)->assertOk();
        $sidebar = $this->sidebarData($page);
        $this->assertSame([(string) $support->id], array_column($sidebar['mailboxes'], 'id'));
        $mailbox = $sidebar['mailboxes'][0];
        $this->assertNotContains('Closed', array_column($mailbox['folders'], 'name'));
        $this->assertSame(['<b>before</b>', '<b>after</b>', '<li>button</li>'], [$mailbox['beforeName'], $mailbox['afterName'], $mailbox['buttons']]);
        $this->assertSame(['<p>below</p>', '<li>appended</li>'], [$sidebar['afterButtons'], $sidebar['append']]);
        $account = $this->accountData($page);
        $this->assertSame(['<i>name</i>', '<li>profile</li>'], [$account['nameAppend'], $account['afterProfile']]);
        $this->assertStringNotContainsString('<b>before</b>', $page->getContent(), 'Printed into the data only.');

        // Settings: its own sidebar, from its own data.
        $settings = $this->get(route('own.preferences'))->assertOk();
        $this->settingsSidebarData($settings);
        $this->assertStringNotContainsString('app-sidebar-data', $settings->getContent());
    }

    /**
     * Settings' sidebar: Manage carries what modules add, where they add it; the operator's rows
     * (Modules, Status) and admins' (the app's settings, Mailboxes, Logs) only for them.
     */
    public function testSettingsSidebarCarriesWhatModulesAdd()
    {
        $admin = $this->createAdmin();
        foreach (['menu.manage.after_mailboxes' => '<li>after</li>', 'menu.manage.append' => '<li>appended</li>'] as $hook => $html) {
            \Eventy::addAction($hook, function () use ($html) {
                echo $html;
            });
        }
        \Cache::put(\App\Http\Controllers\SystemController::PROBLEM_COUNT_CACHE, 2, 60);

        $sidebar = $this->settingsSidebarData($this->actingAs($admin)->get(route('own.preferences'))->assertOk());
        $manage = end($sidebar['groups']);
        $this->assertSame('Manage', $manage['heading']);
        $this->assertSame(
            [route('mailboxes'), '<li>after</li>', route('users'), route('modules'), route('system'), route('logs'), '<li>appended</li>'],
            array_map(fn ($row) => $row['url'] ?? $row['html'], $manage['rows'])
        );
        $status = $manage['rows'][4];
        $this->assertSame([2, 'Status, 2 need attention'], [$status['badge'], $status['label']]);
        $this->assertNull($sidebar['current'], 'A page drawn in the browser says its own row.');

        // An agent who may edit users: Manage with Users and what modules add; no settings of the app's.
        $agent = $this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]);
        $sidebar = $this->settingsSidebarData($this->actingAs($agent)->get(route('own.preferences'))->assertOk());
        $this->assertSame([null, 'Manage'], array_column($sidebar['groups'], 'heading'));
        $this->assertSame(['<li>after</li>', route('users'), '<li>appended</li>'], array_map(fn ($row) => $row['url'] ?? $row['html'], end($sidebar['groups'])['rows']));
    }

    /**
     * Sidebar/get: the app's sidebar or Settings', for a page drawn without the server's.
     */
    public function testSidebarsForPagesDrawnInTheBrowser()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent], ['name' => 'Support']);

        $app = $this->result('Sidebar/get', ['kind' => 'app'], $agent);
        $this->assertSame('app', $app['kind']);
        $this->assertSame([(string) $mailbox->id], array_column($app['sidebar']['mailboxes'], 'id'));
        $this->assertNotNull($this->sidebarFolder($app['sidebar'], 'Unassigned', $mailbox->id));
        $this->assertArrayHasKey('counts', $app['sidebar']);

        $settings = $this->result('Sidebar/get', ['kind' => 'settings'], $agent);
        $this->assertSame($agent->getFullName(), $settings['sidebar']['account']['name']);
        $this->assertSame([route('own.profile'), route('own.security'), route('own.preferences'), route('own.notifications'), route('own.api_keys')],
        array_column($settings['sidebar']['groups'][0]['rows'], 'url'));

        $this->assertSame('invalidArguments', $this->failure('Sidebar/get', ['kind' => 'mailboxes'], $agent));
        $this->assertSame('invalidArguments', $this->failure('Sidebar/get', [], $agent));
    }

    /**
     * The dashboard, drawn in the browser (js/app/dashboard.js): its page brings Dashboard/get's answer;
     * a card per mailbox with its main folders, one not ready with the way to set it up, and what
     * modules add.
     */
    public function testTheDashboard()
    {
        $admin = $this->createAdmin();
        $ready = $this->createMailbox([$admin], ['name' => 'Bravo']);
        // Ready: its email delivered by the mail server; Alpha's not received yet.
        $ready->in_protocol = \App\Mailbox::IN_PROTOCOL_MAIL_SERVER;
        $ready->save();
        $unready = $this->createMailbox([$admin], ['name' => 'Alpha']);
        $this->receiveEmail($ready, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $ready->email, 'subject' => 'Waiting']));
        \Eventy::addAction('dash_card.before_mailbox_name', function ($mailbox) {
            echo '<i>'.$mailbox->id.'</i>';
        });
        \Eventy::addFilter('dashboard.after', fn () => '<p>after</p>');

        $page = $this->actingAs($admin)->get(route('dashboard', ['dashboard' => 1]))->assertOk()->getContent();
        $this->assertTrue((bool) preg_match('#<script type="application/json" class="app-dashboard-data">(.*?)</script>#s', $page, $match));
        $dashboard = collect(json_decode($match[1], true)['methodResponses'])->firstWhere(2, 'd')[1];
        $this->assertEquals($dashboard, $this->result('Dashboard/get', [], $admin));
        $this->assertSame(['Alpha', 'Bravo'], array_column($dashboard['mailboxes'], 'name'), 'By name.');
        $this->assertSame('<p>after</p>', $dashboard['after']);
        [$alpha, $bravo] = $dashboard['mailboxes'];
        $this->assertFalse($alpha['isReady']);
        $this->assertSame([], $alpha['folders']);
        $this->assertSame(route('mailboxes.connection.incoming', ['id' => $unready->getSlug()]), $alpha['configureUrl']);
        $this->assertSame('<i>'.$unready->id.'</i>', $alpha['beforeName']);
        $this->assertTrue($bravo['isReady']);
        $unassigned = collect($bravo['folders'])->firstWhere('name', 'Unassigned');
        $this->assertSame(1, $unassigned['count']);
        $this->assertNotNull($unassigned['waitingSince']);
        $this->assertSame(route('mailboxes.update', ['id' => $ready->getSlug()]), $bravo['settingsUrl']);

        // An agent without mailboxes: welcomed; an admin without them: Manage Mailboxes.
        $agent = $this->createUser();
        $this->assertSame([[], false], array_values(array_intersect_key($this->result('Dashboard/get', [], $agent), ['mailboxes' => 1, 'mayManage' => 1])));
    }

    /**
     * Its words in each language (the app's, or FruitUI's for its own components).
     */
    public function testItsWordsAreTranslated()
    {
        $fruit = fn ($locale) => json_decode((string) @file_get_contents(base_path('vendor/fruitui/fruitui/lang/'.$locale.'.json')), true) ?: [];
        foreach (config('app.locales') as $locale) {
            if ($locale == 'en') {
                continue;
            }
            $lines = (json_decode((string) file_get_contents(resource_path('lang/'.$locale.'.json')), true) ?: []) + $fruit($locale);
            foreach (array_merge([BrowserApp::LABELS], BrowserApp::PAGE_LABELS, BrowserApp::PAGE_KEYWORDS) as $labels) {
                foreach ($labels as $key => $text) {
                    $this->assertArrayHasKey($text, $lines, $locale.': '.$key);
                }
            }
        }
        app()->setLocale('nl');
        $this->assertSame(__('Undo'), BrowserApp::words()['app']['undo']);
    }

    /**
     * Its words come as a module, the same for everyone with the language (no login needed), kept
     * by the browser until they change: their address changes with them.
     */
    public function testItsWordsAreAModuleKeptUntilTheyChange()
    {
        $response = $this->get(route('app.labels', ['locale' => 'nl']))->assertOk();
        $this->assertStringStartsWith('text/javascript', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('immutable', $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('export default {"app":{', $response->getContent());
        $this->assertSame(__('Undo', [], 'nl'), $this->words(null, 'nl')['undo']);
        $this->get(route('app.labels', ['locale' => 'xx']))->assertNotFound();

        // This installation's name and sizes in them.
        config(['app.name' => 'Helpdesk Test', 'app.user_photo_size' => 64]);
        $this->assertSame('Image will be re-sized to 64x64. JPG, GIF, PNG accepted.', $this->words('users')['photo_help']);
        $this->assertSame('Notify me when another Helpdesk Test user replies or adds a note…', $this->words('preferences')['notify_user']);
        $this->assertStringNotContainsString('<', $this->words('mailboxes')['from_name_help']);
        $address = BrowserApp::wordsUrl();
        config(['app.name' => 'Another Name']);
        $this->assertNotSame($address, BrowserApp::wordsUrl(), 'Changed: another address.');
    }

    /**
     * A page's words join the app's (js/app/config.js addLabels) and stay when the page is left in
     * place: one by the name of one of the app's says the same, or it would change the app's.
     */
    /**
     * Settings pages the browser draws (js/app/router.js): in the settings' drill-down, at the
     * addresses the app knows, for those who may see them; the inbox in the app's place.
     */
    public function testSettingsPagesAreDrawnInTheBrowser()
    {
        $admin = $this->createAdmin();
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);

        $this->actingAs($agent)->get(route('own.preferences'))->assertOk()->assertSee('data-app-routes', false);
        $this->actingAs($agent)->get(route('mailboxes.view', ['id' => $mailbox->id]))->assertOk()->assertSee('data-app-routes="app"', false);

        $config = BrowserApp::config($agent);
        $this->assertSame([false, false, $agent->email], [$config['is_admin'], $config['may_manage_users'], $config['email']]);
        $this->assertSame([route('users.profile', ['id' => ':id']), route('own.api_keys')], [$config['urls']['user_profile'], $config['urls']['own_api_keys']]);
        $this->assertTrue(BrowserApp::config($admin)['may_manage_users']);
        $this->assertTrue(BrowserApp::config($this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]))['may_manage_users']);
    }

    public function testPageWordsKeepTheAppsWords()
    {
        foreach (BrowserApp::PAGE_LABELS as $page => $labels) {
            foreach (array_intersect_key($labels, BrowserApp::LABELS) as $key => $text) {
                $this->assertSame(BrowserApp::LABELS[$key], $text, $page.'.'.$key);
            }
        }
    }

    /**
     * The icons it draws are among those dev/js-icons.php made from resources/views/components/icon,
     * which is current.
     */
    public function testItsIconsExist()
    {
        $icons = file_get_contents(public_path('js/app/icons.js'));
        $used = [];
        foreach (glob(public_path('js/app/*.js')) as $file) {
            preg_match_all('/<\$\{Icon\} name=(?:"([a-z0-9-]+)"|\$\{[^}]*\? \'([a-z0-9-]+)\' : \'([a-z0-9-]+)\'\})/', file_get_contents($file), $matches);
            $used = array_merge($used, array_filter(array_merge($matches[1], $matches[2], $matches[3])));
        }
        $this->assertContains('trash-2', $used);
        $this->assertContains('message-square', $used);
        foreach (array_unique($used) as $name) {
            $this->assertStringContainsString('"'.$name.'": "', $icons, $name);
        }

        exec(PHP_BINARY.' '.escapeshellarg(base_path('dev/js-icons.php')).' --check 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }
}
