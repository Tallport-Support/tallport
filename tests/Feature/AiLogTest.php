<?php

namespace Tests\Feature;

use App\Ai\Agents\LanguageRecognizer;
use App\Ai\Agents\ThreadTranslator;
use App\Ai\Usage;
use App\Conversation;
use App\Option;
use App\Retention\Retention;
use Illuminate\Support\Facades\Http;
use Tests\FeatureTestCase;

/**
 * The AI log (App\Ai\Usage, Manage » Logs » AI): every call to a model is recorded, failed ones
 * too, with unknown usage preserved; errors without keys; each model's last calls on
 * Settings » AI; old rows cleaned up. Providers are faked.
 */
class AiLogTest extends FeatureTestCase
{
    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox([$this->admin]);
        Option::$cache = [];
    }

    /**
     * A conversation from a customer's email, received before the AI is set up.
     */
    protected function conversation()
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>',
            'to'   => $this->mailbox->email,
            'body' => "Hallo,\n\nWaar blijft mijn bestelling?",
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    /**
     * Translations: gpt-x at p1 (OpenAI), and as backup claude-y at p2 (Anthropic).
     */
    protected function useModels($backup = true)
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-one-secret-0001'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-two-secret-0002'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['translations' => array_filter([
            'primary' => ['provider' => 'p1', 'model' => 'gpt-x'],
            'backup'  => $backup ? ['provider' => 'p2', 'model' => 'claude-y'] : null,
        ])]);
        Option::$cache = [];
    }

    protected function translate(Conversation $conversation)
    {
        return (new ThreadTranslator('en'))->recordFor(Usage::FEATURE_TRANSLATION, $conversation)->streamJson('Hallo');
    }

    protected function logCall(array $attributes)
    {
        return Usage::create($attributes + ['mailbox_id' => $this->mailbox->id, 'feature' => Usage::FEATURE_TRANSLATION]);
    }

    public function testReportedTokensFromFailedCallsCountAgainstTheDailyBudget()
    {
        $conversation = $this->conversation();
        $this->logCall(['conversation_id' => $conversation->id, 'status' => Usage::STATUS_FAILED, 'input_tokens' => 40, 'output_tokens' => 10]);

        $this->assertSame(50, Usage::forConversation($conversation));
        $this->assertSame(50, Usage::mailboxToday($this->mailbox->id));
    }

    public function testEveryCallIsRecordedThePrimaryFailingAndTheBackup()
    {
        $conversation = $this->conversation();
        $this->useModels();
        $calls = 0;
        ThreadTranslator::fake(function () use (&$calls) {
            if (++$calls == 1) {
                throw new \Laravel\Ai\Exceptions\ProviderConnectionException('Incorrect API key provided: sk-one-secret-0001');
            }

            return new \Laravel\Ai\Responses\TextResponse(
                json_encode(['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']),
                new \Laravel\Ai\Responses\Data\TextUsage(120, 30), new \Laravel\Ai\Responses\Data\Meta
            );
        });

        $this->translate($conversation);

        [$failed, $ok] = Usage::where('conversation_id', $conversation->id)->orderBy('id')->get()->all();
        $this->assertSame(Usage::STATUS_FAILED_THEN_BACKUP, $failed->status);
        $this->assertSame(['p1', 'openai', 'gpt-x', false, true], [$failed->provider_id, $failed->provider, $failed->model, $failed->backup, $failed->streamed]);
        $this->assertSame('Incorrect API key provided: [redacted]', $failed->error);
        $this->assertNull($failed->input_tokens);
        $this->assertNull($failed->output_tokens);
        $this->assertNotNull($failed->duration_ms);

        $this->assertSame(Usage::STATUS_OK, $ok->status);
        $this->assertSame(['p2', 'anthropic', 'claude-y', true, $this->mailbox->id, $conversation->customer_id], [$ok->provider_id, $ok->provider, $ok->model, $ok->backup, $ok->mailbox_id, $ok->customer_id]);
        $this->assertSame([120, 30, null], [$ok->input_tokens, $ok->output_tokens, $ok->error]);
        $this->assertFalse($ok->fast, 'Claude takes no fast options.');
        $this->assertSame(150, Usage::forConversation($conversation));

        // No backup: the failure is the last word.
        $this->useModels(false);
        ThreadTranslator::fake(function () {
            throw new \RuntimeException('Provider down');
        });
        try {
            $this->translate($conversation);
            $this->fail('The failure shows.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Provider down', $e->getMessage());
        }
        $last = Usage::orderBy('id', 'desc')->first();
        $this->assertSame([Usage::STATUS_FAILED, 'gpt-x', 'Provider down'], [$last->status, $last->model, $last->error]);
        $this->assertSame(150, Usage::forConversation($conversation));
    }

    /**
     * A model refusing the fast options: that call is recorded, then the one without them.
     */
    public function testAModelRefusingTheFastOptionsIsRecorded()
    {
        Option::set('aiassistant.providers', [['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-test-key-123'), 'base_url' => '']]);
        Option::set('aiassistant.models', ['language' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-5-mini']]]);
        Option::$cache = [];
        $answer = Http::response([
            'id' => 'resp_1', 'model' => 'gpt-5-mini', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['language' => 'de'])]]]],
            'usage'  => ['input_tokens' => 10, 'output_tokens' => 2],
        ]);
        Http::fake(['https://api.openai.com/v1/responses' => Http::sequence()
            ->push(['error' => ['message' => "Unsupported value: 'minimal'", 'type' => 'invalid_request_error', 'param' => 'reasoning.effort']], 400)
            ->pushResponse($answer)])->preventStrayRequests();

        (new LanguageRecognizer(['de', 'nl']))->recordFor(Usage::FEATURE_LANGUAGE, null, $this->mailbox->id)->prompt('Hallo');

        [$refused, $ok] = Usage::orderBy('id')->get()->all();
        $this->assertSame([Usage::STATUS_FAST_REFUSED, true, false, Usage::FEATURE_LANGUAGE, $this->mailbox->id], [$refused->status, $refused->fast, $refused->streamed, $refused->feature, $refused->mailbox_id]);
        $this->assertStringContainsString('Unsupported value', $refused->error);
        $this->assertSame([Usage::STATUS_OK, false, 12], [$ok->status, $ok->fast, $ok->input_tokens + $ok->output_tokens]);
    }

    /**
     * The log tells less reasoning (the fast options) and fast mode (the faster tier) apart, and
     * their refusals.
     */
    public function testLogShowsLessReasoningAndFastMode()
    {
        $this->logCall(['provider' => 'openai', 'model' => 'gpt-reasoning', 'fast' => true]);
        $this->logCall(['provider' => 'openai', 'model' => 'gpt-tier', 'fast_tier' => true, 'status' => Usage::STATUS_FAST_TIER_REFUSED, 'error' => 'service_tier']);
        $this->logCall(['provider' => 'openai', 'model' => 'gpt-plain', 'status' => Usage::STATUS_FAST_REFUSED]);

        $this->logPage($this->actingAs($this->admin)->get(route('logs.ai')))
            ->assertSeeInOrder(['gpt-plain', 'Less Reasoning Refused', 'gpt-tier', '"text":"Fast","badge":"neutral","outline":true', 'Fast Mode Refused', 'gpt-reasoning', '"text":"Less Reasoning","badge"', 'Succeeded'], false);
        $this->assertSame(['Fast Mode Refused', 'warning'], Usage::where('model', 'gpt-tier')->first()->statusName());
        $this->assertNull(Usage::modelStatus('translations', null, 'gpt-plain'), 'Refusals are not the model\'s last call.');
    }

    /**
     * Failed calls without reported tokens translated no messages. A standalone log row
     * cannot claim unreported tokens; provider attempts reserve them before calling.
     */
    public function testFailedCallsDontCountTowardsBudgetsAndCaps()
    {
        $conversation = $this->conversation();
        $this->logCall(['conversation_id' => $conversation->id, 'customer_id' => $conversation->customer_id, 'input_tokens' => 900, 'output_tokens' => 100, 'items' => 2]);
        $this->logCall(['conversation_id' => $conversation->id, 'customer_id' => $conversation->customer_id, 'items' => 5, 'status' => Usage::STATUS_FAILED, 'error' => 'Down']);
        $this->logCall(['conversation_id' => $conversation->id, 'customer_id' => $conversation->customer_id, 'items' => 5, 'status' => Usage::STATUS_FAST_REFUSED]);

        $this->assertSame(2, Usage::customerTranslationsLastHour($conversation->customer_id));
        $this->assertSame(1000, Usage::mailboxToday($this->mailbox->id));
        $this->assertSame(1000, Usage::forConversation($conversation));

        Option::set('aiassistant.daily_tokens', 1000);
        Option::$cache = [];
        $this->assertFalse(\App\Ai\Settings::withinBudget($this->mailbox));
    }

    public function testAnActiveCallClaimsTheLastMailboxTokens()
    {
        Option::set('aiassistant.daily_tokens', 10);

        [$reservation, $limit] = Usage::reserve($this->mailbox->id, null, 0, 10);
        $this->assertNull($limit);
        $this->assertSame(10, Usage::mailboxToday($this->mailbox->id));
        $this->assertFalse(\App\Ai\Settings::withinBudget($this->mailbox));
        $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id, null, 0, 10));

        Usage::releaseReservation($reservation);
        $this->assertSame(0, Usage::mailboxToday($this->mailbox->id));
        $this->assertTrue(\App\Ai\Settings::withinBudget($this->mailbox));
    }

    public function testAnActiveTranslationClaimsTheCustomersHourlyAllowance()
    {
        $conversation = $this->conversation();
        Option::set('aiassistant.translations_per_customer_hour', 2);

        [$reservation, $limit] = Usage::reserve($this->mailbox->id, $conversation->customer_id, 2);
        $this->assertNull($limit);
        $this->assertSame(2, Usage::customerTranslationsLastHour($conversation->customer_id));
        $this->assertSame([null, 'customer'], Usage::reserve($this->mailbox->id, $conversation->customer_id, 1));

        Usage::releaseReservation($reservation);
        $this->assertSame(0, Usage::customerTranslationsLastHour($conversation->customer_id));
    }

    public function testAgentClaimsBudgetAndCustomerAllowanceBeforeCallingProvider()
    {
        $conversation = $this->conversation();
        $this->useModels(false);
        Option::set('aiassistant.daily_tokens', 20);
        Option::set('aiassistant.translations_per_customer_hour', 1);
        ThreadTranslator::fake(function () use ($conversation) {
            $this->assertSame(20, Usage::mailboxToday($this->mailbox->id));
            $this->assertSame(1, Usage::customerTranslationsLastHour($conversation->customer_id));
            $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id));

            return new \Laravel\Ai\Responses\TextResponse(
                json_encode(['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']),
                new \Laravel\Ai\Responses\Data\TextUsage(4, 1), new \Laravel\Ai\Responses\Data\Meta
            );
        });

        $this->translate($conversation);

        $this->assertSame(5, Usage::mailboxToday($this->mailbox->id));
        $this->assertSame(1, Usage::customerTranslationsLastHour($conversation->customer_id));
        $this->assertSame(0, \DB::table('aiassistant_reservations')->count());
    }

    public function testFailedCallWithUnknownUsageKeepsItsBudgetClaim()
    {
        $conversation = $this->conversation();
        $this->useModels(false);
        Option::set('aiassistant.daily_tokens', 20);
        ThreadTranslator::fake(function () {
            throw new \RuntimeException('No usage reported');
        });

        try {
            $this->translate($conversation);
            $this->fail('The provider failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No usage reported', $e->getMessage());
        }

        $this->assertSame(20, Usage::mailboxToday($this->mailbox->id));
        $this->assertNull(Usage::where('conversation_id', $conversation->id)->first()->input_tokens);
        $this->assertSame(1, \DB::table('aiassistant_reservations')->count());
        $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id));

        $this->travel(1)->days();
        $this->assertSame(0, Usage::mailboxToday($this->mailbox->id));
        $this->assertNotNull(Usage::reserve($this->mailbox->id)[0]);
    }

    public function testAnUnknownPrimaryAttemptKeepsItsClaimAfterReportedBackupUsage()
    {
        $conversation = $this->conversation();
        $this->useModels();
        Option::set('aiassistant.daily_tokens', 20);
        $calls = 0;
        ThreadTranslator::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new \Laravel\Ai\Exceptions\ProviderConnectionException('Primary unavailable');
            }

            return new \Laravel\Ai\Responses\TextResponse(
                json_encode(['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']),
                new \Laravel\Ai\Responses\Data\TextUsage(4, 1), new \Laravel\Ai\Responses\Data\Meta
            );
        });

        $this->translate($conversation);

        $this->assertSame(2, $calls);
        $this->assertSame(25, Usage::mailboxToday($this->mailbox->id));
        $this->assertSame(5, Usage::forConversation($conversation));
        $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id));
        $this->assertSame(1, \DB::table('aiassistant_reservations')->count());
    }

    public function testSystemStatusShowsHeldClaimsAndReportedFailedTokens()
    {
        Option::set('aiassistant.daily_tokens', 20);
        $this->logCall(['status' => Usage::STATUS_FAILED, 'input_tokens' => 5, 'output_tokens' => 0]);
        [$reservation, $limit] = Usage::reserve($this->mailbox->id, null, 0, 15);
        $this->assertNull($limit);

        $problems = collect(\App\Http\Controllers\SystemController::problems(\App\Http\Controllers\SystemController::statusData()))->keyBy(0);
        $this->assertFalse($problems->has('ai_budget'), 'An active call may release its claim.');

        $this->travel(5)->minutes();
        $problems = collect(\App\Http\Controllers\SystemController::problems(\App\Http\Controllers\SystemController::statusData()))->keyBy(0);
        $this->assertSame($this->mailbox->name, $problems['ai_budget'][3]);

        Usage::releaseReservation($reservation);
        $this->logCall(['status' => Usage::STATUS_FAILED, 'input_tokens' => 15, 'output_tokens' => 0]);
        $problems = collect(\App\Http\Controllers\SystemController::problems(\App\Http\Controllers\SystemController::statusData()))->keyBy(0);
        $this->assertSame($this->mailbox->name, $problems['ai_budget'][3]);
    }

    public function testReservationRejectsAnEstimateLargerThanRemainingBudget()
    {
        Option::set('aiassistant.daily_tokens', 10);
        $this->logCall(['input_tokens' => 7, 'output_tokens' => 0, 'status' => Usage::STATUS_OK]);

        $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id, null, 0, 4));
        $this->assertSame(0, \DB::table('aiassistant_reservations')->count());
    }

    /**
     * Errors are kept without API keys or Authorization headers, and not too long; model names stay.
     */
    public function testKeysAreRedacted()
    {
        $this->useModels();
        Option::set('aiassistant.documentation.embedding_api_key', encrypt('emb-secret-key-42'));
        Option::set('aiassistant.customer_context_secret_key', [$this->mailbox->id => encrypt('s3cret')]);
        Option::$cache = [];

        $this->assertSame('Key [redacted] and [redacted] refused', Usage::redact('Key sk-two-secret-0002 and emb-secret-key-42 refused'));
        $this->assertSame('Context [redacted] refused', Usage::redact('Context s3cret refused'));
        $this->assertSame('Authorization: Bearer [redacted] sent', Usage::redact('Authorization: Bearer abc.def-123 sent'));
        $this->assertSame('{"api_key": "[redacted]", "x-api-key":"[redacted]"} ?key=[redacted]&model=gpt-4.1-nano', Usage::redact('{"api_key": "plain", "x-api-key":"zzz"} ?key=AIzaSyA1b2c3&model=gpt-4.1-nano'));
        $this->assertSame('Incorrect API key provided: [redacted]. Model claude-sonnet-4-5-20250929 at [redacted]', Usage::redact('Incorrect API key provided: sk-proj-Ab12******************xY9z. Model claude-sonnet-4-5-20250929 at xai-0123456789abcdefABCDEF'));
        $this->assertSame('token [redacted] end', Usage::redact('token a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8 end'));
        $this->assertSame(Usage::ERROR_LENGTH, mb_strlen(Usage::redact(str_repeat('é ', 800))));
    }

    /**
     * Manage » Logs » AI: admins only, newest first, filtered by feature, outcome and model.
     */
    public function testLogPage()
    {
        $conversation = $this->conversation();
        $this->logCall(['feature' => Usage::FEATURE_SUMMARY, 'conversation_id' => $conversation->id, 'provider' => 'openai', 'model' => 'gpt-x', 'duration_ms' => 1234, 'input_tokens' => 1200, 'output_tokens' => 34]);
        $this->logCall(['provider' => 'anthropic', 'model' => 'claude-y', 'backup' => true, 'status' => Usage::STATUS_FAILED_THEN_BACKUP, 'error' => 'Overloaded '.str_repeat('detail ', 30).'END']);

        $this->actingAs($this->createUser())->get(route('logs.ai'))->assertStatus(403);
        $page = $this->actingAs($this->admin)->get(route('logs.ai'))->assertSee('<title>Logs - AI', false);
        $this->logPage($page)
            ->assertSeeInOrder(['Translations', 'claude-y', 'Backup', 'Failed, Backup Tried', 'Summaries', 'OpenAI', 'gpt-x', '1.2 s', '1,200 / 34', 'Succeeded'])
            ->assertSee(route('conversations.view', ['id' => $conversation->id]), false)
            ->assertSee('END');
        // Details for a call that failed: its whole error.
        $entries = $this->logAnswer($page)['entries'];
        $this->assertSame(['Date', 'Model', 'Status', 'Error'], array_column($entries[0]['details'], 0));
        $this->assertNull($entries[1]['details']);

        $this->logPage($this->get(route('logs.ai', ['outcome' => 'errors'])))->assertSee('claude-y')->assertDontSee('1,200 / 34');
        $this->logPage($this->get(route('logs.ai', ['feature' => Usage::FEATURE_SUMMARY])))->assertSee('1,200 / 34')->assertDontSee('Overloaded');
        $this->logPage($this->get(route('logs.ai', ['model' => 'claude-y'])))->assertSee('Overloaded')->assertDontSee('1,200 / 34');
        $this->assertSame([], $this->logAnswer($this->get(route('logs.ai', ['model' => 'none'])))['entries']);

        // Among the logs (Log/get), with its own address (js/app/logs.js).
        $this->assertContains(\App\ActivityLog::NAME_AI, array_column($this->logApi($this->admin, 'Log/get', [])['list'], 'id'));
        $this->assertSame(route('logs.ai'), str_replace(':name', \App\ActivityLog::NAME_AI, \App\Misc\BrowserApp::config($this->admin)['urls']['log']));
    }

    /**
     * Settings » AI: under each model, how its last calls went, linked to its log.
     */
    public function testSettingsShowEachModelsLastCalls()
    {
        $this->useModels();
        $this->logCall(['provider_id' => 'p1', 'model' => 'gpt-x', 'duration_ms' => 1200, 'created_at' => now()->subMinutes(2)]);
        // Another feature's call of the same model doesn't count for translations.
        $this->logCall(['feature' => Usage::FEATURE_SUMMARY, 'provider_id' => 'p2', 'model' => 'claude-y', 'status' => Usage::STATUS_FAILED, 'error' => 'Elsewhere']);
        $this->logCall(['feature' => Usage::FEATURE_REPLY_TRANSLATION, 'provider_id' => 'p2', 'model' => 'claude-y', 'duration_ms' => 400, 'created_at' => now()->subHours(3)]);
        $this->logCall(['provider_id' => 'p2', 'model' => 'claude-y', 'status' => Usage::STATUS_FAILED_THEN_BACKUP, 'error' => 'Out of credit', 'created_at' => now()->subMinutes(30)]);
        $this->logCall(['provider_id' => 'p2', 'model' => 'claude-y', 'status' => Usage::STATUS_FAILED, 'error' => 'Your credit balance is too low', 'created_at' => now()->subMinutes(5)]);

        $status = $this->aiSettings($this->admin)['modelStatus']['translations'];
        $this->assertSame(['text' => 'Last call 2 minutes ago · 1.2 s', 'failing' => false, 'url' => route('logs.ai', ['model' => 'gpt-x'])], $status['primary']);
        $this->assertSame([
            'text' => '2 failures in the last hour · Your credit balance is too low', 'failing' => true, 'url' => route('logs.ai', ['model' => 'claude-y', 'outcome' => 'errors']),
        ], $status['backup']);

        Usage::where('model', 'claude-y')->where('status', '!=', Usage::STATUS_OK)->update(['created_at' => now()->subHours(2)]);
        $this->assertSame('Last call failed 2 hours ago · Your credit balance is too low', Usage::modelStatus('translations', 'p2', 'claude-y')['text']);
        $this->assertNull(Usage::modelStatus('drafts', 'p1', 'gpt-x'), 'Not called yet.');
    }

    /**
     * After 90 days the log forgets failed calls and calls no conversation shows; a conversation's
     * own calls stay for its token count.
     */
    public function testOldRowsAreCleanedUp()
    {
        $conversation = $this->conversation();
        $old = now()->subDays(Usage::LOG_DAYS + 1);
        $kept = [
            $this->logCall(['conversation_id' => $conversation->id, 'input_tokens' => 50, 'created_at' => $old]),
            $this->logCall(['status' => Usage::STATUS_FAILED, 'created_at' => now()->subDays(10)]),
            $this->logCall(['feature' => Usage::FEATURE_LANGUAGE, 'created_at' => now()]),
        ];
        $this->logCall(['conversation_id' => $conversation->id, 'status' => Usage::STATUS_FAILED, 'created_at' => $old]);
        $this->logCall(['feature' => Usage::FEATURE_LANGUAGE, 'created_at' => $old]);
        $this->logCall(['conversation_id' => $conversation->id + 1000, 'input_tokens' => 50, 'created_at' => $old]);

        $this->assertSame(3, Retention::cleanLogs(true)['ai_log']);
        $this->assertSame(3, Retention::run()['logs']['ai_log']);
        $this->assertEqualsCanonicalizing(collect($kept)->pluck('id')->all(), Usage::pluck('id')->all());
        $this->assertSame(50, Usage::forConversation($conversation));
    }
}
