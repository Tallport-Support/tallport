<?php

namespace Tests\Feature;

use App\Http\Controllers\SettingsController;
use App\Ai\Document;
use App\Ai\Documents;
use App\Jobs\AiIndexDocument;
use App\Option;
use App\SendLog;
use Illuminate\Support\Facades\Bus;
use Laravel\Ai\Embeddings;
use Tests\FeatureTestCase;

/**
 * Settings (SettingsController): what a save stores when fields are left
 * out, the AI settings tidied before saving, sections modules add, and
 * the test email failing.
 *
 * Saves write .env: a temporary copy, as in SettingsAndSystemTest.
 */
class SettingsControllerTest extends FeatureTestCase
{
    protected $admin;
    protected $env_dir;
    protected $filters = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->env_dir = sys_get_temp_dir().'/tallport-env-'.uniqid();
        mkdir($this->env_dir);
        file_put_contents($this->env_dir.'/.env.testing', "APP_TIMEZONE=UTC\nAPP_LOCALE=en\n");
        $this->app->useEnvironmentPath($this->env_dir);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->filters as [$name, $callback]) {
                \Eventy::removeFilter($name, $callback, 20);
            }
            @unlink($this->env_dir.'/.env.testing');
            @rmdir($this->env_dir);
        } finally {
            parent::tearDown();
        }
    }

    protected function addFilter($name, $callback)
    {
        \Eventy::addFilter($name, $callback, 20, 2);
        $this->filters[] = [$name, $callback];
    }

    protected function postForm($uri, array $data)
    {
        \Session::start();

        return $this->actingAs($this->admin)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function envFile()
    {
        return file_get_contents($this->env_dir.'/.env.testing');
    }

    public function testUnknownSectionIsNotFound()
    {
        $this->postForm('/app-settings/no-such-section', ['settings' => ['x' => 1]])->assertNotFound();
        $this->assertNull((new SettingsController())->getSectionParams('api', 'no_such_param'));
    }

    /**
     * Off is stored as off when it is on by default, and an empty list as empty, rather than
     * falling back to the default; a medium of new users' notifications left out stays as it is.
     */
    public function testOffAndEmptyAreStored()
    {
        Option::set('email_branding', true);
        $this->assertNull($this->changeAppSettings($this->admin, ['poweredBy' => false, 'userPermissions' => [\App\User::PERM_DELETE_CONVERSATIONS]]));

        Option::$cache = [];
        $this->assertFalse((bool) Option::get('email_branding', true));
        $this->assertNotNull(Option::where('name', 'email_branding')->first(), 'Stored, not removed.');
        $this->assertEquals([\App\User::PERM_DELETE_CONVERSATIONS], Option::get('user_permissions'));
        $this->assertStringNotContainsString('APP_USER_PERMISSIONS', $this->envFile());

        Option::set('subscription_defaults', ['1' => [1], '2' => [2]]);
        $this->assertNull($this->changeAppSettings($this->admin, ['defaultNotifications' => ['email' => []], 'alertRecipients' => 'ops@example.org']));
        Option::$cache = [];
        $this->assertEquals([\App\Subscription::MEDIUM_EMAIL => [], \App\Subscription::MEDIUM_BROWSER => [2]], Option::get('subscription_defaults', 'default'));
        $this->assertSame('ops@example.org', Option::get('alert_recipients'));
        $refused = $this->changeAppSettings($this->admin, ['alertRecipients' => 'ops@example.org, nobody']);
        $this->assertSame(['alertRecipients'], $refused['properties']);
        $this->assertSame(['email' => [], 'browser' => [2]], $this->appSettings($this->admin)['defaultNotifications']);
    }

    public function testAiSettingsAreTidied()
    {
        $this->postForm('/app-settings/ai', ['settings' => [
            'aiassistant.providers' => [
                'p1'  => ['provider' => 'openai', 'api_key' => 'sk-one'],
                'new' => ['provider' => 'anthropic', 'api_key' => ''],
            ],
            'aiassistant.documentation.embedding_provider' => ' Mistral ',
            'aiassistant.documentation.embedding_base_url' => ' https://embed.example.org/v1/ ',
            'aiassistant.documentation.embedding_model'    => ' mistral-embed ',
        ]])->assertSessionHasNoErrors()->assertRedirect(route('settings', ['section' => 'ai']));

        Option::$cache = [];
        $this->assertSame(['p1'], array_column(Option::get('aiassistant.providers'), 'id'), 'A new provider without the key it needs is not added.');
        $this->assertSame('mistral', Option::get('aiassistant.documentation.embedding_provider'));
        $this->assertSame('https://embed.example.org/v1', Option::get('aiassistant.documentation.embedding_base_url'));
        $this->assertSame('mistral-embed', Option::get('aiassistant.documentation.embedding_model'));

        $this->postForm('/app-settings/ai', ['settings' => ['aiassistant.documentation.embedding_provider' => 'no-such-provider']]);
        Option::$cache = [];
        $this->assertSame('openai', Option::get('aiassistant.documentation.embedding_provider'));
    }

    /**
     * Saved as they change (Tallport.autoSave(); General, Mail Settings and Alerts in the browser), in
     * the background: the section as a level beside the sidebar, no Save button; what's wrong is
     * answered, and nothing is saved then.
     */
    public function testSavedAsTheyChange()
    {
        $this->actingAs($this->admin)->get(route('settings', ['section' => 'general']))->assertOk()
            ->assertSee('f-drilldown', false)->assertSee('>General</h2>', false)->assertSee('data-app-settings', false)
            ->assertDontSee('form="page-form"', false);
        $this->actingAs($this->admin)->get(route('settings', ['section' => 'api']))->assertOk()
            ->assertSee('Tallport.autoSave($el)', false)->assertDontSee('form="page-form"', false);

        \Session::start();
        $this->postAjax($this->admin, '/app-settings/api', ['settings' => ['api.cors_hosts' => 'https://app.example.org']])
            ->assertOk()->assertJson(['status' => 'success', 'reload' => false]);
        Option::$cache = [];
        $this->assertSame('https://app.example.org', Option::get('api.cors_hosts'));
        $this->assertNull(session('flash_success_floating'), 'Nothing to show on the next page.');

        // Said on the field's row (its control found by the key), beside its label.
        $this->postAjax($this->admin, '/app-settings/ai', ['settings' => ['aiassistant.drafts_per_day' => 'many']])
            ->assertStatus(422)->assertJsonPath('status', 'error')
            ->assertJsonPath('errors', ['settings.aiassistant.drafts_per_day' => ['The value must be an integer.']]);

        // A provider added: the page reloads, so the form's new provider isn't sent again.
        $this->postAjax($this->admin, '/app-settings/ai', ['settings' => ['aiassistant.providers' => [
            'p1' => ['provider' => 'openai', 'api_key' => 'sk-one'], 'new' => ['provider' => 'anthropic', 'api_key' => 'sk-two'],
        ]]])->assertJson(['status' => 'success', 'reload' => true]);
        Option::$cache = [];
        $this->postAjax($this->admin, '/app-settings/ai', ['settings' => ['aiassistant.providers' => [
            'p1' => ['provider' => 'openai', 'api_key' => '******'], 'p2' => ['provider' => 'anthropic', 'api_key' => '******'],
        ]]])->assertJson(['status' => 'success', 'reload' => false]);

        // Retention keeps its Save button: what it deletes is shown before it's saved.
        $this->actingAs($this->admin)->get(route('settings', ['section' => 'retention']))->assertOk()
            ->assertSee('form="page-form"', false)->assertDontSee('Tallport.autoSave', false);
    }

    public function testChangingEmbeddingSettingsQueuesExistingDocumentsAgain()
    {
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        $mailbox = $this->createMailbox();
        $document = new Document();
        $document->mailbox_id = $mailbox->id;
        $document->title = 'Guide';
        $document->source_type = Document::SOURCE_TYPE_API;
        $document->source_url = 'api://guide';
        $document->enabled = true;
        $document->setContent('Android guide.');
        $document->save();
        Embeddings::fake(fn ($prompt) => array_fill(0, count($prompt->inputs), [1.0, 0.0, 0.1]));
        Documents::index($document);
        $old_fingerprint = $document->fresh()->embedding_fingerprint;
        Bus::fake([AiIndexDocument::class]);

        $this->postForm('/app-settings/ai', ['settings' => [
            'aiassistant.documentation.embedding_base_url' => 'https://embed.example.org/v1/',
        ]])->assertSessionHasNoErrors()->assertRedirect(route('settings', ['section' => 'ai']));

        $this->assertNotSame($old_fingerprint, Documents::embeddingFingerprint());
        $this->assertSame(Document::STATUS_PENDING, $document->fresh()->status);
        Bus::assertDispatched(AiIndexDocument::class, fn ($job) => $job->document_id == $document->id);
    }

    /**
     * Modules add sections (settings.sections, settings.section_settings,
     * settings.section_params): their settings can go to .env encrypted,
     * and have their own defaults.
     */
    public function testModuleSection()
    {
        $this->addFilter('settings.sections', function ($sections) {
            return $sections + ['demo' => ['title' => 'Demo', 'icon' => 'cog', 'order' => 900]];
        });
        $this->addFilter('settings.section_settings', function ($settings, $section) {
            return $section == 'demo' ? ['demo.token' => '', 'demo.empty_token' => '', 'demo.enabled' => true, 'demo.note' => ''] : $settings;
        });
        $this->addFilter('settings.section_params', function ($params, $section) {
            return $section == 'demo' ? ['settings' => [
                'demo.token'       => ['env' => 'DEMO_TOKEN', 'encrypt' => true],
                'demo.empty_token' => ['env' => 'DEMO_EMPTY_TOKEN', 'encrypt' => true],
                'demo.enabled'     => ['default' => true],
            ]] : $params;
        });
        Option::set('demo.note', 'old note');

        $this->postForm('/app-settings/demo', ['settings' => ['demo.token' => 'tok-123']])
            ->assertRedirect(route('settings', ['section' => 'demo']));

        preg_match('/^DEMO_TOKEN=(.*)$/m', $this->envFile(), $m);
        $this->assertNotSame('tok-123', trim($m[1] ?? '', '"\''));
        $this->assertSame('tok-123', decrypt(trim($m[1], '"\'')));
        $this->assertMatchesRegularExpression('/^DEMO_EMPTY_TOKEN=(""|)$/m', $this->envFile(), 'Nothing to encrypt.');
        Option::$cache = [];
        $this->assertSame('0', (string) (int) Option::get('demo.enabled', 'missing'), 'Off, not the default.');
        $this->assertNull(Option::where('name', 'demo.note')->first(), 'Without a default: removed.');
        $this->assertCommandCalled('tallport:clear-cache');
    }

    public function testTestEmailNeedsARecipient()
    {
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'testSending'));
        $this->assertCount(0, SendLog::all());
        // The test email was sent with the old page's ajax.
        $this->postAjax($this->admin, '/app-settings/ajax', ['action' => 'send_test', 'to' => 'me@example.org'])->assertNotFound();
    }

    /**
     * Sending fails with this error message.
     */
    protected function failSending($message)
    {
        $failing = new class($message) extends \Symfony\Component\Mailer\Transport\AbstractTransport {
            protected $error;

            public function __construct($error)
            {
                parent::__construct();
                $this->error = $error;
            }

            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException($this->error);
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        };
        // An extender of the binding (not the built manager), so mail managers built later
        // (MailHelper rebuilds them) use it too.
        $this->app->forgetInstance('mail.manager');
        $this->app->extend('mail.manager', function ($manager) use ($failing) {
            return static::captureAllMailDrivers($manager, $failing);
        });
        \Mail::swap(app('mail.manager'));
    }

    public function testTestEmailFailureIsShown()
    {
        $this->failSending('Connection refused by smtp.example.org');

        $result = $this->appSettingsApi($this->admin, 'testSending', ['to' => 'me@example.org']);

        $this->assertSame([false, 'Connection refused by smtp.example.org'], [$result['sent'], $result['message']]);
        $this->assertEquals(SendLog::STATUS_SEND_ERROR, SendLog::where('email', 'me@example.org')->value('status'));
        $this->assertSame('me@example.org', Option::get('send_test_to'), 'The address is remembered.');
    }

    /**
     * A failure without a message is still a failure, with a general
     * message.
     */
    public function testTestEmailFailureWithoutAMessage()
    {
        $this->failSending('');

        $result = $this->appSettingsApi($this->admin, 'testSending', ['to' => 'me@example.org']);

        $this->assertSame([false, 'Error occurred sending email. Please check your mail server logs for more details.'], [$result['sent'], $result['message']]);
    }
}
