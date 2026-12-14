<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CreatesModels;
use Tests\Concerns\InteractsWithMail;

/**
 * Base for tests that exercise the application end to end: HTTP requests,
 * email in and out, the database. Each test runs in a transaction that is
 * rolled back afterwards, and outgoing email is captured.
 */
abstract class FeatureTestCase extends TestCase
{
    use DatabaseTransactions;
    use CreatesModels;
    use InteractsWithMail;

    /**
     * Commands that write outside the database (bootstrap/cache, public/,
     * sessions), change the schema (committing the test's transaction),
     * connect to mail servers or start processes. They are replaced by
     * StubCommand, which records calls for assertCommandCalled().
     */
    protected $stubbed_commands = [
        'tallport:clear-cache', 'config:cache', 'config:clear', 'route:cache', 'clear-compiled',
        'tallport:generate-vars', 'laroute:generate', 'tallport:module-laroute',
        'tallport:module-install', 'module:migrate', 'module:seed', 'migrate',
        'tallport:fetch-emails', 'tallport:logout-users',
        'schedule:run', 'storage:link',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Files written at runtime (raw sources, fake disks, temp files) go to a folder of this
        // test's own, never to the installation's storage or another test run's.
        $storage = sys_get_temp_dir().'/tallport-test-storage-'.getmypid().'-'.uniqid();
        foreach (['app/public', 'logs', 'framework/cache'] as $folder) {
            mkdir($storage.'/'.$folder, 0777, true);
        }
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(function () use ($storage) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($storage);
        });

        $this->captureSentMail();

        // Requests that set a time limit for themselves (set_time_limit()) don't limit the test run.
        set_time_limit(0);

        // Nothing an earlier test cached by ID is kept: its rows were rolled back, and SQLite
        // gives the IDs out again.
        \Option::$cache = [];
        \App\Conversation::$starred_conversation_ids = [];
        \App\Misc\Helper::$memory_cache = [];
        foreach ([[\App\Misc\ExternalImages::class, 'blocked'], [\App\Nostr\NostrEvent::class, 'senders'],
            [\App\AutoReply\AutoReplies::class, 'chosen'], [\App\Workflows\Runner::class, 'last_threads'], [\App\Search\Indexer::class, 'pending'],
        ] as [$class, $property]) {
            (new \ReflectionProperty($class, $property))->setValue(null, []);
        }
        (new \ReflectionProperty(\App\Workflows\Runner::class, 'robot'))->setValue(null, null);
        (new \ReflectionProperty(\App\Ai\ChatAgent::class, 'user'))->setValue(null, null);

        // Where the AI is set up, a customer's reply is checked for being resolved (App\Ai\Resolved):
        // never by a real model, and never resolved but in the tests about it.
        \App\Ai\Agents\ResolvedCheck::fake(fn () => ['resolved' => false]);

        // No customer photos looked up online (Gravatar unless set) but in
        // the tests about them.
        \Option::set(\App\Misc\CustomerPhotos::OPTION, \App\Misc\CustomerPhotos::NONE);

        // Attachments and other files go to throwaway disks, never to the real storage.
        foreach (['local', \App\Attachment::DISK] as $disk) {
            \Storage::fake($disk, config('filesystems.disks.'.$disk));
        }

        // A narrow window: a folder shows its list, rather than opening at a
        // conversation (ConversationsController::openFolder()).
        $this->withUnencryptedCookie('tallport_narrow', '1');

        // Conversation IDs come again in each test: each test's changes are logged.
        \App\Inbox\Changes::forget();

        \Tests\Support\StubCommand::$calls = [];
        foreach ($this->stubbed_commands as $name) {
            $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand(new \Tests\Support\StubCommand($name));
        }

        // Helper::queueWorkerRestart() dispatches RestartQueueWorker, which
        // calls exit(): with the sync queue that would end the test run
        // silently. It isn't dispatched while one is already queued.
        \DB::table('jobs')->insert([
            'queue'        => 'default',
            'payload'      => '{"uuid":"6f1c0d2e-0000-4000-8000-000000000001","displayName":"App\\\\Jobs\\\\RestartQueueWorker"}',
            'attempts'     => 0,
            'reserved_at'  => null,
            'available_at' => time(),
            'created_at'   => time(),
        ]);
    }

    /**
     * Mark a test of intended behaviour as blocked by a bug in KNOWN_BUGS.md.
     * Remove the call when fixing the bug.
     */
    protected function knownBug($id)
    {
        $this->markTestIncomplete("Known bug $id, see KNOWN_BUGS.md");
    }

    protected function assertCommandCalled($name)
    {
        $this->assertContains($name, array_column(\Tests\Support\StubCommand::$calls, 'name'), "Command $name was not called.");
    }

    /**
     * POST to an ajax endpoint the way the frontend does.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postAjax($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge($data, [
            '_token' => csrf_token(),
        ]), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
    }

    /**
     * Send a reply, note, forward or new conversation as the composers do
     * (App\Misc\ConversationReplies, which the API's Message/send calls
     * with their fields).
     *
     * @return array The result: status, msg, thread_id, redirect_url, …
     */
    protected function sendReply($user, array $fields)
    {
        return $this->conversationReplies('sendReply', $user, $fields);
    }

    /**
     * Save a draft as the composers do (see sendReply()).
     *
     * @return array
     */
    protected function saveDraft($user, array $fields)
    {
        return $this->conversationReplies('saveDraft', $user, $fields);
    }

    /**
     * Discard a draft as the composers do (see sendReply()).
     *
     * @return array
     */
    protected function discardDraft($user, array $fields)
    {
        return $this->conversationReplies('discardDraft', $user, $fields);
    }

    private function conversationReplies($method, $user, array $fields)
    {
        \Session::start();
        $this->actingAs($user);

        $result = app(\App\Misc\ConversationReplies::class)->$method($fields, $user);
        // The notifications, as at the end of a request (App\Http\Middleware\TerminateHandler).
        \App\Subscription::processEvents();

        return $result;
    }

    /**
     * What an inbox page is drawn from (App\Misc\BrowserApp::inboxData()): its folder, conversation
     * and address, its alerts, and the API's answers for the list and the conversation.
     */
    protected function inboxData($response)
    {
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-inbox-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page is the inbox.'
        );

        return json_decode($match[1], true);
    }

    /**
     * What a page's sidebar is drawn from (App\Misc\BrowserApp::sidebarData()): All Mailboxes' folders
     * and each mailbox's, the unread counts, Team Chat's, and the row of the page shown.
     */
    protected function sidebarData($response)
    {
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-sidebar-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has the app\'s sidebar.'
        );

        return json_decode($match[1], true);
    }

    /**
     * What a Settings page's sidebar is drawn from (App\Misc\BrowserApp::settingsSidebarData()).
     */
    protected function settingsSidebarData($response)
    {
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-settings-sidebar-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has Settings\' sidebar.'
        );

        return json_decode($match[1], true);
    }

    /**
     * Settings' sidebar's rows (with what modules print: html), by their addresses.
     */
    protected function settingsSidebarRows(array $sidebar)
    {
        $rows = [];
        foreach ($sidebar['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $rows[$row['url'] ?? 'html'.count($rows)] = $row + ['heading' => $group['heading']];
            }
        }

        return $rows;
    }

    /**
     * The page's account menu and bell (App\Misc\BrowserApp::config()'s account), drawn in the sidebar's footer.
     */
    protected function accountData($response)
    {
        $this->assertTrue((bool) preg_match('#<script type="application/json" id="app-config">(.*?)</script>#s', $response->getContent(), $match));

        return json_decode($match[1], true)['account'];
    }

    /**
     * A sidebar's folder by its name, with its mailbox's id (All Mailboxes': -1).
     */
    protected function sidebarFolder(array $sidebar, $name, $mailbox_id = null)
    {
        $groups = array_merge($sidebar['all'] ? [['id' => '-1', 'folders' => $sidebar['all']]] : [], $sidebar['mailboxes']);
        foreach ($groups as $group) {
            foreach ($group['folders'] as $folder) {
                if ($folder['name'] === $name && ($mailbox_id === null || $group['id'] === (string) $mailbox_id)) {
                    return $folder + ['mailboxId' => $group['id']];
                }
            }
        }

        return null;
    }

    /**
     * What an inbox page's list is drawn from (App\Misc\BrowserApp::listData(): the API's answers the
     * browser draws it from): each call's result by its ID (folders, mailboxes, users, query,
     * conversations, presence).
     */
    protected function listData($response)
    {
        $list = $this->inboxData($response)['list'];
        $this->assertNotEmpty($list, 'The page has a list.');
        $results = [];
        foreach ($list as [$name, $result, $id]) {
            $this->assertNotSame('error', $name, $id);
            $results[$id] = $result;
        }

        return $results;
    }

    /**
     * The conversations a page's list starts with, in order: their IDs.
     */
    protected function listedIds($response)
    {
        return array_map('intval', $this->listData($response)['query']['ids']);
    }

    /**
     * A conversation in a page's list, as the browser draws it (Conversation/get's object).
     */
    protected function listed($response, $conversation_id)
    {
        foreach ($this->listData($response)['conversations']['list'] as $object) {
            if ($object['id'] === (string) $conversation_id) {
                return $object;
            }
        }
        $this->fail('Conversation '.$conversation_id.' is in the list.');
    }

    /**
     * System Status as the browser draws it (System/status, App\Jmap\Types\SystemStatus).
     */
    protected function systemStatus($user)
    {
        return $this->systemCall($user, 'System/status', []);
    }

    /**
     * What System Status says, as one text, for assertions on its words.
     */
    protected function systemStatusText($user)
    {
        return json_encode($this->systemStatus($user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A System Status action (System/run) as the user: its result, or ['error' => its type].
     */
    protected function systemRun($user, $action, array $arguments = [])
    {
        return $this->systemCall($user, 'System/run', ['action' => $action] + $arguments);
    }

    /**
     * A log's page (secure/log): the Log/query answer it brings, which js/app/logs.js draws.
     */
    protected function logAnswer($response)
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-log-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has a log.'
        );
        $responses = json_decode($match[1], true)['methodResponses'];
        $answer = collect($responses)->firstWhere(2, 'log');
        $this->assertSame('Log/query', $answer[0] ?? null, json_encode($responses));

        return $answer[1];
    }

    /**
     * What a log's page shows, as a response holding its answer's text: for assertSee() and the
     * like (unescaped: the browser writes it as text).
     */
    protected function logPage($response)
    {
        return \Illuminate\Testing\TestResponse::fromBaseResponse(new \Illuminate\Http\Response(
            json_encode($this->logAnswer($response), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ));
    }

    /**
     * A Log/query or Log/clear call as the user: its result, or ['error' => its type].
     */
    protected function logApi($user, $name, array $arguments)
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * A Module/* call as the user: its result, or ['error' => its type].
     */
    protected function moduleApi($user, $name, array $arguments = [])
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * The Modules page's data (modules/modules): the Module/get answer it brings, which
     * js/app/modules.js draws.
     */
    protected function modulesPage($response)
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-modules-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has the modules.'
        );
        [$name, $answer] = json_decode($match[1], true)['methodResponses'][0];
        $this->assertSame('Module/get', $name, json_encode($answer));

        return $answer;
    }

    /**
     * A UserAccount/* call as the user: its result, or ['error' => its type].
     */
    protected function accountApi($user, $name, array $arguments = [])
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * A change to an account (UserAccount/set) as the user: null when it's saved, else why not
     * (its SetError).
     */
    protected function changeAccount($user, \App\User $account, array $patch)
    {
        $result = $this->accountApi($user, 'UserAccount/set', ['update' => [(string) $account->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated'][(string) $account->id] ?? null;
    }

    /**
     * A new account (UserAccount/set create) as the user: [its id, or null, and the answer].
     */
    protected function createAccount($user, array $properties)
    {
        $result = $this->accountApi($user, 'UserAccount/set', ['create' => ['new' => $properties]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return [$result['created']['new']['id'] ?? null, $result];
    }

    /**
     * A deleted account (UserAccount/set destroy) as the user: null when it's deleted, else why not.
     */
    protected function destroyAccount($user, \App\User $account, array $assign = [])
    {
        $result = $this->accountApi($user, 'UserAccount/set', ['destroy' => [(string) $account->id]] + ($assign ? ['onDestroyAssign' => $assign] : []));
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notDestroyed'][(string) $account->id] ?? null;
    }

    /**
     * The first data of a Settings › Users or Profile page (BrowserApp::usersData()): the
     * UserAccount/get ('accounts') and Mailbox/get ('mailboxes') answers js/app/accounts.js draws.
     */
    protected function usersPage($response)
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-users-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has the accounts.'
        );
        $data = json_decode($match[1], true);
        foreach ($data['methodResponses'] as [$name, $answer, $id]) {
            $this->assertNotSame('error', $name, $id.': '.json_encode($answer));
            $data[$id] = $answer;
        }

        return $data;
    }

    /**
     * A change to the user's own preferences (Preferences/set): null when it's saved, else why not
     * (its SetError).
     */
    protected function changePreferences($user, array $patch)
    {
        $result = $this->systemCall($user, 'Preferences/set', ['update' => ['singleton' => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated']['singleton'] ?? null;
    }

    /**
     * A Preferences/* call as the user: its result, or ['error' => its type].
     */
    protected function preferencesApi($user, $name, array $arguments = [])
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * The user's own preferences as Preferences/get gives them, with 'choices'.
     */
    protected function preferences($user)
    {
        $result = $this->systemCall($user, 'Preferences/get', []);

        return $result['list'][0] + ['choices' => $result['choices']];
    }

    /**
     * The first data of a Preferences or Notifications page (BrowserApp::preferencesData()): its
     * Preferences/get answer ('preferences'), which js/app/preferences.js draws.
     */
    protected function preferencesPage($response)
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-preferences-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has the preferences.'
        );
        $data = json_decode($match[1], true);
        foreach ($data['methodResponses'] as [$name, $answer, $id]) {
            $this->assertNotSame('error', $name, $id.': '.json_encode($answer));
            $data[$id] = $answer;
        }

        return $data;
    }

    /**
     * A Security/*, ApiKey/* or UserAccount/confirmPassword call as the user: its result, or
     * ['error' => its type] (passwordRequired until the password is confirmed again).
     */
    protected function securityApi($user, $name, array $arguments = [])
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * The first data of a Security or API Keys page (BrowserApp::securityData(), apiKeysData()):
     * each answer by its id, or ['error' => its type].
     */
    protected function securityPage($response)
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-security-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has its data.'
        );
        $data = json_decode($match[1], true);
        foreach ($data['methodResponses'] as [$name, $answer, $id]) {
            $data[$id] = $name === 'error' ? ['error' => $answer['type']] : $answer;
        }

        return $data;
    }

    /**
     * A Mailbox/* or MailboxSettings/* call as the user: its result, or ['error' => its type].
     */
    protected function mailboxApi($user, $name, array $arguments = [])
    {
        return $this->systemCall($user, $name, $arguments);
    }

    /**
     * The words a page of the app adds to the app's ($page: its name in BrowserApp::PAGE_LABELS),
     * else the app's own, as the browser loads them (app.labels), in English unless $locale.
     */
    protected function words($page = null, $locale = 'en')
    {
        $module = $this->get(route('app.labels', ['locale' => $locale]))->assertOk()->getContent();
        $words = json_decode(substr($module, strlen('export default '), -2), true);

        return $page === null ? $words['app'] : $words['pages'][$page];
    }

    /**
     * A message the user sent taken back (Message/undo, the toast's Undo): its answer, or
     * ['error' => type] when refused.
     */
    protected function undoSend($user, $thread)
    {
        return $this->mailboxApi($user, 'Message/undo', ['id' => (string) $thread->id]);
    }

    /**
     * A file uploaded as the user (jmap.upload) for a later API call: its blobId.
     */
    protected function uploadBlob($user, $contents, $type = 'application/octet-stream')
    {
        return $this->actingAs($user)->call('POST', route('jmap.upload', ['accountId' => \App\Jmap\Session::ACCOUNT_ID]), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $contents)
            ->assertCreated()->json('blobId');
    }

    /**
     * A change to a mailbox's settings (MailboxSettings/set) as the user: null when it's saved, else
     * why not (its SetError).
     */
    protected function changeMailbox($user, \App\Mailbox $mailbox, array $patch)
    {
        $result = $this->mailboxApi($user, 'MailboxSettings/set', ['update' => [(string) $mailbox->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated'][(string) $mailbox->id] ?? null;
    }

    /**
     * A change to a mailbox's Email (MailboxEmail/set) as the user: null when it's saved, else why
     * not (its SetError).
     */
    protected function changeEmail($user, \App\Mailbox $mailbox, array $patch)
    {
        $result = $this->mailboxApi($user, 'MailboxEmail/set', ['update' => [(string) $mailbox->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated'][(string) $mailbox->id] ?? null;
    }

    /**
     * A change to a mailbox's AI (MailboxAi/set) as the user: null when it's saved, else why not (its
     * SetError); the options it's in read anew.
     */
    protected function changeAi($user, \App\Mailbox $mailbox, array $patch)
    {
        $result = $this->mailboxApi($user, 'MailboxAi/set', ['update' => [(string) $mailbox->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        \App\Option::$cache = [];

        return $result['notUpdated'][(string) $mailbox->id] ?? null;
    }

    /**
     * One of MailboxDocumentation's methods for the mailbox as the user: its answer, or ['error' => its type].
     */
    protected function documentation($user, \App\Mailbox $mailbox, $method, array $arguments = [])
    {
        return $this->mailboxApi($user, 'MailboxDocumentation/'.$method, ['mailboxId' => (string) $mailbox->id] + $arguments);
    }

    /**
     * One of SavedReply's methods for the mailbox as the user: its answer, or ['error' => its type].
     */
    protected function savedReplies($user, \App\Mailbox $mailbox, $method, array $arguments = [])
    {
        return $this->mailboxApi($user, 'SavedReply/'.$method, ['mailboxId' => (string) $mailbox->id] + $arguments);
    }

    /**
     * A saved reply saved (SavedReply/set) as the user, a new one or a change to one ($id): null
     * when it's saved, else why not (its SetError).
     */
    protected function saveSavedReply($user, \App\Mailbox $mailbox, array $properties, $id = null)
    {
        $result = $this->savedReplies($user, $mailbox, 'set', $id ? ['update' => [(string) $id => $properties]] : ['create' => ['reply' => $properties]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $id ? ($result['notUpdated'][(string) $id] ?? null) : ($result['notCreated']['reply'] ?? null);
    }

    /**
     * One of Workflow's methods as the user, for the mailbox (null: all mailboxes'): its answer, or
     * ['error' => its type].
     */
    protected function workflows($user, ?\App\Mailbox $mailbox, $method, array $arguments = [])
    {
        return $this->mailboxApi($user, 'Workflow/'.$method, ['mailboxId' => $mailbox ? (string) $mailbox->id : null] + $arguments);
    }

    /**
     * A workflow saved (Workflow/set) as the user, a new one or a change to one ($id): null when it's
     * saved, else why not (its SetError).
     */
    protected function saveWorkflow($user, ?\App\Mailbox $mailbox, array $properties, $id = null)
    {
        $result = $this->workflows($user, $mailbox, 'set', $id ? ['update' => [(string) $id => $properties]] : ['create' => ['workflow' => $properties]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $id ? ($result['notUpdated'][(string) $id] ?? null) : ($result['notCreated']['workflow'] ?? null);
    }

    /**
     * One of KbArticle's methods as the user: its answer, or ['error' => its type].
     */
    protected function kbArticles($user, $method, array $arguments = [])
    {
        return $this->systemCall($user, 'KbArticle/'.$method, $arguments);
    }

    /**
     * An article saved (KbArticle/set) as the user, a new one or a change to one ($id): null when
     * it's saved, else why not (its SetError, or ['error' => the method's error]).
     */
    protected function saveKbArticle($user, array $properties, $id = null)
    {
        $result = $this->kbArticles($user, 'set', $id ? ['update' => [(string) $id => $properties]] : ['create' => ['article' => $properties]]);
        if (isset($result['error'])) {
            return $result;
        }

        return $id ? ($result['notUpdated'][(string) $id] ?? null) : ($result['notCreated']['article'] ?? null);
    }

    /**
     * A change to a mailbox's Greeting or Auto Reply (AutomaticMessages/set) as the user: null when
     * it's saved, else why not (its SetError).
     */
    protected function changeAutomaticMessages($user, \App\Mailbox $mailbox, array $patch)
    {
        $result = $this->mailboxApi($user, 'AutomaticMessages/set', ['update' => [(string) $mailbox->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated'][(string) $mailbox->id] ?? null;
    }

    /**
     * An AppSettings/* call as the user: its result, or ['error' => its type].
     */
    protected function appSettingsApi($user, $method, array $arguments = [])
    {
        return $this->systemCall($user, 'AppSettings/'.$method, $arguments);
    }

    /**
     * The installation's settings as AppSettings/get gives them to the user, with 'choices'.
     */
    protected function appSettings($user)
    {
        $result = $this->appSettingsApi($user, 'get');
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['list'][0] + ['choices' => $result['choices']];
    }

    /**
     * A change to the installation's settings (AppSettings/set) as the user: null when it's saved,
     * else why not (its SetError).
     */
    protected function changeAppSettings($user, array $patch)
    {
        $result = $this->appSettingsApi($user, 'set', ['update' => ['singleton' => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated']['singleton'] ?? null;
    }

    /**
     * The AI settings as AiSettings/get gives them to the user, with 'choices'.
     */
    protected function aiSettings($user)
    {
        $result = $this->systemCall($user, 'AiSettings/get', []);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['list'][0] + ['choices' => $result['choices']];
    }

    /**
     * A change to the AI settings (AiSettings/set) as the user: null when it's saved, else why not
     * (its SetError, or ['error' => …] when the method is refused).
     */
    protected function changeAiSettings($user, array $patch)
    {
        $result = $this->systemCall($user, 'AiSettings/set', ['update' => ['singleton' => $patch]]);

        return isset($result['error']) ? $result : ($result['notUpdated']['singleton'] ?? null);
    }

    /**
     * Settings › Mailboxes' data (app-mailboxes-data, the mailboxes as 'mailboxes'), or a mailbox's
     * settings page's (app-mailbox-settings-data: the open page as 'current', its settings as
     * 'settings', on its Email's tabs its Email as 'email'), which js/app/mailboxsettings.js and
     * mailboxemail.js draw.
     */
    protected function mailboxesPage($response, $class = 'app-mailbox-settings-data')
    {
        $response->assertOk();
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="'.$class.'">(.*?)</script>#s', $response->getContent(), $match),
            'The page has its data.'
        );
        $data = json_decode($match[1], true);
        foreach ($data['methodResponses'] as [$name, $answer, $id]) {
            $this->assertNotSame('error', $name, $id.': '.json_encode($answer));
            $data[$id] = $answer;
        }
        $data['settingsChoices'] = $data['settings']['choices'] ?? null;
        $data['emailChoices'] = $data['email']['choices'] ?? null;
        $data['messageChoices'] = $data['messages']['choices'] ?? null;
        $data['aiChoices'] = $data['ai']['choices'] ?? null;
        $data['savedReplyChoices'] = $data['savedReplies']['choices'] ?? null;
        foreach (['settings', 'email'] as $id) {
            if (isset($data[$id])) {
                $data[$id] = $data[$id]['list'][0] ?? null;
            }
        }

        return $data;
    }

    private function systemCall($user, $name, array $arguments)
    {
        [$answer, $result] = $this->actingAs($user)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [[$name, ['accountId' => \App\Jmap\Session::ACCOUNT_ID] + $arguments, 'c']],
        ])->assertOk()->json('methodResponses.0');

        return $answer === 'error' ? ['error' => $result['type']] : $result;
    }

    /**
     * What a conversation's page draws from (App\Misc\BrowserApp::paneData(): the API's answers): the
     * conversation (Conversation/get's object) and its messages, oldest first (Message/get's objects)
     * for its heading and history; its details (Details/get's object) for the toolbar, and its customer
     * (Customer/get's object, or null) for the inspector.
     */
    protected function paneData($response)
    {
        if (preg_match('#<script type="application/json" class="app-inbox-data">(.*?)</script>#s', $response->getContent(), $match)) {
            $pane = json_decode($match[1], true)['pane'];
        } else {
            // Printed or embedded: the conversation alone.
            $this->assertTrue(
                (bool) preg_match('#<script type="application/json" class="app-pane-data">(.*?)</script>#s', $response->getContent(), $match),
                'The page has a conversation.'
            );
            $pane = json_decode($match[1], true);
        }
        $this->assertNotEmpty($pane, 'The page has a conversation.');
        $results = [];
        foreach ($pane as [$name, $result, $id]) {
            $this->assertNotSame('error', $name, $id.': '.json_encode($result));
            $results[$id] = $result;
        }

        return [
            'conversation' => $results['c']['list'][0],
            'messages'     => $results['g0']['list'],
            'details'      => $results['d']['list'][0],
            'customer'     => $results['cu']['list'][0] ?? null,
        ];
    }

    /**
     * What a new conversation's page gives the browser (App\Misc\BrowserApp::newData()): its
     * composer (a draft's with the draft), the mailboxes, what it starts with and where it goes back.
     */
    protected function newData($response)
    {
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-new-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has a new conversation.'
        );
        $data = json_decode($match[1], true);
        $results = [];
        foreach ($data['methodResponses'] as [$name, $result, $id]) {
            $this->assertNotSame('error', $name, $id.': '.json_encode($result));
            $results[$id] = $result;
        }

        return [
            'composer'  => $results['composer']['list'][0] ?? null,
            'mailboxes' => $results['mailboxes']['list'],
            'prefill'   => $data['prefill'],
            'back'      => $data['back'],
        ];
    }

    /**
     * A message in a conversation page's history, as the browser draws it (Message/get's object).
     */
    protected function paneMessage($response, $thread_id)
    {
        foreach ($this->paneData($response)['messages'] as $object) {
            if ($object['id'] === (string) $thread_id) {
                return $object;
            }
        }
        $this->fail('Message '.$thread_id.' is in the history.');
    }
}
