<?php

namespace Tests\Feature;

use App\Ai\Agents\ReplyDrafter;
use App\Ai\CustomerContext;
use App\Ai\Document;
use App\Ai\Documents;
use App\Ai\DraftJob;
use App\Attachment;
use App\Conversation;
use App\Option;
use App\Thread;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Files\Base64Image;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * AI Assistant reply drafts (AI faked): who can draft, what the draft is
 * made from, the daily limit, customer context and keeping the translation.
 */
class AiDraftsTest extends FeatureTestCase
{
    use ComposesReplies;

    protected $agent;
    protected $mailbox;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        Option::$cache = [];

        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>',
            'to'   => $this->mailbox->email,
            'body' => "Hallo,\n\nMijn Android app start niet.",
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();

        // Configured after receiving, so no summary or translation is made.
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries', 'translations']]);
        ReplyDrafter::fake([$this->draft()]);
        Embeddings::fake(function ($prompt) {
            return array_map(function ($text) {
                return [str_contains(strtolower($text), 'android') ? 1.0 : 0.0, 0.1];
            }, $prompt->inputs);
        });
    }

    protected function draft(array $values = [])
    {
        return array_merge([
            // The AI's own preparation: not part of the draft shown.
            'question'           => 'Why does the Android app not start?',
            'answer'             => 'Restarting and updating the app fixes it.',
            'draft'              => "Hallo Casey,\n\n- Herstart de app\n- **Update** Android",
            'translation'        => "Hello Casey,\n\n- Restart the app\n- Update Android",
            'language'           => 'nl',
            'confidence'         => 'medium',
            'documentation_urls' => ['https://docs.example.org/android', 'javascript:alert(1)'],
            'staff_notes'        => ['Check the app version.'],
        ], $values);
    }

    protected function getConversationPage($user)
    {
        $response = $this->actingAs($user)->get('/conversation/'.$this->conversation->id);
        for ($i = 0; $i < 3 && $response->isRedirect(); $i++) {
            $response = $this->actingAs($user)->get($response->headers->get('Location'));
        }

        return $response;
    }

    protected function requestDraft($user)
    {
        \Session::start();

        return $this->actingAs($user)->postJson('/ai-assistant/conversations/'.$this->conversation->id.'/draft-reply', ['_token' => csrf_token()]);
    }

    /**
     * A draft written into the browser: its server-sent events (the draft so far, then the
     * draft and its details or the error).
     */
    /**
     * The draft's events; its steps (the step events, in order) in $steps.
     */
    protected function draftEvents($user, &$steps = [])
    {
        $response = $this->requestDraft($user)->assertStatus(200)->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $events = array_map(function ($event) {
            $this->assertStringStartsWith('data: ', $event);

            return json_decode(substr($event, 6), true);
        }, array_values(array_filter(explode("\n\n", $response->streamedContent()), fn ($event) => $event !== '' && !str_starts_with($event, ':'))));
        $steps = array_column(array_filter($events, fn ($event) => isset($event['step'])), 'step');

        return array_values(array_filter($events, fn ($event) => !isset($event['step'])));
    }

    /**
     * The customer context's test for the mailbox (MailboxAi/testContext) as the user: its answer, or ['error' => its type].
     */
    protected function contextTest($user, array $arguments)
    {
        return $this->mailboxApi($user, 'MailboxAi/testContext', ['mailboxId' => (string) $this->mailbox->id] + $arguments);
    }

    public function testButtonOnlyWhereDraftingIsAllowed()
    {
        // In the toolbar (public/js/app/toolbar.js) when Details/get allows it, and in the composer
        // (public/js/app/composer.js) when Composer/get does.
        $allowed = fn () => $this->composerFor($this->conversation)['aiDrafts'];
        $in_toolbar = fn () => $this->paneData($this->getConversationPage($this->agent))['details']['aiDrafts'];
        $this->assertTrue($in_toolbar());
        $this->assertTrue($allowed());

        Option::set('aiassistant.drafts_per_day', 0);
        $this->assertFalse($in_toolbar());
        $this->assertFalse($allowed());

        Option::set('aiassistant.drafts_per_day', 5);
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['drafts']]);
        $this->assertFalse($in_toolbar());
        $this->assertFalse($allowed());
        $this->requestDraft($this->agent)->assertStatus(403);
    }

    /**
     * In a chat, Draft with AI is in the chat field too and writes into it; the card, in the
     * composer above the field, keeps only the draft's details (public/js/app/composer.js). With
     * chat translation the agent's version goes in, as it's translated on sending.
     */
    public function testInAChatTheDraftGoesIntoTheField()
    {
        $composer = fn () => $this->composerFor($this->conversation->fresh());
        $this->assertSame([false, true, null], [$composer()['chat'], $composer()['aiDrafts'], $composer()['translation']]);

        $this->conversation->channel = \App\Telegram\Telegram::CHANNEL;
        $this->conversation->save();
        $this->assertSame([true, true], [$composer()['chat'], $composer()['aiDrafts']]);

        Option::set('aiassistant.mailbox_chat_translation', [$this->mailbox->id => true]);
        \App\Ai\ChatTranslation::setCustomerLanguage($this->conversation->customer, 'zh-Hans', true);
        $this->assertTrue($composer()['translation']['needed']);
    }

    public function testUserWithoutAccessCannotDraft()
    {
        $this->requestDraft($this->createUser())->assertStatus(403);
        ReplyDrafter::assertNeverPrompted();
    }

    /**
     * The draft is written into the browser as the AI writes it, then its translation and details.
     */
    public function testDraftIsWrittenAsItIsMade()
    {
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $this->conversation->id,
            'body' => '<p>Secret internal note</p>', 'is_note' => 1,
        ]);

        $this->freezeTime();
        $events = $this->draftEvents($this->agent, $steps);
        // Each step shown as it starts.
        $this->assertSame(['documentation', 'thinking'], $steps);
        // Reasoning models get time to think.
        $this->assertSame(\App\Ai\Drafts::TIMEOUT, (new ReplyDrafter('en'))->timeout());
        $this->assertGreaterThan(120, \App\Ai\Drafts::TIMEOUT);

        ReplyDrafter::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'Mijn Android app start niet.')
                && str_contains($prompt->prompt, 'Secret internal note')
                && str_contains($prompt->prompt, 'internal_note')
                && $prompt->agent->language == 'en';
        });
        // The draft so far (its start; the rest comes within 0.1 s, so it's held back).
        $this->assertSame(['draft' => 'Hallo'], $events[0]);
        $this->assertCount(2, $events);
        $this->assertEquals([
            'status'               => 'success',
            'draft_status'         => DraftJob::STATUS_COMPLETED,
            'draft'                => "Hallo Casey,\n\n- Herstart de app\n- **Update** Android",
            'translation'          => "Hello Casey,\n\n- Restart the app\n- Update Android",
            'translation_language' => 'en',
            'language'             => 'nl',
            'confidence'           => 'medium',
            'documentation_urls'   => ['https://docs.example.org/android'],
            'staff_notes'          => ['Check the app version.'],
            'documentation_status' => 'no_matches',
        ], array_diff_key($events[1], array_flip(['retrieved_documents', 'customer_context_status'])));
        // Kept, for the drafts per day.
        $draft_job = DraftJob::where('user_id', $this->agent->id)->first();
        $this->assertSame(DraftJob::STATUS_COMPLETED, $draft_job->status);
        $this->assertSame('medium', $draft_job->result['confidence']);
        $this->assertDatabaseHas('aiassistant_usage', ['conversation_id' => $this->conversation->id, 'feature' => 'draft']);
    }

    /**
     * Its translation is written too, after the draft (a chat translated on sending shows it in the field).
     */
    public function testTranslationIsWrittenAsItIsMade()
    {
        // Each moment a second later: every piece is passed on.
        $clock = now();
        \Illuminate\Support\Carbon::setTestNow(function () use (&$clock) {
            return $clock = $clock->copy()->addSecond();
        });
        $events = $this->draftEvents($this->agent);
        \Illuminate\Support\Carbon::setTestNow();

        $partial = array_slice($events, 0, -1);
        $translated = array_values(array_filter($partial, fn ($event) => isset($event['translation'])));
        $this->assertNotEmpty($translated);
        $this->assertArrayNotHasKey('translation', $partial[0]);
        foreach ($translated as $event) {
            $this->assertSame("Hallo Casey,\n\n- Herstart de app\n- **Update** Android", $event['draft']);
            $this->assertStringStartsWith($event['translation'], "Hello Casey,\n\n- Restart the app\n- Update Android");
        }
        $this->assertSame('success', end($events)['status']);
    }

    public function testAnInProgressDraftCannotRestoreDataAfterConversationDeletion()
    {
        ReplyDrafter::fake(function () {
            $this->conversation->deleteForever();

            return $this->draft(['draft' => 'Private reply']);
        });

        $events = $this->draftEvents($this->agent);
        $this->assertSame('Private reply', end($events)['draft']);

        $draft_job = DraftJob::where('user_id', $this->agent->id)->first();
        $this->assertSame(1, DraftJob::countToday($this->agent));
        $this->assertSame(DraftJob::STATUS_DELETED, $draft_job->status);
        $this->assertNull($draft_job->conversation_id);
        $this->assertNull($draft_job->result);
        $this->assertNull($draft_job->error_message);
        $this->assertNull($draft_job->error_detail);
    }

    public function testDraftCreatedJustAfterConversationDeletionKeepsOnlyTheQuotaCount()
    {
        DraftJob::creating(function () {
            $this->conversation->deleteForever();
        });
        try {
            $events = $this->draftEvents($this->agent);
        } finally {
            DraftJob::flushEventListeners();
        }

        $this->assertSame('success', end($events)['status']);
        $draft_job = DraftJob::where('user_id', $this->agent->id)->first();
        $this->assertSame(1, DraftJob::countToday($this->agent));
        $this->assertSame(DraftJob::STATUS_DELETED, $draft_job->status);
        $this->assertNull($draft_job->conversation_id);
        $this->assertNull($draft_job->result);
        $this->assertNull($draft_job->error_message);
        $this->assertNull($draft_job->error_detail);
    }

    /**
     * An answer that isn't the JSON asked for: the backup model writes the draft (shown again from the start).
     */
    public function testDraftFromTheBackupWhenThePrimaryFails()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-test'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-ant'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['drafts' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-5-mini'], 'backup' => ['provider' => 'p2', 'model' => 'claude-haiku-4-5']]]);
        Option::$cache = [];
        ReplyDrafter::fake(fn ($prompt, $attachments, $provider, $model) => $model == 'gpt-5-mini' ? 'Sorry, here is your draft: Hallo' : $this->draft(['draft' => 'Hallo van de backup']));

        $events = $this->draftEvents($this->agent);

        $this->assertSame('Hallo van de backup', end($events)['draft']);
        ReplyDrafter::assertPromptedTimes(2);
    }

    /**
     * Pictures the customer sent are shown to the drafter, listed in the prompt with their
     * message: the newest four, as JPEGs of at most 1568 pixels; not icons, other files or staff's.
     */
    public function testDraftSeesTheCustomersPictures()
    {
        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $files = ['old.png' => [400, 300], 'error.png' => [1200, 800], 'icon.png' => [40, 40], 'photo.jpg' => [3136, 2000], 'manual.pdf' => null, 'settings.png' => [800, 1600], 'crash.png' => [500, 900]];
        foreach ($files as $name => $size) {
            $type = str_ends_with($name, '.jpg') ? 'jpeg' : 'png';
            Attachment::create($name, $size ? 'image/'.$type : 'application/pdf', null, $size ? $this->picture($size[0], $size[1], $type) : '%PDF-1.4', null, false, $thread->id);
        }
        $reply = Thread::create($this->conversation, Thread::TYPE_MESSAGE, 'See the picture.', ['source_via' => Thread::PERSON_USER, 'source_type' => Thread::SOURCE_TYPE_WEB, 'created_by_user_id' => $this->agent->id]);
        Attachment::create('staff.png', 'image/png', null, $this->picture(600, 400), null, false, $reply->id);
        $seen = null;
        ReplyDrafter::fake(function ($prompt, $attachments) use (&$seen) {
            $seen = [$prompt, collect($attachments)->all()];

            return $this->draft();
        });

        $this->draftEvents($this->agent);

        [$prompt, $attachments] = $seen;
        $this->assertSame(1, preg_match('#<images>\n(.*?)\n</images>#s', $prompt, $match));
        $this->assertSame([
            ['image' => 1, 'message_id' => $thread->id, 'file_name' => 'error.png'],
            ['image' => 2, 'message_id' => $thread->id, 'file_name' => 'photo.jpg'],
            ['image' => 3, 'message_id' => $thread->id, 'file_name' => 'settings.png'],
            ['image' => 4, 'message_id' => $thread->id, 'file_name' => 'crash.png'],
        ], json_decode($match[1], true));
        $this->assertContainsOnlyInstancesOf(Base64Image::class, $attachments);
        $this->assertSame(['image/jpeg'], array_unique(array_map(fn ($file) => $file->mimeType(), $attachments)));
        $this->assertSame([[1200, 800], [1568, 1000], [784, 1568], [500, 900]], array_map(fn ($file) => array_slice(getimagesizefromstring($file->content()), 0, 2), $attachments));
    }

    /**
     * A picture made with GD.
     */
    protected function picture($width, $height, $type = 'png')
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height - 1, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        $type == 'png' ? imagepng($image) : imagejpeg($image, null, 90);

        return ob_get_clean();
    }

    public function testInvalidCompletedDraftsUseTheBackupModel()
    {
        Option::set('aiassistant.providers', [
            ['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt('sk-test'), 'base_url' => ''],
            ['id' => 'p2', 'provider' => 'anthropic', 'api_key' => encrypt('sk-ant'), 'base_url' => ''],
        ]);
        Option::set('aiassistant.models', ['drafts' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-5-mini'], 'backup' => ['provider' => 'p2', 'model' => 'claude-haiku-4-5']]]);
        Option::$cache = [];
        $valid = $this->draft();
        $invalid = [
            $this->draft(['documentation_urls' => [42]]),
            $this->draft(['confidence' => 'certain']),
            $this->draft(['staff_notes' => 'Check the app version.']),
            $this->draft(['draft' => '  ']),
            $this->draft(['language' => '']),
        ];

        foreach ($invalid as $bad_answer) {
            $calls = 0;
            ReplyDrafter::fake(function () use (&$calls, $bad_answer, $valid) {
                return ++$calls == 1 ? $bad_answer : $valid;
            });

            [$answer] = (new ReplyDrafter('en'))->streamJson('Draft a reply');

            $this->assertSame($valid, $answer);
            $this->assertSame(2, $calls);
        }
    }

    public function testUnsupportedAnswerReturnsOnlyStaffNotesWithoutInventingAReply()
    {
        ReplyDrafter::fake([$this->draft([
            'draft' => '', 'translation' => '', 'confidence' => 'low', 'documentation_urls' => [],
            'staff_notes' => ['The supplied documentation does not explain this setting. Check the product documentation before replying.'],
        ])]);

        $events = $this->draftEvents($this->agent);

        $this->assertCount(1, $events);
        $this->assertSame('', $events[0]['draft']);
        $this->assertSame('', $events[0]['translation']);
        $this->assertSame('low', $events[0]['confidence']);
        $this->assertSame(['The supplied documentation does not explain this setting. Check the product documentation before replying.'], $events[0]['staff_notes']);
        ReplyDrafter::assertPromptedTimes(1);
    }

    public function testAiJobsHaveTheirOwnQueues()
    {
        \Queue::fake();
        Option::set('aiassistant.mailbox_features_off', []);

        \App\Jobs\AiSummarizeConversation::request($this->conversation, 'en');
        \Queue::assertPushedOn('ai', \App\Jobs\AiSummarizeConversation::class);
        \App\Jobs\AiTranslateThread::request($this->conversation->threads()->first(), 'de');
        \Queue::assertPushedOn('ai', \App\Jobs\AiTranslateThread::class);
        \App\Jobs\AiIndexDocument::dispatch(1);
        \Queue::assertPushedOn('ai', \App\Jobs\AiIndexDocument::class);
    }

    public function testDailyLimit()
    {
        $this->agent->ai_drafts_per_day = 1;
        $this->agent->save();

        $this->draftEvents($this->agent);
        $this->requestDraft($this->agent)->assertStatus(429)->assertJson(['msg' => 'You have made the most drafts allowed for today.']);
        ReplyDrafter::assertPromptedTimes(1);
    }

    public function testRunningDraftClaimsTheLastDailyAllowance()
    {
        $this->agent->ai_drafts_per_day = 1;
        $this->agent->save();

        $first = DraftJob::reserve($this->agent, $this->conversation);

        $this->assertSame(DraftJob::STATUS_RUNNING, $first->status);
        $this->assertNull(DraftJob::reserve($this->agent, $this->conversation));
        $this->requestDraft($this->agent)->assertStatus(429);
        $this->assertSame(1, DraftJob::countToday($this->agent));
        ReplyDrafter::assertNeverPrompted();
    }

    public function testInterruptedDraftIsMarkedFailedWithoutChangingRecentWork()
    {
        $old = DraftJob::reserve($this->agent, $this->conversation);
        \DB::table('aiassistant_draft_jobs')->where('id', $old->id)->update(['started_at' => now()->subMinutes(10)]);
        $recent = DraftJob::reserve($this->agent, $this->conversation);

        $this->assertSame(1, DraftJob::failAbandoned(now()->subMinutes(5)));
        $this->assertSame(DraftJob::STATUS_FAILED, $old->fresh()->status);
        $this->assertSame('interrupted', $old->fresh()->error_type);
        $this->assertMatchesRegularExpression('/^ID: [A-F0-9]{12}$/', $old->fresh()->error_detail);
        $this->assertSame(DraftJob::STATUS_RUNNING, $recent->fresh()->status);
        $this->assertSame(0, DraftJob::failAbandoned(now()->subMinutes(5)));
    }

    public function testAnInterruptedDraftCannotBeCompletedByALateStream()
    {
        ReplyDrafter::fake(function () {
            \DB::table('aiassistant_draft_jobs')->where('user_id', $this->agent->id)->update(['started_at' => now()->subMinutes(10)]);
            DraftJob::failAbandoned(now()->subMinutes(5));

            return $this->draft();
        });

        $events = $this->draftEvents($this->agent);

        $this->assertSame('error', end($events)['status']);
        $this->assertSame(DraftJob::STATUS_FAILED, DraftJob::where('user_id', $this->agent->id)->value('status'));
    }

    public function testFailedDraftIsReported()
    {
        $key = 'sk-secret-provider-key-0001';
        Option::set('aiassistant.providers', [['id' => 'p1', 'provider' => 'openai', 'api_key' => encrypt($key), 'base_url' => '']]);
        Option::set('aiassistant.models', ['drafts' => ['primary' => ['provider' => 'p1', 'model' => 'gpt-x']]]);
        Option::$cache = [];
        \Log::spy();
        ReplyDrafter::fake(function () use ($key) {
            throw new \RuntimeException('Provider down: '.$key.' Authorization: Bearer opaque-token-123');
        });

        [$error] = $this->draftEvents($this->agent);
        $this->assertSame(['status' => 'error', 'draft_status' => DraftJob::STATUS_FAILED, 'msg' => 'Could not draft a reply.'], array_diff_key($error, ['detail' => true]));
        $this->assertMatchesRegularExpression('/^ID: [A-F0-9]{12}$/', $error['detail']);
        $draft_job = DraftJob::where('user_id', $this->agent->id)->first();
        $this->assertSame(DraftJob::STATUS_FAILED, $draft_job->status);
        $this->assertSame($error['detail'], $draft_job->error_detail);
        $this->assertStringNotContainsString($key, json_encode($error).json_encode($draft_job->toArray()));
        $this->assertStringNotContainsString('opaque-token-123', json_encode($error).json_encode($draft_job->toArray()));
        $this->assertStringNotContainsString($key, (string) \App\Ai\Usage::orderByDesc('id')->value('error'));
        $reference = substr($error['detail'], 4);
        \Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, '['.$reference.']') && str_contains($message, 'Provider down: [redacted] Authorization: Bearer [redacted]') && !str_contains($message, $key) && !str_contains($message, 'opaque-token-123'));
    }

    public function testDraftUsesDocumentationAndCustomerContext()
    {
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Android app', 'source_url' => 'https://docs.example.org/en/android', 'source_type' => 'url', 'localized_urls' => Document::localizedUrlsFor('https://docs.example.org/en/android'), 'content' => 'Restart the Android app.'])->save();
        Documents::index($document);

        Option::set('aiassistant.customer_context_url', [$this->mailbox->id => 'https://crm.example.org/context']);
        Option::set('aiassistant.customer_context_secret_key', [$this->mailbox->id => encrypt('s3cret')]);
        Option::set('aiassistant.customer_context_guidance', [$this->mailbox->id => 'We sell apps.']);
        Http::fake(['https://crm.example.org/*' => Http::response(['plan' => 'Pro'])]);

        $events = $this->draftEvents($this->agent);

        Http::assertSent(function (HttpRequest $request) {
            return $request->hasHeader('X-FREESCOUT-SIGNATURE', base64_encode(hash_hmac('sha1', $request->body(), 's3cret', true)))
                && $request['emails'] == ['casey@customer.example.org'];
        });
        ReplyDrafter::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'Restart the Android app.')
                && str_contains($prompt->prompt, '"plan": "Pro"')
                && str_contains($prompt->prompt, 'We sell apps.');
        });
        $draft = end($events);
        $this->assertSame('available', $draft['documentation_status']);
        $this->assertSame('available', $draft['customer_context_status']);
        $this->assertSame(['Android app', 'https://docs.example.org/en/android'], [$draft['retrieved_documents'][0]['title'], $draft['retrieved_documents'][0]['url']]);
    }

    /**
     * Documentation the customer's own words don't find ("Mijn Android app start niet.").
     */
    protected function documentedLicence()
    {
        Embeddings::fake(fn ($prompt) => array_map(fn ($text) => [str_contains(strtolower($text), 'licence') ? 1.0 : 0.0, 0.1], $prompt->inputs));
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Licences', 'source_url' => 'https://docs.example.org/en/licences', 'source_type' => 'url', 'content' => 'An expired licence keeps the app from starting.'])->save();
        Documents::index($document);
    }

    /**
     * The AI's answers in turn (the last again after them), and the prompt each call got.
     */
    protected function answersInTurn(array $answers, &$prompts)
    {
        $prompts = [];
        ReplyDrafter::fake(function ($prompt) use (&$answers, &$prompts) {
            $prompts[] = $prompt;
            $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];

            return $answer instanceof \Throwable ? throw $answer : $answer;
        });
    }

    /**
     * The documentation found with the customer's words lacks the answer: the AI says what to
     * search for, and drafts with what that finds.
     */
    public function testDraftAfterSearchingTheDocumentationAgain()
    {
        $this->documentedLicence();
        $this->answersInTurn([
            $this->draft(['draft' => '', 'translation' => '', 'confidence' => 'low', 'staff_notes' => ['Nothing about this.'], 'searches' => ['app does not start', ' ', 'expired licence']]),
            $this->draft(['draft' => 'Je licentie is verlopen.', 'staff_notes' => []]),
        ], $prompts);

        $events = $this->draftEvents($this->agent, $steps);

        $this->assertSame(['documentation', 'thinking', 'documentation', 'thinking'], $steps);
        $this->assertCount(2, $prompts);
        $this->assertStringNotContainsString('An expired licence keeps', $prompts[0]);
        $this->assertStringContainsString('An expired licence keeps the app from starting.', $prompts[1]);
        $this->assertStringContainsString('Mijn Android app start niet.', $prompts[1]);
        // Searched again once, not over and over.
        ReplyDrafter::assertPrompted(fn ($prompt) => $prompt->agent->can_search && str_contains($prompt->agent->instructions(), 'searches:'));
        ReplyDrafter::assertPrompted(fn ($prompt) => !$prompt->agent->can_search && !str_contains($prompt->agent->instructions(), 'searches'));
        $draft = end($events);
        $this->assertSame(['Je licentie is verlopen.', [], 'available'], [$draft['draft'], $draft['staff_notes'], $draft['documentation_status']]);
        $this->assertSame(['Licences'], array_column($draft['retrieved_documents'], 'title'));
        $this->assertSame(1, DraftJob::countToday($this->agent), 'One draft of the day\'s.');
    }

    /**
     * Searching again looks past what the AI already has, which would otherwise be all it finds.
     */
    public function testSearchingTheDocumentationAgainFindsOtherPassages()
    {
        Embeddings::fake(fn ($prompt) => array_map(fn ($text) => [str_contains($text, 'Android') ? 1.0 : 0.5, str_contains($text, 'licence') ? 1.0 : 0.5], $prompt->inputs));
        Option::set('aiassistant.documentation.retrieval_limit', 1);
        foreach (['Update Android first.', 'Renew a licence under Account.'] as $content) {
            $document = new Document();
            $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => $content, 'source_url' => 'https://docs.example.org/en/'.md5($content), 'source_type' => 'url', 'content' => $content])->save();
            Documents::index($document);
        }
        $this->answersInTurn([
            $this->draft(['draft' => '', 'translation' => '', 'confidence' => 'low', 'searches' => ['Android version']]),
            $this->draft(),
        ], $prompts);

        $draft = \App\Ai\Drafts::draft($this->conversation, 'en');

        $this->assertSame(['Update Android first.', 'Renew a licence under Account.'], array_column($draft['retrieved_documents'], 'content'));
        $this->assertStringNotContainsString('Renew a licence', $prompts[0]);
        $this->assertStringContainsString('Renew a licence', $prompts[1]);
    }

    /**
     * Without a better answer, the first one's notes say what's missing.
     */
    public function testSearchingTheDocumentationAgainInVain()
    {
        $missing = fn (array $searches) => $this->draft(['draft' => '', 'translation' => '', 'confidence' => 'low', 'staff_notes' => ['Nothing about this.'], 'searches' => $searches]);
        $result = fn () => array_intersect_key(\App\Ai\Drafts::draft($this->conversation, 'en'), ['draft' => '', 'staff_notes' => '']);
        $first = ['draft' => '', 'staff_notes' => ['Nothing about this.']];

        // No documentation to search: not offered.
        $this->answersInTurn([$this->draft()], $prompts);
        $result();
        ReplyDrafter::assertPrompted(fn ($prompt) => !$prompt->agent->can_search);

        $this->documentedLicence();
        // It finds nothing new: the AI isn't asked again.
        $this->answersInTurn([$missing(['printer paper'])], $prompts);
        $this->assertSame($first, $result());
        $this->assertCount(1, $prompts);

        // The second call fails.
        $this->answersInTurn([$missing(['expired licence']), new \RuntimeException('AI down')], $prompts);
        $this->assertSame($first, $result());
        $this->assertCount(2, $prompts);

        // A draft is kept as it is, whatever it would search for.
        $this->answersInTurn([$this->draft(['searches' => ['expired licence']])], $prompts);
        $this->assertStringStartsWith('Hallo Casey', $result()['draft']);
        $this->assertCount(1, $prompts);
    }

    public function testReplyFromDraftKeepsTheTranslation()
    {
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $this->conversation->id,
            'body'   => '<p>Hallo Casey</p>', 'ai_draft_translation' => 'Hello <b>Casey</b>', 'ai_draft_translation_language' => 'en',
        ]);

        $reply = Thread::where('conversation_id', $this->conversation->id)->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertSame('Hello <b>Casey</b>', json_decode($reply->ai_assistant, true)['translations']['en']);
        $message = $this->paneMessage($this->getConversationPage($this->agent), $reply->id);
        $this->assertStringContainsString('Hello <b>Casey</b>', $message['translation']['html']);
        $this->assertSame('written', $message['translation']['mode'], 'As sent to the customer, folded:');
        $this->assertStringContainsString('Hallo Casey', $message['bodyHtml']);
    }

    // Customer context settings.

    /**
     * A test's long answer is shown in part: the first 4 KB.
     */
    public function testCustomerContextTestShowsALongAnswerInPart()
    {
        $admin = $this->createAdmin();
        Http::fake(['https://crm.example.org/*' => Http::response(str_repeat('x', 10000))]);

        $answer = $this->contextTest($admin, [
            'email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context', 'secretKey' => 'k',
        ]);
        $this->assertSame([200, 10000, str_repeat('x', 4096).'…', null], [$answer['httpStatus'], $answer['bytes'], $answer['body'], $answer['error']]);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['https://crm.example.org/*' => Http::response('Authorization: Bearer secret-from-error', 500)]);
        $failed = $this->contextTest($admin, [
            'email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context', 'secretKey' => 'k',
        ]);
        $this->assertSame([500, ''], [$failed['httpStatus'], $failed['body']]);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $failed['error']);
        $this->assertStringNotContainsString('secret-from-error', json_encode($failed));
    }

    public function testCustomerContextSettings()
    {
        $admin = $this->createAdmin();
        $id = $this->mailbox->id;
        // On the mailbox's AI page, saved as it changes.
        $context = fn (array $values) => $this->changeAi($admin, $this->mailbox, ['customerContext' => $values]);

        $this->assertNull($context(['url' => 'https://crm.example.org/context', 'secretKey' => 's3cret', 'signatureHeader' => 'X-HELPSCOUT-SIGNATURE', 'guidance' => ' Be brief. ']));
        $this->assertSame([
            'url' => 'https://crm.example.org/context', 'secret_key' => 's3cret', 'signature_header' => 'X-HELPSCOUT-SIGNATURE', 'guidance' => 'Be brief.',
        ], CustomerContext::settings($this->mailbox));
        $this->assertNotSame('s3cret', Option::get('aiassistant.customer_context_secret_key')[$id]);
        $this->assertSame('******', $this->mailboxApi($admin, 'MailboxAi/get', ['ids' => [(string) $id]])['list'][0]['customerContext']['secretKey'], 'Never shown.');

        // A masked secret is kept; a change to one leaves the others.
        $this->assertNull($context(['secretKey' => '******', 'guidance' => 'Be kind.']));
        $settings = CustomerContext::settings($this->mailbox);
        $this->assertSame(['s3cret', 'https://crm.example.org/context', 'Be kind.'], [$settings['secret_key'], $settings['url'], $settings['guidance']]);

        $refused = $context(['url' => 'file:///etc/passwd']);
        $this->assertSame(['customerContext/url'], array_keys($refused['messages']));
        $this->assertSame('invalidProperties', $context(['signatureHeader' => 'X-OTHER'])['type']);
        $this->assertSame('https://crm.example.org/context', CustomerContext::settings($this->mailbox)['url']);
    }

    public function testCustomerContextTest()
    {
        $admin = $this->createAdmin();
        Http::fake(['https://crm.example.org/*' => Http::response('{"plan":"Pro"}')]);

        $answer = $this->contextTest($admin, [
            'email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context', 'secretKey' => 'k',
        ]);
        $this->assertSame([null, 200, '{"plan":"Pro"}', 14, 'X-FREESCOUT-SIGNATURE'], [$answer['error'], $answer['httpStatus'], $answer['body'], $answer['bytes'], $answer['signatureHeader']]);
        $this->assertIsInt($answer['ms']);
        $this->assertArrayNotHasKey('payload', $answer);
        Http::assertSent(function (HttpRequest $request) {
            return $request['test'] === true && $request->hasHeader('X-FREESCOUT-SIGNATURE');
        });

        $this->assertSame(['error' => 'The URL format is invalid.'], $this->contextTest($admin, ['email' => 'casey@customer.example.org', 'url' => 'gopher://x']));
        $this->assertSame(['error' => 'forbidden'], $this->contextTest($this->agent, ['email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context']));
    }

    public function testCustomerContextDoesNotForwardSignedPayloadOnRedirect()
    {
        $admin = $this->createAdmin();
        Http::fake(function ($request, $options) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($request->hasHeader('X-FREESCOUT-SIGNATURE'));

            return Http::response('', 307, ['Location' => 'https://other.example.org/collect']);
        });

        $answer = $this->contextTest($admin, [
            'email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context', 'secretKey' => 'k',
        ]);

        $this->assertNotNull($answer['error']);
        $this->assertSame(307, $answer['httpStatus']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'other.example.org'));
    }

    public function testCustomerContextTransferStopsAtByteLimit()
    {
        $admin = $this->createAdmin();
        Http::fake(function ($request, $options) {
            $this->assertSame('identity', $request->header('Accept-Encoding')[0]);
            $this->assertFalse(($options['progress'])(0, CustomerContext::MAX_RESPONSE_BYTES, 0, 0));
            $this->assertTrue(($options['progress'])(0, CustomerContext::MAX_RESPONSE_BYTES + 1, 0, 0));

            throw new \RuntimeException('Transfer aborted');
        });

        $answer = $this->contextTest($admin, [
            'email' => 'casey@customer.example.org', 'url' => 'https://crm.example.org/context', 'secretKey' => 'k',
        ]);

        $this->assertSame(['error'], array_keys($answer));
        $this->assertMatchesRegularExpression('/^Error occurred \\(ID: [A-F0-9]{12}\\)$/', $answer['error']);
    }

    public function testPlainTextSecretsAreEncrypted()
    {
        if (!class_exists('CreateAiDraftJobsTable')) {
            require base_path('database/migrations/2026_10_04_010103_create_ai_draft_jobs_table.php');
        }
        $encrypted = encrypt('already');

        $secrets = \CreateAiDraftJobsTable::encryptSecrets([1 => 'plain', 2 => $encrypted, 3 => '']);

        $this->assertSame('plain', decrypt($secrets[1]));
        $this->assertSame($encrypted, $secrets[2]);
        $this->assertSame('', $secrets[3]);
    }

    // Documentation and customer context, when they aren't there.

    /**
     * The documentation in the customer's language: the one detected when their message
     * was translated, else told by its script (Korean, Japanese, Chinese), else English.
     */
    public function testDocumentationInTheCustomersLanguage()
    {
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Android app', 'source_url' => 'https://docs.example.org/en/android', 'source_type' => 'url', 'localized_urls' => Document::localizedUrlsFor('https://docs.example.org/en/android'), 'content' => 'Restart the Android app.'])->save();
        Documents::index($document);
        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $url = function ($body, $language = null) use ($thread) {
            \DB::table('threads')->where('id', $thread->id)->update(['body' => $body, 'ai_assistant' => $language ? json_encode(['language' => $language]) : null]);
            ReplyDrafter::fake([$this->draft()]);

            return \App\Ai\Drafts::draft($this->conversation->fresh(), 'en')['retrieved_documents'][0]['url'];
        };

        $this->assertSame('https://docs.example.org/ko/android', $url('Android 앱이 시작되지 않아요'));
        $this->assertSame('https://docs.example.org/ja/android', $url('Android アプリが起動しません'));
        $this->assertSame('https://docs.example.org/zh/android', $url('Android 应用无法启动'));
        $this->assertSame('https://docs.example.org/en/android', $url('Mijn Android app start niet.'));
        $this->assertSame('https://docs.example.org/ja/android', $url('Mijn Android app start niet.', 'ja'));
        $this->assertSame([], Document::localizedUrlsFor('https://docs.example.org/android'), 'Without /en/: no other languages.');
    }

    public function testDraftWithoutDocumentation()
    {
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Android app', 'source_url' => 'https://docs.example.org/android', 'source_type' => 'url', 'content' => 'Restart the Android app.'])->save();
        Documents::index($document);
        Embeddings::fake(function () {
            throw new \RuntimeException('Embeddings down');
        });
        $this->assertMatchesRegularExpression('/^failed: Error occurred \(ID: [A-F0-9]{12}\)$/', \App\Ai\Drafts::draft($this->conversation, 'en')['documentation_status']);

        Option::set('aiassistant.providers', [['id' => 'p1', 'provider' => 'anthropic', 'api_key' => encrypt('sk-ant'), 'base_url' => '']]);
        Option::$cache = [];
        ReplyDrafter::fake([$this->draft()]);
        $draft = \App\Ai\Drafts::draft($this->conversation, 'en');
        $this->assertSame('disabled', $draft['documentation_status']);
        $this->assertSame([], $draft['retrieved_documents']);
    }

    /**
     * The customer context service failing: the draft is made without it, and says why.
     */
    public function testCustomerContextFailures()
    {
        $status = function ($url, $response = null) {
            Option::set('aiassistant.customer_context_url', [$this->mailbox->id => $url]);
            Option::$cache = [];
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['https://crm.example.org/*' => $response]);

            return CustomerContext::forConversation($this->conversation);
        };

        $this->assertSame('disabled', $status('')['status']);
        foreach ([
            $status('https://crm.example.org/context', Http::response(['error' => 'down'], 500)),
            $status('https://crm.example.org/context', Http::response('"'.str_repeat('x', CustomerContext::MAX_RESPONSE_BYTES).'"')),
            $status('https://crm.example.org/context', Http::response('<html>')),
            $status('ftp://crm.example.org/context'),
        ] as $failed) {
            $this->assertMatchesRegularExpression('/^failed: Error occurred \(ID: [A-F0-9]{12}\)$/', $failed['status']);
        }
        Http::assertNothingSent();
    }

    /**
     * A long answer goes to the AI in part: the start of its long fields, and the short ones whole,
     * also those after them.
     */
    public function testLongCustomerContextKeepsShortFields()
    {
        Option::set('aiassistant.customer_context_url', [$this->mailbox->id => 'https://crm.example.org/context']);
        $context = function (array $details) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['https://crm.example.org/*' => Http::response($details)]);
            $context = CustomerContext::forConversation($this->conversation);
            $this->assertSame('available', $context['status']);

            return $context['data'];
        };
        $refund = ['status' => 'refundable', 'refund_url' => 'https://crm.example.org/refund'];
        $accounts = array_fill(0, 1000, ['plan' => 'Pro', 'devices' => ['Phone', 'Laptop']]);

        $data = $context(['name' => 'Ann', 'accounts' => $accounts, 'notes' => str_repeat('n', 5000), 'refund' => $refund]);

        $this->assertSame(['accounts'], $data['truncated']);
        $this->assertSame('Ann', $data['name']);
        $this->assertSame(str_repeat('n', 5000), $data['notes']);
        $this->assertSame($refund, $data['refund']);
        $this->assertStringStartsWith($data['accounts'], json_encode($accounts));
        // The long field gets all that the others leave.
        $sent = mb_strlen($data['accounts']) + mb_strlen(json_encode(array_diff_key($data, ['truncated' => 0, 'accounts' => 0]), JSON_UNESCAPED_SLASHES));
        $this->assertGreaterThan(CustomerContext::MAX_PROMPT_CHARS - 50, $sent);
        $this->assertLessThanOrEqual(CustomerContext::MAX_PROMPT_CHARS, $sent);

        // A list has no fields.
        $data = $context($accounts);
        $this->assertSame(['json_excerpt'], $data['truncated']);
        $this->assertStringStartsWith($data['json_excerpt'], json_encode($accounts));

        // Nothing is cut that fits.
        $this->assertSame(['refund' => $refund], $context(['refund' => $refund]));
    }
}
