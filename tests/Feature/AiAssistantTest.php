<?php

namespace Tests\Feature;

use App\Ai\Agents\ConversationSummarizer;
use App\Ai\Agents\ThreadTranslator;
use App\Ai\Settings;
use App\Ai\Summaries;
use App\Ai\Translations;
use App\Conversation;
use App\Option;
use App\Thread;
use Livewire\Livewire;
use Tests\FeatureTestCase;

/**
 * AI Assistant: settings, conversation summaries and translations of
 * customers' messages, with the AI provider faked.
 */
class AiAssistantTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        Option::$cache = [];
    }

    protected function configureAi(array $options = [])
    {
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.summary_conversation_threshold', 0);
        foreach ($options as $name => $value) {
            Option::set($name, $value);
        }
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function receiveCustomerEmail($body = "Hallo,\n\nWaar blijft mijn bestelling?")
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>',
            'to'   => $this->mailbox->email,
            'body' => $body,
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function fakeAi()
    {
        $summary = ['one_liner' => 'Customer asks where the order is', 'background' => '', 'memory' => 'Customer asks where the order is.'];
        $translation = ['translation' => "Hello,\n\nWhere is my order?", 'same_language' => false, 'detected_language' => 'nl'];
        ConversationSummarizer::fake(fn () => new \Laravel\Ai\Responses\StructuredTextResponse(
            $summary, json_encode($summary), new \Laravel\Ai\Responses\Data\TextUsage(1, 1), new \Laravel\Ai\Responses\Data\Meta
        ));
        ThreadTranslator::fake(fn () => new \Laravel\Ai\Responses\StructuredTextResponse(
            $translation, json_encode($translation), new \Laravel\Ai\Responses\Data\TextUsage(1, 1), new \Laravel\Ai\Responses\Data\Meta
        ));
    }

    protected function getConversationPage($user, Conversation $conversation)
    {
        $response = $this->actingAs($user)->get('/conversation/'.$conversation->id);
        for ($i = 0; $i < 3 && $response->isRedirect(); $i++) {
            $response = $this->actingAs($user)->get($response->headers->get('Location'));
        }

        return $response;
    }

    /**
     * The conversation and its messages (oldest first) as its page carries them for the browser
     * (App\Misc\BrowserApp::paneData()), opened as the user opens it: what's missing is asked for.
     */
    protected function pane($user, Conversation $conversation)
    {
        return $this->paneData($this->getConversationPage($user, $conversation)->assertOk());
    }

    /**
     * Calls to the API as the user (JMAP), their responses by call ID.
     */
    protected function jmap($user, array $calls)
    {
        foreach ($calls as $i => $call) {
            $calls[$i][1] = ['accountId' => \App\Jmap\Session::ACCOUNT_ID] + $call[1];
        }
        $responses = $this->actingAs($user)->postJson(route('jmap.api'), [
            'using' => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT], 'methodCalls' => $calls,
        ])->assertOk()->json('methodResponses');

        return array_column($responses, 1, 2);
    }

    // Settings.

    public function testSettingsPageRenders()
    {
        $this->actingAs($this->admin)->get('/app-settings/ai')
            ->assertStatus(200)
            ->assertSee('Embedding Provider');
        $this->actingAs($this->agent)->get('/app-settings/ai')->assertStatus(403);
    }

    public function testSaveSettings()
    {
        $other = $this->createMailbox();

        $this->postForm($this->admin, '/app-settings/ai', ['settings' => [
            'aiassistant.providers'                       => [
                'p1'  => ['provider' => 'Anthropic', 'api_key' => 'sk-secret', 'base_url' => 'https://ai.example.org/v1/'],
                'new' => ['provider' => 'openai', 'api_key' => 'sk-two', 'base_url' => ''],
            ],
            'aiassistant.models'                          => [
                'summaries'    => ['primary' => ['provider' => 'p1', 'model' => ' claude-test '], 'backup' => ['provider' => 'p2', 'model' => 'gpt-backup']],
                'translations' => ['primary' => ['provider' => 'p2', 'model' => 'gpt-cheap'], 'backup' => ['provider' => '', 'model' => 'ignored']],
            ],
            'aiassistant.documentation.embedding_provider' => 'same',
            'aiassistant.documentation.chunk_size'        => 99,
            'aiassistant.summary_conversation_threshold'  => 50,
            'aiassistant.translation_language'            => 'nl',
            'aiassistant.drafts_per_day'                  => 7,
            'aiassistant.daily_tokens'                    => 50000,
            'aiassistant.translations_per_customer_hour'  => 20,
        ]])->assertRedirect(route('settings', ['section' => 'ai']));

        Option::$cache = [];
        $this->assertSame(['p1', 'p2'], array_keys(Settings::providers()));
        $this->assertSame('anthropic', Settings::provider());
        $this->assertSame('sk-secret', Settings::apiKey());
        $this->assertNotSame('sk-secret', Option::get('aiassistant.providers')[0]['api_key']);
        $this->assertSame('https://ai.example.org/v1', Settings::baseUrl());
        $this->assertSame(['primary' => ['p1', 'claude-test'], 'backup' => ['p2', 'gpt-backup']], Settings::featureModels('summaries'));
        $this->assertSame(['primary' => ['p2', 'gpt-cheap'], 'backup' => null], Settings::featureModels('translations'));
        $this->assertSame([['tallport-p1', 'claude-test'], ['tallport-p2', 'gpt-backup']], Settings::attempts('summaries'));
        $this->assertSame(500, (int) Option::get('aiassistant.documentation.chunk_size'));
        $this->assertSame(10, Settings::summaryThreshold());
        $this->assertSame(7, Settings::draftsPerDay(null));
        $this->assertSame(50000, Settings::dailyTokens());
        $this->assertSame(20, Settings::translationsPerCustomerHour());

        // The masked key keeps the key; a provider removed: its features use the first.
        $this->postForm($this->admin, '/app-settings/ai', ['settings' => [
            'aiassistant.providers' => ['p1' => ['provider' => 'anthropic', 'api_key' => '******'], 'p2' => ['provider' => 'openai', 'api_key' => '******', 'remove' => 1]],
            'aiassistant.models'    => Option::get('aiassistant.models'),
        ]]);
        Option::$cache = [];
        $this->assertSame('sk-secret', Settings::apiKey());
        $this->assertSame(['p1'], array_keys(Settings::providers()));
        $this->assertSame(['primary' => ['p1', 'gpt-cheap'], 'backup' => null], Settings::featureModels('translations'));
        $this->assertNull(Settings::featureModels('summaries')['backup']);
    }

    /**
     * Each mailbox's AI Assistant is on its own page (a row on the mailbox's page, and in Settings ›
     * AI Assistant): features, language and glossary, chat translation; admins only.
     */
    public function testMailboxAiPage()
    {
        $this->configureAi(['aiassistant.translation_language' => 'nl']);
        $page = route('mailboxes.ai', ['id' => $this->mailbox->id]);

        $pages = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $this->mailbox->id])))['settings']['pages'];
        $this->assertSame('On · Dutch', collect($pages)->firstWhere('label', 'AI')['value']);
        // Only in the mailbox's settings: the AI page doesn't lead to a mailbox's.
        $this->actingAs($this->admin)->get('/app-settings/ai')->assertDontSee('href="'.$page.'"', false);
        $response = $this->actingAs($this->admin)->get($page)->assertOk()->assertDontSee('app-sidebar__back', false)->assertSeeInOrder(['>AI</h1>', 'data-app-mailbox-ai'], false);
        $data = $this->mailboxesPage($response);
        $ai = $data['ai']['list'][0];
        $this->assertSame([true, 'Dutch', ''], [$ai['isConfigured'], $ai['defaultLanguage'], $ai['language']]);
        $this->assertSame(['summaries' => true, 'translations' => true, 'drafts' => true, 'closing' => true], $ai['features']);
        $this->assertSame(['url' => '', 'secretKey' => '', 'signatureHeader' => 'X-FREESCOUT-SIGNATURE', 'guidance' => ''], $ai['customerContext']);
        $this->assertContains(['code' => 'de', 'option' => 'German (Deutsch)'], $data['aiChoices']['languages']);
        $this->assertSame('Default (:language)', $data['labels']['default_language']);
        $this->actingAs($this->agent)->get($page)->assertForbidden();
        $this->assertSame([], $this->mailboxApi($this->agent, 'MailboxAi/get', ['ids' => [(string) $this->mailbox->id]])['list']);
        $this->assertSame('notFound', $this->changeAi($this->agent, $this->mailbox, ['glossary' => 'Hijacked'])['type']);

        // Saved as it changes: what's given.
        $this->assertNull($this->changeAi($this->admin, $this->mailbox, [
            'features' => ['translations' => false, 'drafts' => false, 'closing' => false], 'language' => 'de', 'glossary' => " 12VPX\n", 'chatTranslation' => true,
            'translationNote' => true,
        ]));
        $this->assertSame('de', Settings::language($this->mailbox));
        $this->assertTrue(Settings::enabled('summaries', $this->mailbox));
        $this->assertFalse(Settings::enabled('translations', $this->mailbox));
        $this->assertFalse(Settings::enabled('drafts', $this->mailbox));
        $this->assertTrue(Settings::chatTranslation($this->mailbox));
        $this->assertTrue(Settings::translationNote($this->mailbox));
        $this->assertSame('12VPX', Settings::glossary($this->mailbox));

        // Chat translation off: the note kept (its control is off); everything off: "Off".
        $this->assertNull($this->changeAi($this->admin, $this->mailbox, ['features' => ['summaries' => false], 'chatTranslation' => false, 'language' => '']));
        $this->assertFalse(Settings::chatTranslation($this->mailbox));
        $this->assertTrue(Settings::translationNote($this->mailbox));
        $this->assertSame('nl', Settings::language($this->mailbox));
        $this->assertSame('Off', Settings::mailboxSummary($this->mailbox));

        $this->assertSame(['glossary'], array_keys($this->changeAi($this->admin, $this->mailbox, ['glossary' => str_repeat('a', 3001)])['messages']));
        $this->assertSame(['language'], array_keys($this->changeAi($this->admin, $this->mailbox, ['language' => 'tlh'])['messages']));
        $this->assertSame('invalidProperties', $this->changeAi($this->admin, $this->mailbox, ['features' => ['drafts' => 1]])['type']);

        // Not set up: says so, and saving changes nothing.
        Option::set('aiassistant.api_key', '');
        Option::$cache = [];
        $this->assertFalse($this->mailboxesPage($this->actingAs($this->admin)->get($page))['ai']['list'][0]['isConfigured']);
        $this->assertSame(['forbidden', 'AI isn\'t set up yet.'], array_values(array_intersect_key($this->changeAi($this->admin, $this->mailbox, ['features' => ['drafts' => true]]), ['type' => 1, 'description' => 1])));
        $this->assertFalse(Settings::enabled('drafts', $this->mailbox));
        $this->assertSame('Not set up', Settings::mailboxSummary($this->mailbox));
    }

    public function testMailboxAiChangesReachTheNextQueuedJob()
    {
        $conversation = $this->receiveCustomerEmail();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $this->configureAi(['aiassistant.translation_glossary' => [$this->mailbox->id => 'Old term']]);
        ThreadTranslator::fake([['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']]);

        $this->assertTrue(Settings::enabled('translations', $this->mailbox));
        $this->assertSame('Old term', Settings::glossary($this->mailbox));
        $worker_cache = Option::$cache;
        $worker = app('queue.worker');
        $queue = \Queue::connection('database_ai');

        $this->assertNull($this->changeAi($this->admin, $this->mailbox, ['features' => ['translations' => false], 'glossary' => 'New term']));
        $this->assertFalse(Settings::enabled('translations', $this->mailbox));
        Option::$cache = $worker_cache;
        $queue->push(new \App\Jobs\AiTranslateThread($thread->id, 'en'), '', 'ai');
        $worker->runNextJob('database_ai', 'ai', new \Illuminate\Queue\WorkerOptions());
        $this->assertFalse(Settings::enabled('translations', $this->mailbox));
        ThreadTranslator::assertNeverPrompted();

        $worker_cache = Option::$cache;
        $this->assertNull($this->changeAi($this->admin, $this->mailbox, ['features' => ['translations' => true], 'glossary' => 'Latest term']));
        Option::$cache = $worker_cache;
        $queue->push(new \App\Jobs\AiTranslateThread($thread->id, 'en'), '', 'ai');
        $worker->runNextJob('database_ai', 'ai', new \Illuminate\Queue\WorkerOptions());
        ThreadTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Latest term') && !str_contains($prompt->prompt, 'Old term'));
    }

    /**
     * A provider failure on the primary: its backup answers.
     */
    public function testTheBackupModelAnswersWhenThePrimaryFails()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-one'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-two'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['translations' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-x'], 'backup' => ['provider' => 'p2', 'model' => 'claude-y']]]);
        Option::$cache = [];
        $calls = 0;
        ThreadTranslator::fake(function () use (&$calls) {
            if (++$calls == 1) {
                throw new \Laravel\Ai\Exceptions\ProviderConnectionException('Incorrect API key provided');
            }

            return ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl'];
        });

        $thread = $this->receiveCustomerEmail()->threads()->first();

        $this->assertSame(2, $calls);
        $this->assertSame('Where is my order?', Translations::get($thread, 'en'));

        // No backup: the failure shows.
        Option::set('aiassistant.models', ['translations' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-x']]]);
        Option::$cache = [];
        ThreadTranslator::fake(function () {
            throw new \RuntimeException('Incorrect API key provided');
        });
        $other = $this->receiveCustomerEmail("Hallo,\n\nNog iets.")->threads()->first();
        [$kind, $message] = Translations::reason($other, 'en');
        $this->assertSame('error', $kind);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $message);
    }

    public function testLocalStreamCallbackFailureStopsBeforeTheBackup()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-one'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-two'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['translations' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-x'], 'backup' => ['provider' => 'p2', 'model' => 'claude-y']]]);
        Option::$cache = [];
        $calls = 0;
        ThreadTranslator::fake(function () use (&$calls) {
            $calls++;

            return ['translation' => 'Hello', 'same_language' => false, 'detected_language' => 'nl'];
        });

        try {
            (new ThreadTranslator('en'))->streamJson('Hallo', function () {
                throw new \RuntimeException('Local callback failed');
            });
            $this->fail('The callback failure should propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Local callback failed', $e->getMessage());
        }
        $this->assertSame(1, $calls);
    }

    public function testExpiredDeadlineDoesNotStartAModelCall()
    {
        $this->configureAi();
        ThreadTranslator::fake()->preventStrayPrompts();

        try {
            (new ThreadTranslator('en'))->streamJson('Hallo', null, microtime(true) - 1);
            $this->fail('The expired deadline should stop before the provider call.');
        } catch (\RuntimeException $e) {
            $this->assertSame("The AI took too long to answer.", $e->getMessage());
        }
        ThreadTranslator::assertNeverPrompted();
    }

    public function testInvalidCompletedTranslationsUseTheBackupModel()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-one'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-two'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['translations' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-x'], 'backup' => ['provider' => 'p2', 'model' => 'claude-y']]]);
        Option::$cache = [];
        $valid = ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl'];
        $invalid = [
            '{}',
            '[]',
            json_encode(['translation' => 'Hello', 'same_language' => false]),
            json_encode(['translation' => 'Hello', 'same_language' => 'false', 'detected_language' => 'nl']),
            json_encode(['translation' => ['Hello'], 'same_language' => false, 'detected_language' => 'nl']),
            json_encode(['translation' => '', 'same_language' => false, 'detected_language' => 'nl']),
            json_encode(['translation' => 'Hello', 'same_language' => true, 'detected_language' => 'nl']),
            json_encode(['translation' => 'Hello', 'same_language' => false, 'detected_language' => '']),
        ];

        foreach ($invalid as $bad_answer) {
            $calls = 0;
            ThreadTranslator::fake(function () use (&$calls, $bad_answer, $valid) {
                return ++$calls == 1 ? $bad_answer : $valid;
            });

            [$answer] = (new ThreadTranslator('en'))->streamJson('Hallo');

            $this->assertSame($valid, $answer, $bad_answer);
            $this->assertSame(2, $calls, $bad_answer);
        }
    }

    /**
     * Each provider's fast mode: a switch only where the provider has a faster tier, off unless
     * switched on (also for providers saved before it existed).
     */
    public function testFastModeSwitch()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-one'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'gemini', 'api_key' => encrypt('sk-two'), 'base_url' => ''],
            ['id' => 'p3', 'provider' => 'digitalocean', 'api_key' => encrypt('sk-three'), 'base_url' => ''],
        ]);
        Option::$cache = [];
        $this->assertSame([false, false, false], array_column(Settings::providers(), 'fast_mode'));

        $page = $this->actingAs($this->admin)->get('/app-settings/ai')->assertOk();
        // Every row has the switch, shown for the provider chosen in it (so changing it in the form
        // shows or hides it); a row without a fast tier never saves it (below).
        $page->assertSee('settings[aiassistant.providers][p1][fast_mode]', false)
            ->assertSee('settings[aiassistant.providers][p3][fast_mode]', false)
            ->assertSee('x-show="JSON.parse(\'[\u0022openai\u0022,\u0022anthropic\u0022]\').includes(preset)"', false)
            ->assertSee('Faster answers for translations, at a higher price per token (OpenAI priority processing, Anthropic fast mode).')
            ->assertSee('Faster answers for translations with OpenAI&#039;s models', false)
            ->assertSeeInOrder(['Google Gemini', 'DigitalOcean', 'Fast Mode']);

        $this->postForm($this->admin, '/app-settings/ai', ['settings' => [
            'aiassistant.providers' => [
                'p1' => ['provider' => 'openai', 'api_key' => '******', 'fast_mode' => 1],
                'p2' => ['provider' => 'gemini', 'api_key' => '******', 'fast_mode' => 1],
                'p3' => ['provider' => 'digitalocean', 'api_key' => '******'],
            ],
            'aiassistant.models' => Option::get('aiassistant.models', []),
        ]]);
        Option::$cache = [];
        $this->assertSame(['p1' => true, 'p2' => false, 'p3' => false], array_map(fn ($provider) => $provider['fast_mode'], Settings::providers()));
        $this->assertSame([true, false, false], array_column(Option::get('aiassistant.providers'), 'fast_mode'));
        $this->actingAs($this->admin)->get('/app-settings/ai')->assertSee('name="settings[aiassistant.providers][p1][fast_mode]" value="1" checked', false);
    }

    public function testSettingsRejectNonHttpUrls()
    {
        $this->postForm($this->admin, '/app-settings/ai', ['settings' => ['aiassistant.providers' => ['p1' => ['provider' => 'openai', 'base_url' => 'javascript:alert(1)']]]])
            ->assertSessionHasErrors('settings.aiassistant.providers.0.base_url');
    }

    public function testLanguageFromUserElseMailboxElseInstallation()
    {
        $this->assertSame('en', Settings::language($this->mailbox));

        Option::set('aiassistant.translation_language', 'fr');
        $this->assertSame('fr', Settings::language($this->mailbox));

        Option::set('aiassistant.mailbox_language', [$this->mailbox->id => 'de']);
        $this->assertSame('de', Settings::language($this->mailbox));

        // A user's: the language of their interface.
        $this->assertSame('en', Settings::language($this->mailbox, $this->agent));
        $this->agent->locale = 'ja';
        $this->assertSame('ja', Settings::language($this->mailbox, $this->agent));
        $this->agent->locale = 'zh-TW';
        $this->assertSame('zh-Hant', Settings::language($this->mailbox, $this->agent));
        $this->agent->locale = 'kz';
        $this->assertSame('kk', Settings::language($this->mailbox, $this->agent));
    }

    /**
     * Every language of the interface is one to translate into.
     */
    public function testEveryLocaleHasALanguage()
    {
        foreach (config('app.locales') as $locale) {
            $this->assertTrue(Settings::isLanguage(Settings::fromLocale($locale)), $locale);
            $this->assertTrue($locale == 'en' || Settings::fromLocale($locale) != 'en', $locale);
        }
        $this->assertSame('zh-Hans', Settings::fromLocale('zh-CN'));
        $this->assertSame('en', Settings::fromLocale('xx'));
    }

    public function testUserSetsLanguagesTheyReadAndAdminSetsDraftLimit()
    {
        // Their own preference; the limit is the admin's, on the profile.
        $page = $this->preferencesPage($this->actingAs($this->agent)->get(route('own.preferences'))->assertDontSee('AI Language'));
        $this->assertSame('No Translation Needed', $page['labels']['untranslated']);
        $this->assertContains(['zh-Hans', Settings::optionName('zh-Hans')], $page['preferences']['choices']['untranslatedLanguages']);
        $own = $this->usersPage($this->actingAs($this->agent)->get(route('own.profile'))->assertDontSee('app-preferences-data', false));
        $this->assertFalse($own['accounts']['list'][0]['myRights']['mayManage'], 'No limit of their own to set.');
        $managed = $this->usersPage($this->actingAs($this->admin)->get('/users/profile/'.$this->agent->id)->assertDontSee('app-preferences-data', false));
        $this->assertTrue(collect($managed['accounts']['list'])->firstWhere('id', (string) $this->agent->id)['myRights']['mayChangeAccount']);

        $this->assertNull($this->changePreferences($this->agent, ['untranslatedLanguages' => ['nl', 'zh-Hans']]));
        $this->assertSame('forbidden', $this->changeAccount($this->agent, $this->agent, ['aiDraftsPerDay' => 999])['type']);
        $this->agent->refresh();
        $this->assertSame(['nl', 'zh-Hans'], $this->agent->languages);
        $this->assertNull($this->agent->ai_drafts_per_day);
        $this->assertTrue(Settings::reads($this->agent, 'nl'));
        $this->assertTrue(Settings::reads($this->agent, 'en'));
        $this->assertFalse(Settings::reads($this->agent, 'de'));

        $this->assertSame(['aiDraftsPerDay'], $this->changeAccount($this->admin, $this->agent, ['aiDraftsPerDay' => 10001])['properties']);
        $this->assertNull($this->changeAccount($this->admin, $this->agent, ['aiDraftsPerDay' => 0]));
        $this->agent->refresh();
        $this->assertSame(['nl', 'zh-Hans'], $this->agent->languages, 'The profile leaves them alone.');
        $this->assertSame(0, Settings::draftsPerDay($this->agent));

        $this->changePreferences($this->agent, ['untranslatedLanguages' => []]);
        $this->assertNull($this->agent->fresh()->languages);

        $this->assertSame(['untranslatedLanguages'], $this->changePreferences($this->agent, ['untranslatedLanguages' => ['xx']])['properties']);
    }

    // Summaries and translations.

    public function testNothingIsSentToAiUntilConfigured()
    {
        $this->fakeAi();

        $conversation = $this->receiveCustomerEmail();
        $this->assertNull($this->pane($this->agent, $conversation)['messages'][0]['translation']);

        ConversationSummarizer::assertNeverPrompted();
        ThreadTranslator::assertNeverPrompted();
    }

    /**
     * The first message's translation brings the subject along: lists show it in the agent's
     * language, the original as its title. Later messages don't ask for it.
     */
    public function testSubjectIsTranslatedWithTheFirstMessage()
    {
        $this->configureAi();
        $translation = ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl', 'subject' => 'My order'];
        ThreadTranslator::fake(fn () => new \Laravel\Ai\Responses\StructuredTextResponse(
            $translation, json_encode($translation), new \Laravel\Ai\Responses\Data\TextUsage(1, 1), new \Laravel\Ai\Responses\Data\Meta
        ));
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email,
            'subject' => 'Mijn bestelling', 'body' => 'Waar blijft mijn bestelling?',
        ]));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();

        ThreadTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '<subject>') && str_contains($prompt->prompt, 'Mijn bestelling') && $prompt->agent->subject);
        $this->assertSame([$conversation->id => 'My order'], Translations::subjects([$conversation], $this->agent));
        $listed = $this->listed($this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id), $conversation->id);
        $this->assertSame(['Mijn bestelling', 'My order'], [$listed['subject'], $listed['translatedSubject']]);
    }

    public function testCustomerMessageIsSummarizedAndTranslated()
    {
        $this->configureAi();
        $this->fakeAi();

        $conversation = $this->receiveCustomerEmail();

        ConversationSummarizer::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, '<conversation>') && str_contains($prompt->prompt, 'Waar blijft mijn bestelling?');
        });
        ThreadTranslator::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, '<message>') && $prompt->agent->language == 'en';
        });

        $conversation->refresh();
        $this->assertSame('Customer asks where the order is', Summaries::get($conversation, 'en')['one_liner']);
        $this->assertFalse(Summaries::isStale($conversation, 'en'));
        $thread = $conversation->threads()->first();
        $this->assertSame("Hello,\n\nWhere is my order?", Translations::get($thread, 'en'));
        $this->assertFalse(Translations::isMissing($thread, 'en'));

        $pane = $this->pane($this->agent, $conversation);
        // No background: the sentence alone.
        $this->assertSame(['Customer asks where the order is', []], [$pane['conversation']['summary']['oneLiner'], $pane['conversation']['summary']['background']]);
        // Read in the agent's language: the translation is the message, the original (Translated from Dutch) folded below it.
        $translation = $pane['messages'][0]['translation'];
        $this->assertSame(['read', 'en', 'nl', 'Dutch'], [$translation['mode'], $translation['language'], $translation['otherLanguage'], $translation['otherLanguageName']]);
        $this->assertStringContainsString('Where is my order?', $translation['html']);
        $this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id)
            ->assertSee('Customer asks where the order is');

        // The list previews it in the agent's language too (where there's no summary line).
        $this->assertSame([$conversation->id => 'Hello, Where is my order?'], \App\Ai\Translations::previews([$conversation], $this->agent));

        // Shown once: viewing doesn't ask again.
        ConversationSummarizer::assertPromptedTimes(1);
        ThreadTranslator::assertPromptedTimes(1);
    }

    /**
     * A message's menu offers Translate when it has no translation for the user: also an
     * agent's reply (e.g. written with another translator). It is translated right away.
     */
    public function testTranslateOnRequestAlsoForReplies()
    {
        $this->configureAi();
        $this->fakeAi();
        $conversation = $this->receiveCustomerEmail();
        $reply = \App\Thread::createExtended(['type' => \App\Thread::TYPE_MESSAGE, 'body' => '<p>Uw bestelling is onderweg.</p>', 'created_by_user_id' => $this->agent->id], $conversation, $conversation->customer);
        $note = \App\Thread::createExtended(['type' => \App\Thread::TYPE_NOTE, 'body' => '<p>Intern</p>', 'created_by_user_id' => $this->agent->id], $conversation, $conversation->customer);

        $shown = fn () => collect($this->pane($this->agent, $conversation)['messages'])->keyBy('id');
        $this->assertTrue($shown()[(string) $reply->id]['mayTranslate']);
        $this->assertFalse($shown()[(string) $note->id]['mayTranslate']);

        ThreadTranslator::fake([['translation' => 'Your order is on its way.', 'same_language' => false, 'detected_language' => 'nl']]);
        $this->assertSame([(string) $reply->id], $this->jmap($this->agent, [['Message/translate', ['ids' => [(string) $reply->id]], 't']])['t']['translated']);
        $this->assertSame('Your order is on its way.', Translations::get($reply->fresh(), 'en'));
        $this->assertStringContainsString('Your order is on its way.', $shown()[(string) $reply->id]['translation']['html']);
        $this->assertFalse($shown()[(string) $reply->id]['mayTranslate']);

        // Notes stay untranslated, even when asked.
        $this->assertSame('forbidden', $this->jmap($this->agent, [['Message/translate', ['ids' => [(string) $note->id]], 't']])['t']['notTranslated'][$note->id]['type']);
        $this->assertNull(Translations::get($note->fresh(), 'en'));
    }

    /**
     * A message is translated as it looks: its links, images and layout (a signature's
     * business card) go as simple HTML and come back translated, shown made safe.
     */
    public function testTranslationKeepsLinksAndLayout()
    {
        $this->configureAi();
        $this->fakeAi();
        $conversation = $this->receiveCustomerEmail();
        $thread = \App\Thread::createExtended(['type' => \App\Thread::TYPE_CUSTOMER, 'body' => '<p style="color:red">Bedankt!</p><table><tr><td><b>Jane</b><br><a href="https://acme.test/card" onclick="x()">Mijn visitekaartje</a></td></tr></table><script>alert(1)</script>'], $conversation, $conversation->customer);

        ThreadTranslator::fake([['translation' => '<p>Thanks!</p><table><tr><td><b>Jane</b><br><a href="https://acme.test/card">My business card</a><script>alert(2)</script></td></tr></table>', 'same_language' => false, 'detected_language' => 'nl']]);
        Translations::translate($thread->fresh(), 'en');
        ThreadTranslator::assertPrompted(function ($prompt) {
            return $prompt->agent->html && str_contains($prompt->prompt, 'acme.test/card') && str_contains($prompt->prompt, 'Mijn visitekaartje</a>')
                && !str_contains($prompt->prompt, 'onclick') && !str_contains($prompt->prompt, '<script') && !str_contains($prompt->prompt, 'style=');
        });
        $this->assertTrue(Translations::isHtml($thread->fresh(), 'en'));

        $html = collect($this->pane($this->agent, $conversation)['messages'])->firstWhere('id', (string) $thread->id)['translation']['html'];
        $this->assertStringContainsString('<a href="https://acme.test/card"', $html);
        $this->assertStringContainsString('My business card', $html);
        $this->assertStringNotContainsString('alert(2)', $html);
    }

    /**
     * The tokens of each AI call are recorded, and the conversation's total is shown,
     * quietly, in its sidebar.
     */
    public function testTokensUsedPerConversation()
    {
        $this->configureAi(['aiassistant.translation_language' => 'en']);
        ThreadTranslator::fake([new \Laravel\Ai\Responses\TextResponse(
            json_encode(['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']),
            new \Laravel\Ai\Responses\Data\TextUsage(1200, 34), new \Laravel\Ai\Responses\Data\Meta
        )]);

        $conversation = $this->receiveCustomerEmail();
        $this->assertSame('Where is my order?', Translations::get($conversation->threads()->first(), 'en'));

        $this->assertSame(1234, \App\Ai\Usage::forConversation($conversation));
        $this->assertDatabaseHas('aiassistant_usage', ['conversation_id' => $conversation->id, 'mailbox_id' => $this->mailbox->id, 'customer_id' => $conversation->customer_id, 'feature' => 'translation', 'input_tokens' => 1200, 'output_tokens' => 34]);
        $this->assertSame(1234, $this->pane($this->agent, $conversation)['details']['aiTokens']);
    }

    /**
     * Over the mailbox's daily tokens, or the customer's translations per hour, a message
     * isn't translated (no AI call), and says why; drafts and summaries wait too.
     */
    public function testLimitsKeepTheAiFromBeingCalled()
    {
        $this->configureAi(['aiassistant.translation_language' => 'en', 'aiassistant.daily_tokens' => 1000]);
        $this->fakeAi();
        \App\Ai\Usage::create(['mailbox_id' => $this->mailbox->id, 'feature' => 'summary', 'input_tokens' => 900, 'output_tokens' => 100]);

        $conversation = $this->receiveCustomerEmail();
        ThreadTranslator::assertNeverPrompted();
        $this->assertSame('This mailbox has used its AI tokens for today.', $this->pane($this->agent, $conversation)['messages'][0]['untranslated']);
        $this->postAjax($this->agent, route('ai.drafts.store', ['id' => $conversation->id]), [])->assertStatus(429);
        // System Status says which mailboxes.
        $problems = collect(\App\Http\Controllers\SystemController::problems(\App\Http\Controllers\SystemController::statusData()))->keyBy(0);
        $this->assertSame($this->mailbox->name, $problems['ai_budget'][3]);

        // Tomorrow: translated.
        $this->travel(1)->days();
        $this->assertSame(0, \App\Ai\Usage::mailboxToday($this->mailbox->id));
        $this->assertTrue(Settings::withinBudget($this->mailbox));
        $this->assertNull(Translations::limit($conversation->threads()->first()));
        $this->getConversationPage($this->agent, $conversation);
        ThreadTranslator::assertPromptedTimes(1);

        // A customer's flood: translated up to the hourly limit.
        Option::set('aiassistant.translations_per_customer_hour', 1);
        Option::$cache = [];
        $flood = $this->receiveCustomerEmail("Hallo,\n\nNog een vraag.");
        ThreadTranslator::assertPromptedTimes(1);
        $this->assertSame('This customer sent more messages in the last hour than are translated.', $this->pane($this->agent, $flood)['messages'][0]['untranslated']);
    }

    public function testMessageInTheTargetLanguageIsNotTranslated()
    {
        $this->configureAi(['aiassistant.translation_language' => 'nl']);
        $this->fakeAi();
        ThreadTranslator::fake([['translation' => '', 'same_language' => true, 'detected_language' => 'nl']]);
        $this->agent->locale = 'nl';
        $this->agent->save();

        $conversation = $this->receiveCustomerEmail();
        $thread = $conversation->threads()->first();

        $this->assertNull(Translations::get($thread, 'nl'));
        $this->assertFalse(Translations::isMissing($thread->fresh(), 'nl'));
        $message = $this->pane($this->agent, $conversation)['messages'][0];
        $this->assertSame([null, null], [$message['translation'], $message['untranslated']]);
        ThreadTranslator::assertPromptedTimes(1);
    }

    /**
     * A nonempty translation is kept even if the detected language matches the target.
     */
    public function testMessageDetectedInTheTargetLanguageKeepsItsTranslation()
    {
        $this->configureAi(['aiassistant.translation_language' => 'nl']);
        $this->fakeAi();
        ThreadTranslator::fake([['translation' => 'Waar is mijn bestelling?', 'same_language' => false, 'detected_language' => 'nl']]);

        $thread = $this->receiveCustomerEmail()->threads()->first();

        $this->assertSame('Waar is mijn bestelling?', Translations::get($thread, 'nl'));
        $this->assertFalse(Translations::isMissing($thread->fresh(), 'nl'));
    }

    /**
     * A message without a translation says why.
     */
    public function testWhyAMessageIsNotTranslated()
    {
        $this->configureAi();
        $this->fakeAi();

        // Taken to be in the language already, in another one.
        ThreadTranslator::fake([['translation' => '', 'same_language' => true, 'detected_language' => 'nl']]);
        $conversation = $this->receiveCustomerEmail();
        $this->assertSame('The AI took this message to be in English already, though it detected Dutch.', $this->pane($this->agent, $conversation)['messages'][0]['untranslated']);

        // Failed: tried again when opened.
        ThreadTranslator::fake(function () {
            throw new \RuntimeException('Rate limit reached');
        });
        $conversation = $this->receiveCustomerEmail("Hallo,\n\nEen andere vraag.");
        $thread = $conversation->threads()->first();
        [$kind, $message] = Translations::reason($thread->fresh(), 'en');
        $this->assertSame('error', $kind);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $message);
        // (Opening it tried again, and failed again.)
        $this->assertMatchesRegularExpression('/^The AI failed \(Error occurred \(ID: [A-F0-9]{12}\)\)\. It tries again when the conversation is opened\.$/', $this->pane($this->agent, $conversation)['messages'][0]['untranslated']);
        ThreadTranslator::fake([['translation' => 'Another question.', 'same_language' => false, 'detected_language' => 'nl']]);
        $this->getConversationPage($this->agent, $conversation);
        $shown = $this->pane($this->agent, $conversation)['messages'][0];
        $this->assertStringContainsString('Another question.', $shown['translation']['html']);
        $this->assertNull($shown['untranslated']);
        $this->assertArrayNotHasKey('errors', \App\Ai\Summaries::data($thread->fresh()));

        // Only the start of a long message.
        ThreadTranslator::fake([['translation' => 'Long', 'same_language' => false, 'detected_language' => 'nl']]);
        $conversation = $this->receiveCustomerEmail(str_repeat('Waar blijft mijn bestelling? ', 200));
        $this->assertTrue($this->pane($this->agent, $conversation)['messages'][0]['translation']['truncated'], 'Only the first 4000 characters were translated.');

        // Nothing to translate.
        $thread = $conversation->threads()->first();
        \DB::table('threads')->where('id', $thread->id)->update(['body' => '<p> </p>', 'ai_assistant' => null]);
        Translations::translate($thread->fresh(), 'en');
        $this->assertSame(['no_text'], Translations::reason($thread->fresh(), 'en'));
        $this->assertFalse(Translations::isMissing($thread->fresh(), 'en'));

        // Not sent yet.
        \DB::table('threads')->where('id', $thread->id)->update(['ai_assistant' => null]);
        $this->assertSame(['waiting'], Translations::reason($thread->fresh(), 'en'));
    }

    public function testViewerGetsTheirOwnLanguage()
    {
        $this->configureAi();
        $this->fakeAi();
        $conversation = $this->receiveCustomerEmail();

        $this->agent->locale = 'de';
        $this->agent->save();
        ConversationSummarizer::fake([['one_liner' => 'Kunde fragt nach der Bestellung', 'background' => '', 'memory' => 'Kunde fragt nach der Bestellung']]);
        ThreadTranslator::fake([['translation' => 'Wo bleibt meine Bestellung?', 'same_language' => false, 'detected_language' => 'nl']]);

        // The first view asks for them (queued), later views show them.
        $this->getConversationPage($this->agent, $conversation)->assertStatus(200);
        $pane = $this->pane($this->agent, $conversation);
        $this->assertSame('Kunde fragt nach der Bestellung', $pane['conversation']['summary']['oneLiner']);
        $this->assertStringContainsString('Wo bleibt meine Bestellung?', $pane['messages'][0]['translation']['html']);
        $this->assertNotNull(Summaries::get($conversation->fresh(), 'en'));
    }

    public function testFeaturesCanBeTurnedOffPerMailbox()
    {
        $this->configureAi(['aiassistant.mailbox_features_off' => [$this->mailbox->id => ['summaries', 'translations']]]);
        $this->fakeAi();

        $conversation = $this->receiveCustomerEmail();
        $this->getConversationPage($this->agent, $conversation)->assertStatus(200);

        ConversationSummarizer::assertNeverPrompted();
        ThreadTranslator::assertNeverPrompted();
    }

    public function testNewMessageMakesTheSummaryStale()
    {
        $this->configureAi();
        $this->fakeAi();
        $conversation = $this->receiveCustomerEmail();
        $this->assertFalse(Summaries::isStale($conversation->fresh(), 'en'));

        ConversationSummarizer::fake([['one_liner' => 'Customer answered', 'background' => '', 'memory' => 'Customer answered']]);
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Our answer</p>',
        ]);

        $conversation->refresh();
        $this->assertSame('Customer answered', Summaries::get($conversation, 'en')['one_liner']);
        $this->assertFalse(Summaries::isStale($conversation, 'en'));
    }

    public function testFailingProviderIsLogged()
    {
        $this->configureAi();
        ConversationSummarizer::fake(function () {
            throw new \RuntimeException('Provider down');
        });
        ThreadTranslator::fake([['translation' => 'x', 'same_language' => false, 'detected_language' => 'nl']]);

        $conversation = $this->receiveCustomerEmail();

        $this->assertNull(Summaries::get($conversation->fresh(), 'en'));
        $this->assertNotNull(Translations::get($conversation->threads()->first(), 'en'));
    }

    public function testAiWorkerRunsOnceConfigured()
    {
        config(['queue.default' => 'database']);
        $workers = function () {
            $schedule = new \Illuminate\Console\Scheduling\Schedule();
            $method = new \ReflectionMethod(\App\Console\Kernel::class, 'schedule');
            $method->invoke($this->app->make(\Illuminate\Contracts\Console\Kernel::class), $schedule);

            return collect($schedule->events())->pluck('command')->filter(function ($command) {
                return str_contains((string) $command, 'queue:work');
            })->values();
        };

        $this->assertCount(2, $workers());
        $this->assertStringNotContainsString('queue:work (AI)', $this->systemStatusText($this->admin));

        $this->configureAi();
        $this->assertCount(3, $workers());
        $this->assertStringContainsString("queue:work 'database_ai' --queue='ai,".\Helper::getWorkerIdentifier(\App\Console\Kernel::AI_WORKER)."'", $workers()[2]);
        $this->assertStringContainsString('queue:work (AI)', $this->systemStatusText($this->admin));
    }

    // The earlier assistant's data.

    public function testConvertedSummaryWithoutDateIsShown()
    {
        $conversation = $this->receiveCustomerEmail();
        \DB::table('conversations')->where('id', $conversation->id)->update([
            'ai_assistant' => '{"summaries":{"en":{"one_liner":"Old one-liner","summary":"- Old summary"}}}',
        ]);

        // The one-liner shows; the old chronological summary doesn't, and it's made again.
        $this->assertSame(['Old one-liner', []], array_values(array_intersect_key($this->pane($this->agent, $conversation)['conversation']['summary'], ['oneLiner' => 1, 'background' => 1])));
        $this->actingAs($this->agent)->get('/mailbox/'.$this->mailbox->id)->assertSee('Old one-liner');
        $this->assertTrue(Summaries::isStale($conversation->fresh(), 'en'));
    }

    /**
     * A translation on its way shows in the translation's card; when it's done, open pages
     * show it without a reload (RealtimeConvNewThread, public/js/realtime.js).
     */
    public function testTranslationOnItsWayAndThenShown()
    {
        $this->configureAi();
        \Queue::fake([\App\Jobs\AiTranslateThread::class]);
        $conversation = $this->receiveCustomerEmail();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();

        $this->assertTrue($this->pane($this->agent, $conversation)['messages'][0]['isTranslating']);

        $broadcast = [];
        \Event::listen(\App\Events\RealtimeConvNewThread::class, function ($event) use (&$broadcast) {
            $broadcast[] = $event->data;
        });
        ThreadTranslator::fake([['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']]);
        (new \App\Jobs\AiTranslateThread($thread->id, 'en'))->handle();

        $this->assertContains($thread->id, array_column(array_filter($broadcast, fn ($data) => !empty($data['ai_updated'])), 'thread_id'));
        $shown = $this->pane($this->agent, $conversation)['messages'][0];
        $this->assertStringContainsString('Where is my order?', $shown['translation']['html']);
        $this->assertFalse($shown['isTranslating']);
    }

    /**
     * Opened in place (Conversation/open), as when its page loads: the AI is asked for what's
     * missing in the user's language; the history itself (the API) never asks.
     */
    public function testOpeningInPlaceAsksForWhatsMissing()
    {
        // Arrived before the AI was set up: nothing asked yet.
        $first = $this->receiveCustomerEmail();
        $second = $this->receiveCustomerEmail("Hallo,\n\nNog een vraag.");
        $this->configureAi();
        \Queue::fake([\App\Jobs\AiTranslateThread::class, \App\Jobs\AiSummarizeConversation::class]);
        $thread = $second->threads()->first();

        $this->jmap($this->agent, [['Message/query', ['filter' => ['conversationId' => (string) $second->id]], 'q'], ['Message/get', ['#ids' => ['resultOf' => 'q', 'name' => 'Message/query', 'path' => '/ids']], 'g']]);
        \Queue::assertNothingPushed();

        $this->jmap($this->agent, [['Conversation/open', ['id' => (string) $second->id, 'folderId' => (string) $first->folder_id], 'o']]);
        \Queue::assertPushed(\App\Jobs\AiTranslateThread::class, fn ($job) => $job->thread_id == $thread->id);
        \Queue::assertPushed(\App\Jobs\AiSummarizeConversation::class, fn ($job) => $job->conversation_id == $second->id);
        \Queue::assertNotPushed(\App\Jobs\AiTranslateThread::class, fn ($job) => $job->thread_id != $thread->id);
    }

    public function testTerminalTranslationFailureReplacesWaitingState()
    {
        $conversation = $this->receiveCustomerEmail();
        $this->configureAi();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();

        (new \App\Jobs\AiTranslateThread($thread->id, 'en'))->failed(new \RuntimeException('Worker timed out'));

        $reason = Translations::reason($thread->fresh(), 'en');
        $this->assertSame('error', $reason[0]);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $reason[1]);
        $shown = $this->pane($this->agent, $conversation)['messages'][0];
        $this->assertStringStartsWith('The AI failed', $shown['untranslated']);
        $this->assertFalse($shown['isTranslating']);
    }

    public function testTerminalSummaryFailureIsReported()
    {
        $conversation = $this->receiveCustomerEmail();
        $this->configureAi();
        \Log::spy();

        (new \App\Jobs\AiSummarizeConversation($conversation->id, 'en'))->failed(new \RuntimeException('Worker timed out'));

        \Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'Summary of conversation #'.$conversation->number)
            && str_contains($message, 'Worker timed out'));
    }

    /**
     * Where it stands, always; what's been tried and what's open only for long conversations.
     */
    public function testBackgroundOnlyForLongConversations()
    {
        $this->configureAi();
        $conversation = $this->receiveCustomerEmail();

        ConversationSummarizer::fake([['one_liner' => 'Short one', 'background' => '- Should not be kept', 'memory' => 'Order is missing.']]);
        Summaries::summarize($conversation, 'en');
        ConversationSummarizer::assertPrompted(fn ($prompt) => $prompt->agent->with_background === false);
        $this->assertSame('', Summaries::get($conversation->fresh(), 'en')['background']);

        for ($i = 0; $i < Summaries::BACKGROUND_MIN_MESSAGES; $i++) {
            $this->sendReply($this->agent, [
                'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Note '.$i.'</p>', 'is_note' => 1,
            ]);
        }
        ConversationSummarizer::fake([['one_liner' => 'Long one', 'background' => "- Restarting did not help\n- Still open: other users", 'memory' => 'Restarting did not help. Check other users.']]);
        Summaries::summarize($conversation->fresh(), 'en');
        ConversationSummarizer::assertPrompted(fn ($prompt) => $prompt->agent->with_background === true);

        $summary = $this->pane($this->agent, $conversation)['conversation']['summary'];
        $this->assertSame(['Long one', ['Restarting did not help', 'Still open: other users']], [$summary['oneLiner'], $summary['background']]);
    }

    /**
     * The heading's summary follows a new one: the realtime update (conversation-thread-created)
     * has the browser fetch the conversation again (public/js/app/main.js).
     */
    public function testTheHeadingsSummaryFollowsANewOne()
    {
        $this->configureAi();
        $conversation = $this->receiveCustomerEmail();
        $summary = fn () => $this->jmap($this->agent, [['Conversation/get', ['ids' => [(string) $conversation->id], 'properties' => ['summary']], 'c']])['c']['list'][0]['summary'];
        ConversationSummarizer::fake([['one_liner' => 'Order is missing', 'background' => '', 'memory' => 'Order is missing']]);
        Summaries::summarize($conversation, 'en');
        $this->assertSame('Order is missing', $summary()['oneLiner']);

        ConversationSummarizer::fake([['one_liner' => 'Order found', 'background' => '', 'memory' => 'Order found']]);
        Summaries::summarize($conversation->fresh(), 'en');
        $this->assertSame('Order found', $summary()['oneLiner']);
    }

    public function testSummariesInDifferentLanguagesAreKeptTogether()
    {
        $this->configureAi();
        $conversation = $this->receiveCustomerEmail();
        $stale = $conversation->fresh();

        ConversationSummarizer::fake([['one_liner' => 'Order is missing', 'background' => '', 'memory' => 'Order is missing']]);
        Summaries::summarize($conversation, 'en');
        ConversationSummarizer::fake([['one_liner' => 'Bestellung fehlt', 'background' => '', 'memory' => 'Bestellung fehlt']]);
        Summaries::summarize($stale, 'de');

        $saved = $conversation->fresh();
        $this->assertSame('Order is missing', Summaries::get($saved, 'en')['one_liner']);
        $this->assertSame('Bestellung fehlt', Summaries::get($saved, 'de')['one_liner']);
    }

    public function testEarlierDataIsConvertedByLanguage()
    {
        if (!class_exists('AddAiAssistantColumns')) {
            require base_path('database/migrations/2026_10_04_010101_add_ai_assistant_columns.php');
        }

        $this->assertSame(
            ['summaries' => ['en' => ['one_liner' => 'Short', 'summary' => '- Long']]],
            json_decode(\AddAiAssistantColumns::summaries('{"one_liner":"Short","summary":"- Long"}'), true)
        );
        $this->assertNull(\AddAiAssistantColumns::summaries('{"summaries":{}}'));
        $this->assertNull(\AddAiAssistantColumns::summaries(null));

        $this->assertSame(
            ['translations' => ['nl' => 'Hallo']],
            json_decode(\AddAiAssistantColumns::translations('{"translation":"Hallo"}', 'nl'), true)
        );
        $this->assertSame(
            ['language' => 'nl', 'translations' => []],
            json_decode(\AddAiAssistantColumns::translations(null, 'nl'), true)
        );
        $this->assertNull(\AddAiAssistantColumns::translations('{"translations":{}}', 'nl'));
    }

    /**
     * Providers as stored: one without an ID, or with one taken, is left out; an
     * OpenAI-compatible one gets its address (trailing slash dropped).
     */
    /**
     * The keys the host provides (HOSTING.md): set by the operator only, used until the
     * installation chooses its own; each call records whose keys it ran on.
     */
    public function testHostKeys()
    {
        $this->configureAi();
        $this->assertFalse(Settings::usesHost(), 'Without a host\'s keys: the own, as always.');
        $operator = $this->createAdmin();
        $operator->operator = true;
        $operator->save();

        $this->actingAs($this->admin)->get('/app-settings/ai')->assertOk()->assertDontSee('AI Provided by the Host')->assertDontSee('Use Your Own API Keys');
        $this->actingAs($this->admin)->get('/app-settings/ai_host')->assertNotFound();

        $this->actingAs($operator)->get('/app-settings/ai_host')->assertOk()->assertSee('Embedding Provider');
        $this->postForm($operator, '/app-settings/ai_host', ['settings' => [
            'aiassistant.host.providers'    => ['new' => ['provider' => 'openai', 'api_key' => 'hostsecret']],
            'aiassistant.host.models'       => ['summaries' => ['primary' => ['provider' => 'h1', 'model' => 'host-model']]],
            'aiassistant.host.daily_tokens' => 1000,
        ]])->assertRedirect();
        Option::$cache = [];
        $this->assertSame(['h1'], array_keys(Settings::providers(Settings::HOST)));
        $this->assertTrue(Settings::usesHost());
        $this->assertSame([['tallport-h1', 'host-model']], Settings::attempts('summaries'));
        $this->assertSame(1000, Settings::dailyTokens());
        $this->assertSame('sk-test', Settings::apiKey(Settings::OWN), 'The own keys are kept.');

        // A customer's administrator sees the choice, not the host's keys, and can't change them.
        $this->actingAs($this->admin)->get('/app-settings/ai')->assertOk()->assertSee('Use Your Own API Keys')->assertDontSee('AI Provided by the Host');
        $this->postForm($this->admin, '/app-settings/ai', ['settings' => [
            'aiassistant.host.providers' => ['h1' => ['provider' => 'openai', 'api_key' => 'mine']],
            'aiassistant.providers'      => ['p1' => ['provider' => 'openai', 'api_key' => '******']],
        ]]);
        $this->postForm($this->admin, '/app-settings/ai_host', ['settings' => [
            'aiassistant.host.providers' => ['h1' => ['provider' => 'openai', 'api_key' => 'mine']],
        ]])->assertNotFound();
        Option::$cache = [];
        $this->assertSame('hostsecret', Settings::apiKey(Settings::HOST));

        // Each call records whose keys it ran on; the host's key is redacted from errors.
        $usage = \App\Ai\Usage::record((object) ['usage' => new \Laravel\Ai\Responses\Data\TextUsage(1, 1)], \App\Ai\Usage::FEATURE_TRANSLATION, null, $this->mailbox->id);
        $this->assertTrue((bool) $usage->fresh()->host);
        $this->assertSame('Refused: [redacted]', \App\Ai\Usage::redact('Refused: hostsecret'));

        // Their own keys instead.
        $this->postForm($this->admin, '/app-settings/ai', ['settings' => [
            'aiassistant.own_keys'  => 1,
            'aiassistant.providers' => ['p1' => ['provider' => 'openai', 'api_key' => '******']],
            'aiassistant.models'    => ['summaries' => ['primary' => ['provider' => 'p1', 'model' => 'own-model']]],
            'aiassistant.daily_tokens' => 5,
        ]]);
        Option::$cache = [];
        $this->assertFalse(Settings::usesHost());
        $this->assertSame([['tallport-p1', 'own-model']], Settings::attempts('summaries'));
        $this->assertSame(5, Settings::dailyTokens());
        $usage = \App\Ai\Usage::record((object) ['usage' => new \Laravel\Ai\Responses\Data\TextUsage(1, 1)], \App\Ai\Usage::FEATURE_TRANSLATION, null, $this->mailbox->id);
        $this->assertFalse((bool) $usage->fresh()->host);

        // The operator can take the host's keys away.
        $this->postForm($operator, '/app-settings/ai_host', ['settings' => [
            'aiassistant.host.providers' => ['h1' => ['provider' => 'openai', 'api_key' => '******', 'remove' => 1]],
        ]]);
        Option::$cache = [];
        $this->assertSame([], Settings::providers(Settings::HOST));
    }

    public function testProvidersAsStored()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'P-1', 'provider' => 'custom', 'api_key' => '', 'base_url' => 'https://llm.example.org/v1/'],
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-dup'), 'base_url' => ''],
            ['id' => '', 'provider' => 'openai', 'api_key' => encrypt('sk-none'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'openai', 'api_key' => encrypt('sk-two'), 'base_url' => ''],
        ]);
        Option::$cache = [];

        $this->assertSame(['p1', 'p2'], array_keys(Settings::providers()));
        $this->assertSame('custom', Settings::providers()['p1']['provider']);

        \App\Ai\Providers::configure();
        $this->assertSame('https://llm.example.org/v1', config('ai.providers.tallport-p1.url'));
        $this->assertSame('none', config('ai.providers.tallport-p1.key'), 'No key needed.');
        $this->assertArrayNotHasKey('url', config('ai.providers.tallport-p2'), 'Its driver knows its address.');
    }

    public function testSmallThings()
    {
        // A code intl doesn't know: shown as it is.
        $this->assertSame('xx', Settings::displayName('xx'));
        $this->assertFalse(Settings::enabled('summaries', null), 'No mailbox, no features.');

        // Nothing to summarize.
        $conversation = $this->receiveCustomerEmail();
        Thread::where('conversation_id', $conversation->id)->update(['state' => Thread::STATE_DRAFT]);
        $this->assertNull(Summaries::summarize($conversation, 'en'));

        // A response without usage: nothing recorded.
        $this->assertNull(\App\Ai\Usage::record(new \stdClass(), \App\Ai\Usage::FEATURE_TRANSLATION, $conversation));
        $this->assertSame(0, \App\Ai\Usage::where('conversation_id', $conversation->id)->count());
    }
}
