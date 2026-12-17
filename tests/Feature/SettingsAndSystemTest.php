<?php

namespace Tests\Feature;

use App\Option;
use App\SendLog;
use Tests\FeatureTestCase;

/**
 * App settings (stored in the options table and .env), the system pages and
 * web cron, and the module actions that don't need freescout.net.
 *
 * Settings saves write .env and clear the cache: the env file is a
 * temporary copy and the cache commands are stubs (see FeatureTestCase).
 */
class SettingsAndSystemTest extends FeatureTestCase
{
    protected $admin;
    protected $env_dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        Option::$cache = [];

        // Settings write to the environment file (.env.testing, see
        // CreatesApplication): give them a temporary one.
        $this->env_dir = sys_get_temp_dir().'/tallport-env-'.uniqid();
        mkdir($this->env_dir);
        file_put_contents($this->env_dir.'/.env.testing', "APP_TIMEZONE=UTC\nAPP_LOCALE=en\n");
        $this->app->useEnvironmentPath($this->env_dir);
    }

    protected function tearDown(): void
    {
        // parent::tearDown() rolls back the test's transaction, so it must run
        // even if cleaning up fails.
        try {
            @unlink($this->env_dir.'/.env.testing');
            @rmdir($this->env_dir);
        } finally {
            parent::tearDown();
        }
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function envFile()
    {
        return file_get_contents($this->env_dir.'/.env.testing');
    }

    // Settings.

    public function testSettingsPagesRender()
    {
        // Drawn in the browser from their AppSettings/get (js/app/appsettings.js).
        foreach (['general', 'emails', 'alerts'] as $section) {
            $data = $this->settingsPage($this->actingAs($this->admin)->get('/app-settings/'.$section));
            $this->assertEqualsCanonicalizing(['id', ...\App\Jmap\Types\AppSettings::SECTIONS[$section], 'locked'], array_keys($data['settings']));
        }
        $this->actingAs($this->admin)->get('/app-settings/no-such-section')->assertStatus(404);
        // Saved with the API, not the form.
        $this->postForm($this->admin, '/app-settings/general', ['settings' => ['company_name' => 'Old Form']])->assertNotFound();
        $this->assertNull(Option::where('name', 'company_name')->value('value'));
    }

    public function testSaveGeneralSettings()
    {
        $this->assertNull($this->changeAppSettings($this->admin, [
            'companyName'    => ' Tallport Inc. ',
            'poweredBy'      => false,
            'openTracking'   => true,
            'timeFormat'     => 12,
            'timezone'       => 'Europe/Amsterdam',
            'language'       => 'nl',
            'maxMessageSize' => 20,
        ]));

        $this->assertSame('Tallport Inc.', Option::where('name', 'company_name')->value('value'));
        // Options, not .env (App\Misc\DatabaseSettings); queue workers restart to read them.
        Option::$cache = [];
        $this->assertSame('Europe/Amsterdam', Option::get('timezone'));
        $this->assertSame('nl', Option::get('locale'));
        $this->assertSame('20', Option::get('max_message_size'));
        $this->assertEquals(\App\User::TIME_FORMAT_12, Option::get('time_format'));
        $this->assertSame("APP_TIMEZONE=UTC\nAPP_LOCALE=en\n", $this->envFile());
        $this->assertNotContains('tallport:clear-cache', array_column(\Tests\Support\StubCommand::$calls, 'name'));
        $this->assertTrue(\App\Job::pending('default', 'App\Jobs\RestartQueueWorker')->isNotEmpty());
        $settings = $this->appSettings($this->admin);
        $this->assertSame(['Tallport Inc.', false, true, 12, 'Europe/Amsterdam', 'nl', 20], [
            $settings['companyName'], $settings['poweredBy'], $settings['openTracking'], $settings['timeFormat'], $settings['timezone'],
            $settings['language'], $settings['maxMessageSize'],
        ]);
    }

    public function testSaveMailSettings()
    {
        $refused = $this->changeAppSettings($this->admin, ['mailFrom' => 'not-an-email', 'sendingMethod' => 'phpMail', 'smtpPassword' => '']);
        $this->assertSame(['mailFrom'], $refused['properties']);
        $this->assertSame(__('validation.email', ['attribute' => __('value')]), $refused['messages']['mailFrom']);
        // SMTP needs its server and port.
        $refused = $this->changeAppSettings($this->admin, ['sendingMethod' => 'smtp', 'smtpServer' => '', 'smtpPort' => 587]);
        $this->assertSame(['smtpServer'], $refused['properties']);
        $this->assertNull(Option::where('name', 'mail_driver')->value('value'));

        $this->assertNull($this->changeAppSettings($this->admin, [
            'mailFrom'     => 'helpdesk@example.org',
            'sendingMethod' => 'smtp',
            'smtpServer'   => 'smtp.example.org',
            'smtpPort'     => 587,
            'smtpUsername' => 'helpdesk',
            'smtpPassword' => 'smtp-secret',
        ]));

        $this->assertSame('helpdesk@example.org', Option::where('name', 'mail_from')->value('value'));
        $this->assertSame('smtp', Option::where('name', 'mail_driver')->value('value'));
        $stored_password = Option::where('name', 'mail_password')->value('value');
        $this->assertNotSame('smtp-secret', $stored_password, 'Stored encrypted.');
        $this->assertSame('smtp-secret', decrypt($stored_password));
        // The password comes as asterisks.
        Option::$cache = [];
        $settings = $this->appSettings($this->admin);
        $this->assertSame(['smtp', 'smtp.example.org', 587, \Helper::safePassword('smtp-secret')], [
            $settings['sendingMethod'], $settings['smtpServer'], $settings['smtpPort'], $settings['smtpPassword'],
        ]);
    }

    /**
     * The asterisks sent back, or no password, keep it; it used to give a 500 (S1).
     */
    public function testMailSettingsWithoutPasswordKeepIt()
    {
        $this->assertNull($this->changeAppSettings($this->admin, [
            'mailFrom' => 'helpdesk@example.org', 'sendingMethod' => 'smtp', 'smtpServer' => 'smtp.example.org', 'smtpPort' => 25, 'smtpPassword' => 'smtp-secret',
        ]));
        Option::$cache = [];

        $this->assertNull($this->changeAppSettings($this->admin, ['mailFrom' => 'support@example.org', 'sendingMethod' => 'smtp']));
        $this->assertNull($this->changeAppSettings($this->admin, ['smtpPassword' => \Helper::safePassword('smtp-secret')]));

        $this->assertSame('support@example.org', Option::where('name', 'mail_from')->value('value'));
        $this->assertSame('smtp-secret', decrypt(Option::where('name', 'mail_password')->value('value')));
    }

    public function testSystemTestEmail()
    {
        $result = $this->appSettingsApi($this->admin, 'testSending', ['to' => 'me@example.org']);

        $this->assertTrue($result['sent'], json_encode($result));
        $emails = $this->sentEmailsTo('me@example.org');
        $this->assertCount(1, $emails);
        $this->assertSame('test.mailbox', $emails[0]->getHeaders()->get('X-Tallport-Mail-Type')->getFieldBody());
        $this->assertEquals(SendLog::MAIL_TYPE_TEST, SendLog::where('email', 'me@example.org')->value('mail_type'));
        // Remembered for the next test.
        $this->assertSame('me@example.org', $this->appSettings($this->admin)['sendTestTo']);
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'testSending', ['to' => 'not an address']));
    }

    public function testSettingsAreAdminOnly()
    {
        $agent = $this->createUser();

        $this->actingAs($agent)->get('/app-settings/general')->assertStatus(403);
        foreach (['get' => [], 'set' => ['update' => ['singleton' => ['companyName' => 'Hijacked']]], 'testSending' => ['to' => 'me@example.org']] as $method => $arguments) {
            $this->assertSame(['error' => 'forbidden'], $this->appSettingsApi($agent, $method, $arguments), $method);
        }
        $this->assertNull(Option::where('name', 'company_name')->value('value'));
        $this->assertCount(0, $this->sentEmailsTo('me@example.org'));
    }

    // System.

    public function testWebCron()
    {
        $this->get('/system/cron/wrong-hash')->assertStatus(404);

        $response = $this->get('/system/cron/'.\Helper::getWebCronHash());

        $response->assertStatus(200);
        $this->assertStringContainsString('commands executed', $response->getContent());
        $this->assertCommandCalled('schedule:run');
    }

    public function testSoftwareUpdateHasItsOwnSearchablePage()
    {
        \Cache::put('latest_version', '99.0.0', 60);
        $page = $this->actingAs($this->admin)->get(route('system.updates'))->assertOk();
        $row = $this->settingsSidebarRows($this->settingsSidebarData($page))[route('system.updates')];
        $this->assertSame('Software Update', $row['text']);
        $this->assertStringContainsString('check for updates', $row['search']);
        $answer = $this->asks($page, [['System/updates', [], 'u']])['u'];
        $this->assertSame(config('app.version'), $answer['version']);
        $this->assertSame('99.0.0', $answer['updates']['available']);
        $this->assertArrayNotHasKey('tasks', $answer);

        config(['app.disable_updating' => true]);
        $page = $this->get(route('system.updates'))->assertOk();
        $this->assertArrayNotHasKey(route('system.updates'), $this->settingsSidebarRows($this->settingsSidebarData($page)));
        $this->assertNull($this->asks($page, [['System/updates', [], 'u']])['u']['updates']);
    }

    public function testSystemStatusChecksLoadAfterThePage()
    {
        // The page starts the browser's app (its words a module: BrowserApp::words()); the checks (running commands and more) come from System/status after it.
        $page = $this->actingAs($this->admin)->get(route('system'))->assertOk()
            ->assertSee('class="app-loading"', false)->assertDontSee('tallport:fetch-emails');
        // Settings' search finds it by its sections and rows.
        $this->assertSame(\App\Misc\Sidebar::pageKeywords('system'), $this->settingsSidebarRows($this->settingsSidebarData($page))[route('system')]['search']);
        $this->assertContains('Background Tasks', $this->words('system'));
        $this->assertStringContainsString('clear cache', \App\Misc\Sidebar::pageKeywords('system'));

        // Fetching is listed while a mailbox is fetched.
        $this->assertStringNotContainsString('tallport:fetch-emails', $this->systemStatusText($this->admin));
        $this->createMailbox([], ['in_protocol' => \App\Mailbox::IN_PROTOCOL_IMAP, 'in_server' => 'imap.example.org', 'in_port' => 993, 'in_username' => 'support', 'in_password' => 'secret']);
        $fetch = collect($this->systemStatus($this->admin)['tasks'])->firstWhere('fetchNow', true);
        $this->assertStringEndsWith('tallport:fetch-emails', $fetch['help']);

        $this->assertSame(['error' => 'forbidden'], $this->systemStatus($this->createUser()));
    }

    public function testFailedJobsCanBeInspectedAndDeleted()
    {
        $job_id = \DB::table('failed_jobs')->insertGetId([
            'connection' => 'database',
            'queue'      => 'emails',
            'payload'    => json_encode(['displayName' => 'App\\Jobs\\SendReplyToCustomer', 'data' => ['command' => serialize('placeholder')]]),
            'exception'  => 'Connection refused',
            'failed_at'  => now(),
        ]);

        // The status page calls it out at the top, with Retry All; its details open in a dialog.
        $status = $this->systemStatus($this->admin);
        $problem = collect($status['problems'])->firstWhere('key', 'failed_jobs');
        $this->assertSame(['1 job failed', 'retryAllFailedJobs'], [$problem['text'], $problem['action']]);
        $this->assertSame([(string) $job_id], array_column($status['failedJobs'], 'id'));
        $this->assertSame(['emails'], $status['failedQueues']);

        $details = $this->systemRun($this->admin, 'jobDetails', ['jobId' => (string) $job_id]);
        $this->assertSame('Connection refused', $details['exception']);
        $this->assertSame('placeholder', $details['command']);

        $this->assertSame('Failed jobs deleted', $this->systemRun($this->admin, 'deleteFailedJobs', ['queue' => 'emails'])['message']);
        $this->assertFalse(\DB::table('failed_jobs')->where('id', $job_id)->exists());
    }

    public function testSystemToolsRunCommands()
    {
        // Tools are Status's Maintenance now.
        $this->actingAs($this->admin)->get(route('system.tools'))->assertRedirect(route('system'));
        $this->systemRun($this->admin, 'clearCache');
        $this->assertCommandCalled('tallport:clear-cache');

        $this->actingAs($this->admin)->get(route('system'))->assertOk();
        $this->assertEmpty(array_diff(['Maintenance', 'Clear Cache', 'Sign Out Everyone…'], $this->words('system')));
        $this->systemRun($this->admin, 'fetchEmails', ['days' => 2, 'unseen' => false, 'debug' => true]);
        $this->assertSame(['error' => 'invalidArguments'], $this->systemRun($this->admin, 'fetchEmails', ['days' => 0]));
        $this->assertSame(['error' => 'invalidArguments'], $this->systemRun($this->admin, 'fetchEmails', ['unseen' => 'no']));
        $fetch = collect(\Tests\Support\StubCommand::$calls)->firstWhere('name', 'tallport:fetch-emails');
        $this->assertStringContainsString('--days=2', $fetch['arguments']);
        $this->assertStringContainsString('--unseen=0', $fetch['arguments']);
        $this->assertStringContainsString('--debug=1', $fetch['arguments']);
    }

    public function testStatusInTheSidebarCountsWhatNeedsAttention()
    {
        // A failed job that can run again.
        dispatch(function () {
        })->onConnection('database')->onQueue('emails');
        $job = \DB::table('jobs')->orderBy('id', 'desc')->first();
        \DB::table('jobs')->where('id', $job->id)->delete();
        $failed_id = \DB::table('failed_jobs')->insertGetId(['connection' => 'database', 'queue' => 'emails', 'payload' => $job->payload, 'exception' => 'Connection refused', 'failed_at' => now()]);
        $count = \App\Http\Controllers\SystemController::cacheProblemCount();
        // An optional extension missing needs no action: not a problem.
        $data = \App\Http\Controllers\SystemController::statusData();
        $data['php_extensions']['gmp'] = false;
        $this->assertNotContains('extension', array_column(\App\Http\Controllers\SystemController::problems($data), 0));
        $this->assertGreaterThanOrEqual(1, $count);

        $rows = $this->settingsSidebarRows($this->settingsSidebarData($this->actingAs($this->admin)->get(route('settings', ['section' => 'general']))->assertOk()));
        $this->assertSame([$count, trans_choice('Status, 1 needs attention|Status, :count need attention', $count)], [$rows[route('system')]['badge'], $rows[route('system')]['label']]);
        $this->assertArrayHasKey(route('logs'), $rows);

        // Retry All: the failed jobs again.
        $this->systemRun($this->admin, 'retryAllFailedJobs');
        $this->assertFalse(\DB::table('failed_jobs')->where('id', $failed_id)->exists());
    }

    // Modules.

    public function testModuleActionsWithoutNetwork()
    {
        $unknown = $this->moduleApi($this->admin, 'Module/set', ['update' => ['nosuchmodule' => ['active' => true]]]);
        $this->assertSame(['type' => 'notFound', 'description' => 'Module not found: nosuchmodule'], $unknown['notUpdated']['nosuchmodule']);

        // No licences: FreeScout's install and license actions are gone.
        $this->assertSame(['error' => 'invalidArguments'], $this->moduleApi($this->admin, 'Module/set', ['update' => ['nosuchmodule' => ['license' => 'x']]]));
        $this->actingAs($this->admin)->get(route('modules'))->assertOk()->assertDontSee('License');

        $this->assertSame(['error' => 'forbidden'], $this->moduleApi($this->createUser(), 'Module/set', ['update' => ['x' => ['active' => true]]]));
    }
}
