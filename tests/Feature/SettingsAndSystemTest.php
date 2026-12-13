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
        foreach (['general', 'emails', 'alerts'] as $section) {
            $this->actingAs($this->admin)->get('/app-settings/'.$section)->assertStatus(200);
        }
        $this->actingAs($this->admin)->get('/app-settings/no-such-section')->assertStatus(404);
    }

    public function testSaveGeneralSettings()
    {
        $response = $this->postForm($this->admin, '/app-settings/general', ['settings' => [
            'company_name'     => 'Tallport Inc.',
            'email_branding'   => '',
            'open_tracking'    => 1,
            'time_format'      => 1,
            'timezone'         => 'Europe/Amsterdam',
            'locale'           => 'nl',
            'max_message_size' => 20,
        ]]);

        $response->assertRedirect(route('settings', ['section' => 'general']));
        $this->assertSame('Tallport Inc.', Option::where('name', 'company_name')->value('value'));
        // Options, not .env (App\Misc\DatabaseSettings); queue workers restart to read them.
        Option::$cache = [];
        $this->assertSame('Europe/Amsterdam', Option::get('timezone'));
        $this->assertSame('nl', Option::get('locale'));
        $this->assertSame('20', Option::get('max_message_size'));
        $this->assertSame("APP_TIMEZONE=UTC\nAPP_LOCALE=en\n", $this->envFile());
        $this->assertNotContains('tallport:clear-cache', array_column(\Tests\Support\StubCommand::$calls, 'name'));
        $this->assertTrue(\App\Job::pending('default', 'App\Jobs\RestartQueueWorker')->isNotEmpty());
    }

    public function testSaveMailSettings()
    {
        $this->postForm($this->admin, '/app-settings/emails', ['settings' => [
            'mail_from' => 'not-an-email', 'mail_driver' => 'mail', 'mail_password' => '',
        ]])->assertSessionHasErrors('settings.mail_from');

        $this->postForm($this->admin, '/app-settings/emails', ['settings' => [
            'mail_from'     => 'helpdesk@example.org',
            'mail_driver'   => 'smtp',
            'mail_host'     => '',
            'mail_port'     => 587,
            'mail_username' => 'helpdesk',
            'mail_password' => 'smtp-secret',
        ]])->assertRedirect(route('settings', ['section' => 'emails']));

        $this->assertSame('helpdesk@example.org', Option::where('name', 'mail_from')->value('value'));
        $this->assertSame('smtp', Option::where('name', 'mail_driver')->value('value'));
        $stored_password = Option::where('name', 'mail_password')->value('value');
        $this->assertNotSame('smtp-secret', $stored_password, 'Stored encrypted.');
        $this->assertSame('smtp-secret', decrypt($stored_password));
    }

    /**
     * Leaving out the password keeps it, like the masked value the form
     * sends; it used to give a 500 (S1).
     */
    public function testMailSettingsWithoutPasswordKeepIt()
    {
        $this->postForm($this->admin, '/app-settings/emails', ['settings' => [
            'mail_from' => 'helpdesk@example.org', 'mail_driver' => 'smtp', 'mail_password' => 'smtp-secret',
        ]]);
        Option::$cache = [];

        $this->postForm($this->admin, '/app-settings/emails', ['settings' => [
            'mail_from' => 'support@example.org', 'mail_driver' => 'smtp',
        ]])->assertRedirect(route('settings', ['section' => 'emails']));

        $this->assertSame('support@example.org', Option::where('name', 'mail_from')->value('value'));
        $this->assertSame('smtp-secret', decrypt(Option::where('name', 'mail_password')->value('value')));
    }

    public function testSystemTestEmail()
    {
        $response = $this->postAjax($this->admin, '/app-settings/ajax', ['action' => 'send_test', 'to' => 'me@example.org']);

        $this->assertSame('success', $response->json()['status'], json_encode($response->json()));
        $emails = $this->sentEmailsTo('me@example.org');
        $this->assertCount(1, $emails);
        $this->assertSame('test.mailbox', $emails[0]->getHeaders()->get('X-Tallport-Mail-Type')->getFieldBody());
        $this->assertEquals(SendLog::MAIL_TYPE_TEST, SendLog::where('email', 'me@example.org')->value('mail_type'));
    }

    public function testSettingsAreAdminOnly()
    {
        $agent = $this->createUser();

        $this->postForm($agent, '/app-settings/general', ['settings' => ['company_name' => 'Hijacked']])->assertStatus(403);
        $this->assertSame(403, $this->postAjax($agent, '/app-settings/ajax', ['action' => 'send_test', 'to' => 'me@example.org'])->status());
        $this->assertNull(Option::where('name', 'company_name')->value('value'));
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

    public function testSystemStatusChecksLoadAfterThePage()
    {
        // The page brings the browser its words; the checks (running commands and more) come from System/status after it.
        $this->actingAs($this->admin)->get(route('system'))->assertOk()
            ->assertSee('data-app-system-status', false)->assertSee('Background Tasks')->assertDontSee('tallport:fetch-emails')
            // Settings' search finds it by its sections and rows.
            ->assertSee('data-search="'.e(\App\Misc\Sidebar::pageKeywords('system')).'"', false);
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

        $this->actingAs($this->admin)->get(route('system'))->assertOk()
            ->assertSee('Maintenance')->assertSee('Clear Cache')->assertSee('Sign Out Everyone…');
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

        $this->actingAs($this->admin)->get(route('settings', ['section' => 'general']))->assertOk()
            ->assertSee('aria-label="'.trans_choice('Status, 1 needs attention|Status, :count need attention', $count).'"', false)
            ->assertSee('f-badge--warning', false)->assertSee(route('logs'), false);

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

    /**
     * Livewire's script is a published file (public/vendor/livewire, kept in step by
     * composer's post-update-cmd), not its PHP route, which web servers that serve
     * every .js URL as a file answer with 404.
     */
    public function testLivewireScriptIsAPublishedFile()
    {
        $this->actingAs($this->admin)->get('/?dashboard=1')->assertOk()
            ->assertSee('/vendor/livewire/livewire', false)
            ->assertDontSee(\Livewire\Mechanisms\HandleRequests\EndpointResolver::prefix().'/livewire', false);
    }
}
