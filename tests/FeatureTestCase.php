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
        // Likewise whether a conversation reads like research (App\Ai\Research): never in other tests.
        \App\Ai\Agents\ResearchCheck::fake(fn () => ['level' => 'none', 'signals' => [], 'questions' => 0, 'subjects' => 0, 'documented' => 0, 'sensitive' => []]);

        // No quick translations (a model downloaded from Mozilla and run) but in the tests about them.
        \App\Ai\Bergamot::closeIdle(true);
        \App\Ai\Bergamot::$command = false;
        \App\Ai\Bergamot::$catalogue = null;

        // No customer photos looked up online (Gravatar unless set) but in
        // the tests about them.
        \Option::set(\App\Misc\CustomerPhotos::OPTION, \App\Misc\CustomerPhotos::NONE);

        // Attachments and other files go to throwaway disks, never to the real storage.
        foreach (['local', \App\Attachment::DISK] as $disk) {
            \Storage::fake($disk, config('filesystems.disks.'.$disk));
        }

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
     * An inbox page (the app's shell) as the browser draws it for its address (js/app/inboxpage.js,
     * as the signed-in user): the folder, the conversation it names and opens (Conversation/open,
     * told each time it's asked here) and the message, and the address it then has.
     */
    protected function inboxData($response)
    {
        $route = $response->baseRequest->route();
        $number = $route->parameter('number');
        if ($route->getName() == 'conversations.view') {
            $folder_id = null;
            $conversation = \App\Conversation::find($route->parameter('id'));
        } else {
            $mailbox = str_starts_with($route->getName(), 'mailboxes.all') ? null : \App\Misc\Addresses::findMailbox($route->parameter('id'));
            $folder_id = (string) \App\Misc\Addresses::findFolder($mailbox, $route->parameter('folder_id') ?? 'unassigned', auth()->user())->id;
            $conversation = $number ? \App\Misc\Addresses::findConversation($mailbox, $number) : null;
        }
        if ($conversation) {
            $open = ['id' => (string) $conversation->id, 'folderId' => $folder_id, 'notificationId' => $response->baseRequest->query('mark_as_read')];
            $folder_id = $this->asks($response, [['Conversation/open', $open, 'open']])['open']['folderId'];
        }
        $folder = $this->asks($response, [['Folder/get', ['ids' => [$folder_id], 'properties' => ['url']], 'f']])['f']['list'][0];
        $thread_id = $route->parameter('thread_id');

        return [
            'folderId'       => $folder_id,
            'conversationId' => $conversation ? (string) $conversation->id : null,
            'threadId'       => $thread_id,
            'address'        => implode('/', array_filter([$folder['url'], $conversation->number ?? null, $thread_id])),
        ];
    }

    /**
     * The window a page starts with (App\Misc\BrowserApp::window()): the app's, Settings' or the page alone.
     */
    protected function windowData($response)
    {
        return $this->appConfig($response)['window'];
    }

    /**
     * What a page's sidebar is drawn from (App\Misc\BrowserApp::sidebarData()): All Mailboxes' folders
     * and each mailbox's, the unread counts, Team Chat's, and the row of the page shown.
     */
    protected function sidebarData($response)
    {
        $window = $this->windowData($response);
        $this->assertSame('app', $window['kind'], 'The page has the app\'s sidebar.');

        return $window['sidebar'];
    }

    /**
     * What a Settings page's sidebar is drawn from (App\Misc\BrowserApp::settingsSidebarData()).
     */
    protected function settingsSidebarData($response)
    {
        $window = $this->windowData($response);
        $this->assertSame('settings', $window['kind'], 'The page has Settings\' sidebar.');

        return $window['sidebar'];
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
     * What a page tells the app that draws it (App\Misc\BrowserApp::config(), or guest() before signing in).
     */
    protected function appConfig($response)
    {
        $this->assertTrue((bool) preg_match('#<script type="application/json" id="app-config">(.*?)</script>#s', $response->getContent(), $match));

        return json_decode($match[1], true);
    }

    /**
     * The page's account menu and bell (App\Misc\BrowserApp::config()'s account), drawn in the sidebar's footer.
     */
    protected function accountData($response)
    {
        return $this->appConfig($response)['account'];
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
     * What an inbox page's list is drawn from: the API's answers by their ID (folders, mailboxes,
     * users, query, conversations, presence).
     */
    protected function listData($response)
    {
        $ids = ['resultOf' => 'query', 'name' => 'Conversation/query', 'path' => '/ids'];
        $answers = $this->asks($response, [
            ['Folder/get', ['ids' => null], 'folders'],
            ['Mailbox/get', ['ids' => null], 'mailboxes'],
            ['User/get', ['ids' => null], 'users'],
            ['Conversation/query', ['filter' => ['folderId' => $this->inboxData($response)['folderId']], 'limit' => 100, 'calculateTotal' => true], 'query'],
            ['Conversation/get', ['#ids' => $ids], 'conversations'],
            ['Presence/get', ['#ids' => $ids], 'presence'],
        ]);
        foreach ($answers as $id => $answer) {
            $this->assertArrayNotHasKey('error', $answer, $id.': '.json_encode($answer));
        }

        return $answers;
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
     * What the browser asks the API for a page it draws (the app's shell, app.blade.php) as it opens,
     * as the signed-in user: each call's ([name, arguments, id]) answer by its ID, a refused one's as
     * ['error' => its type]. Without calls, only that it's the shell.
     */
    protected function asks($response, array $calls)
    {
        $response->assertOk()->assertSee('class="app-loading"', false);
        $answers = [];
        $responses = !$calls ? [] : $this->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => array_map(fn ($call) => [$call[0], ['accountId' => \App\Jmap\Session::ACCOUNT_ID] + $call[1], $call[2]], $calls),
        ])->assertOk()->json('methodResponses');
        foreach ($responses as [$name, $answer, $id]) {
            $answers[$id] = $name === 'error' ? ['error' => $answer['type']] : $answer;
        }

        return $answers;
    }

    /**
     * A log's page: the Log/query answer js/app/logs.js draws for its address.
     */
    protected function logAnswer($response)
    {
        $request = $response->baseRequest;
        $name = basename($request->path()) == 'app-logs' ? \App\ActivityLog::NAME_OUT_EMAILS : basename($request->path());
        $filter = array_filter([
            'feature' => $request->query('feature'), 'outcome' => $request->query('outcome'), 'model' => $request->query('model'),
            'mailboxId' => $request->query('mailbox_id'), 'level' => $request->query('level'), 'search' => $request->query('q'),
            'file' => $request->query('file'), 'threadId' => $request->query('thread_id'),
        ], fn ($value) => (string) $value !== '');
        $position = (max(1, (int) $request->query('page', 1)) - 1) * \App\Jmap\Types\Logs::limit($name);
        $answer = $this->asks($response, [['Log/query', ['name' => $name, 'filter' => (object) $filter, 'position' => $position], 'log']])['log'];
        $this->assertArrayNotHasKey('error', $answer, json_encode($answer));

        return $answer;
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
     * The Modules page: the Module/get answer js/app/modules.js draws.
     */
    protected function modulesPage($response)
    {
        $answer = $this->asks($response, [['Module/get', [], 'modules']])['modules'];
        $this->assertArrayNotHasKey('error', $answer, json_encode($answer));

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
     * A Settings › Users or Profile page: the UserAccount/get ('accounts', one's own only for
     * Profile) and Mailbox/get ('mailboxes') answers js/app/accounts.js draws.
     */
    protected function usersPage($response)
    {
        $own = !str_starts_with($response->baseRequest->path(), 'users');
        $data = $this->asks($response, [
            ['UserAccount/get', $own ? ['ids' => [(string) auth()->id()]] : [], 'accounts'],
            ['Mailbox/get', ['properties' => ['id', 'name', 'assignableUserIds']], 'mailboxes'],
        ]);
        foreach ($data as $id => $answer) {
            $this->assertArrayNotHasKey('error', $answer, $id.': '.json_encode($answer));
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
     * A Preferences or Notifications page: the Preferences/get answer ('preferences')
     * js/app/preferences.js draws.
     */
    protected function preferencesPage($response)
    {
        $data = $this->asks($response, [['Preferences/get', [], 'preferences']]);
        $this->assertArrayNotHasKey('error', $data['preferences'], json_encode($data));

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
     * A Security ('security') or API Keys ('keys', 'mailboxes') page: the answers js/app/security.js
     * draws, each by its id, or ['error' => its type].
     */
    protected function securityPage($response)
    {
        $route = $response->baseRequest->route();

        return $this->asks($response, $route->getName() == 'own.api_keys'
            ? [['ApiKey/get', [], 'keys'], ['Mailbox/get', ['properties' => ['id', 'name']], 'mailboxes']]
            : [['Security/get', ['ids' => [(string) ($route->parameter('id') ?? auth()->id())]], 'security']]);
    }

    /**
     * A section of Settings (js/app/appsettings.js, aisettings.js, apisettings.js): its 'settings' and
     * their 'choices'; API & Webhooks' rows ('webhooks'), and the webhook open beside them
     * ('webhook': Webhook/get's answer).
     */
    protected function settingsPage($response)
    {
        $route = $response->baseRequest->route();
        $webhook = $route->getName() == 'settings.api.webhook' ? (string) $route->parameter('id') : null;
        $section = $webhook === null ? ($route->parameter('section') ?: 'general') : 'api';
        $calls = $section == 'api'
            ? [['ApiSettings/get', [], 'settings'], ['Webhook/get', ['properties' => ['id', 'url', 'events']], 'webhooks']]
            : [[(isset(\App\Jmap\Types\AiSettings::SECTIONS[$section]) ? 'AiSettings' : 'AppSettings').'/get', ['section' => $section], 'settings']];
        if ($webhook !== null) {
            $calls[] = ['Webhook/get', ['ids' => $webhook == 'new' ? [] : [$webhook]], 'webhook'];
        }
        $data = $this->asks($response, $calls);
        foreach ($data as $id => $answer) {
            $this->assertArrayNotHasKey('error', $answer, $id.': '.json_encode($answer));
        }

        return ['settings' => $data['settings']['list'][0], 'choices' => $data['settings']['choices'] ?? []] + $data;
    }

    /**
     * Settings › Mailboxes: the mailboxes (Mailbox/get's objects) js/app/mailboxsettings.js lists.
     */
    protected function mailboxList($response)
    {
        $answer = $this->asks($response, [['Mailbox/get', ['properties' => ['id', 'name', 'slug', 'email', 'accent', 'isArchived']], 'mailboxes']])['mailboxes'];
        $this->assertArrayNotHasKey('error', $answer, json_encode($answer));

        return $answer['list'];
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
     * A page of a mailbox's settings as js/app/mailboxsettings.js (mailboxPage()) opens it, one in the
     * list of its pages: the mailbox's settings as 'settings', and what the page asks for besides, each
     * answer by its ID (its Email's settings as 'email').
     */
    protected function mailboxesPage($response)
    {
        $route = $response->baseRequest->route();
        $name = $route->getName();
        $mailbox_id = (string) ($route->parameter('mailbox_id') ?? $route->parameter('id'));
        $get = fn ($type, $id, array $arguments = []) => [$type.'/get', ['ids' => [$mailbox_id]] + $arguments, $id];
        $in_mailbox = fn ($type, $id, array $arguments = []) => [$type.'/get', ['mailboxId' => $mailbox_id] + $arguments, $id];
        // Its Email has a page per tab, its saved replies and workflows one each.
        $current = isset(\App\Jmap\Types\MailboxEmail::TABS[$name]) ? 'mailboxes.email' : implode('.', array_slice(explode('.', $name == 'mailboxes.update' ? 'mailboxes.general' : $name), 0, 2));
        $reply_id = $route->parameter('saved_reply_id');
        $workflow_id = $current == 'mailboxes.workflows' ? $route->parameter('id') : null;
        $properties = [
            'mailboxes.general'     => ['isArchived', 'accent', 'photoUrl', 'defaultAssignee', 'undoSeconds', 'chatStartNew', 'chatReopenDays'],
            'mailboxes.permissions' => ['access', 'people', 'permissionList'],
        ][$current] ?? [];
        $calls = [
            'mailboxes.email'         => [$get('MailboxEmail', 'email')],
            'mailboxes.web_chat'      => [$get('MailboxWebChat', 'channel')],
            'mailboxes.telegram'      => [$get('MailboxTelegram', 'channel')],
            'mailboxes.matrix'        => [$get('MailboxMatrix', 'channel')],
            'mailboxes.nostr'         => [$get('MailboxNostr', 'channel')],
            'mailboxes.greeting'      => [$get('AutomaticMessages', 'messages', ['properties' => ['greeting', 'canTranslate']])],
            'mailboxes.auto_reply'    => [$get('AutomaticMessages', 'messages', ['properties' => ['autoReply', 'canTranslate']])],
            'mailboxes.ai'            => [$get('MailboxAi', 'ai')],
            'mailboxes.documentation' => [$get('MailboxDocumentation', 'documentation')],
            'mailboxes.saved_replies' => array_filter([
                $in_mailbox('SavedReply', 'savedReplies', ['properties' => ['name', 'parentId', 'depth', 'isCategory', 'isGlobal', 'isDefault', 'files']]),
                $reply_id ? $in_mailbox('SavedReply', 'savedReply', ['ids' => [(string) $reply_id]]) : null,
            ]),
            'mailboxes.workflows'     => array_filter([
                $in_mailbox('Workflow', 'workflows', ['properties' => ['name', 'type', 'isActive', 'isComplete', 'ranOn']]),
                $workflow_id ? $in_mailbox('Workflow', 'workflow', ['ids' => [(string) $workflow_id]]) : null,
                $name == 'mailboxes.workflows' ? null : ['Workflow/editor', ['mailboxId' => $mailbox_id], 'editor'],
            ]),
        ][$current] ?? [];
        $data = $this->asks($response, [$get('MailboxSettings', 'settings', ['properties' => array_merge(['id', 'name', 'slug', 'pages', 'modulePages', 'myRights'], $properties)]), ...array_values($calls)]);
        foreach ($data as $id => $answer) {
            $this->assertArrayNotHasKey('error', $answer, $id.': '.json_encode($answer));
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
        $this->assertContains($current, array_column($data['settings']['pages'], 'id'), 'One of the pages the user may open.');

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
     * What a conversation's page draws, opened (js/app/pane.js, toolbar.js and inspector.js): the
     * conversation (Conversation/get's object) and its messages, oldest first (Message/get's objects)
     * for its heading and history; its details (Details/get's object) for the toolbar, and its customer
     * (Customer/get's object, or null) for the inspector.
     */
    protected function paneData($response)
    {
        $id = $this->inboxData($response)['conversationId'];
        $this->assertNotNull($id, 'The page has a conversation.');
        $answers = $this->asks($response, [
            ['Conversation/get', ['ids' => [$id]], 'c'],
            ['Message/query', ['filter' => ['conversationId' => $id]], 'q'],
            ['Message/get', ['#ids' => ['resultOf' => 'q', 'name' => 'Message/query', 'path' => '/ids']], 'm'],
            ['Details/get', ['ids' => [$id]], 'd'],
        ]);
        foreach ($answers as $name => $answer) {
            $this->assertArrayNotHasKey('error', $answer, $name.': '.json_encode($answer));
        }
        $conversation = $answers['c']['list'][0];
        $customer_id = $conversation['customer']['id'] ?? null;

        return [
            'conversation' => $conversation,
            'messages'     => $answers['m']['list'],
            'details'      => $answers['d']['list'][0],
            'customer'     => $customer_id ? $this->asks($response, [['Customer/get', ['ids' => [$customer_id]], 'cu']])['cu']['list'][0] : null,
        ];
    }

    /**
     * What the browser asks for a new conversation (js/app/new.js): its composer ($id: new-<mailbox ID>,
     * or a draft conversation's ID, with the draft), the mailboxes, and what its address asks it to
     * start with ($asked, Composer/prefill).
     */
    protected function newData($user, $id, array $asked = [])
    {
        return [
            'composer'  => $this->systemCall($user, 'Composer/get', ['ids' => [(string) $id]])['list'][0] ?? null,
            'mailboxes' => $this->systemCall($user, 'Mailbox/get', ['ids' => null, 'properties' => ['id', 'name', 'email']])['list'],
            'prefill'   => $asked ? $this->systemCall($user, 'Composer/prefill', $asked) : null,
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
