<?php

namespace Tests\Feature;

use App\Ai\Agents\ReplyTranslator;
use App\Ai\Agents\ThreadTranslator;
use App\Ai\ChatTranslation;
use App\Ai\Translations;
use App\Conversation;
use App\Livewire\ConversationComposer;
use App\Option;
use App\Telegram\Telegram;
use App\Thread;
use Livewire\Livewire;
use Tests\FeatureTestCase;

/**
 * Chats translated both ways (App\Ai\ChatTranslation): the agent reads and writes in their own
 * language; a reply goes out in the chat's language after a preview, or as written.
 */
class ChatTranslationTest extends FeatureTestCase
{
    protected $agent;
    protected $mailbox;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Http::fake();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.translation_language', 'en');
        Option::set('aiassistant.mailbox_chat_translation', [$this->mailbox->id => 1]);
        Option::$cache = [];
        ThreadTranslator::fake(fn () => ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']);

        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Bestelling', 'body' => 'Waar blijft mijn bestelling?',
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
    }

    protected function composer()
    {
        return Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation->fresh(), 'chat' => true]);
    }

    protected function setCustomerLanguage($language, array $languages = [])
    {
        $customer = $this->conversation->customer;
        $customer->language = $language;
        $customer->languages = $languages ?: null;
        $customer->save();
    }

    /**
     * The customer's language: the first detected in their messages, kept on their profile and
     * not switched by a later one; the composer has no choice of its own (the profile's is it).
     */
    public function testTheCustomersLanguage()
    {
        $this->assertSame('nl', ChatTranslation::customerLanguage($this->conversation->fresh()), 'From the email\'s translation.');
        $this->setCustomerLanguage(null);
        $this->assertNull(ChatTranslation::customerLanguage($this->conversation->fresh()));
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));

        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        Translations::translate($thread, 'en');
        $this->assertSame('nl', $this->conversation->customer->fresh()->language);
        $this->assertTrue(ChatTranslation::needed($this->conversation->fresh(), $this->agent));

        ThreadTranslator::fake(fn () => ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'de']);
        Translations::translate($thread, 'fr');
        $this->assertSame('nl', ChatTranslation::customerLanguage($this->conversation->fresh()), 'Detected once, not overwritten.');

        // The composer: no language picker; the customer's profile says it.
        $this->composer()->assertSet('translating', true)->assertDontSee('Translate Replies Into')->assertDontSee('Not Translated')
            ->assertSee('conv-chat-translation', false);

        // Off for the mailbox: not translated.
        Option::set('aiassistant.mailbox_chat_translation', []);
        Option::$cache = [];
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
    }

    /**
     * Replies aren't translated when the customer reads the agent's language: their own, or
     * one of those they need no translation of; the agent's language is their interface's.
     */
    public function testRepliesAreNotTranslatedWhenTheCustomerReadsTheAgentsLanguage()
    {
        $this->assertSame('zh-Hans', \App\Ai\Settings::detectedLanguage('zh'));
        $this->assertSame('zh-Hant', \App\Ai\Settings::detectedLanguage('zh-TW'));
        $this->assertNull(\App\Ai\Settings::detectedLanguage('xx'));

        $this->setCustomerLanguage('nl');
        $this->assertTrue(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->setCustomerLanguage('nl', ['en', 'de']);
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->composer()->assertSet('translating', false);

        $this->agent->locale = 'fr';
        $this->agent->save();
        $this->assertTrue(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->agent->locale = 'nl';
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
    }

    /**
     * A reply: its translation for a look, then sent in the chat's language with the agent's
     * text beside it; tokens counted for the conversation.
     */
    public function testAReplyGoesOutTranslatedAfterAPreview()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake([new \Laravel\Ai\Responses\TextResponse(
            json_encode(['translation' => '<p>Ik zoek het voor u uit.</p>', 'same_language' => false, 'note' => '']),
            new \Laravel\Ai\Responses\Data\TextUsage(300, 20), new \Laravel\Ai\Responses\Data\Meta
        )]);
        // The translation shown as it's written (Livewire's stream): its start, the rest within 0.1 s.
        $this->freezeTime();

        $composer = $this->composer()->assertSet('translating', true)
            ->assertSee('wire:stream.replace="translation"', false);
        $streamed = $this->streamed(fn () => $composer->call('previewTranslation', '<p>I will look into it.</p>'));
        $composer->assertReturned('ready')->assertSee('Ik zoek het voor u uit.')->assertSee('Will be sent in Dutch');
        // A long one shows its first lines, with Show More (FruitUI's), keeping the conversation in view.
        $this->assertMatchesRegularExpression('#<div class="f-more" x-data="fruitMore"[^>]*>\s*<div class="f-more__content"><div class="conv-translation-preview__text f-prose" dir="auto"><p>Ik zoek het voor u uit.</p></div></div>\s*<button type="button" class="f-more__toggle"[^>]*><span class="f-more__show">Show More</span>#', $composer->html());
        $this->assertSame([['type' => 'directive', 'content' => '<p>Ik', 'mode' => 'replace', 'name' => 'translation']], $streamed);
        ReplyTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Waar blijft mijn bestelling?') && str_contains($prompt->prompt, 'I will look into it.'));

        // Changed since: translated again first.
        $composer->call('sendTranslation', '<p>I will look into it today.</p>')->assertReturned('changed');
        $composer->call('sendTranslation', '<p>I will look into it.</p>')->assertReturned('sent')->assertSet('translation', null);

        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('Ik zoek het voor u uit.', $reply->body);
        $this->assertSame('<p>I will look into it.</p>', Translations::get($reply, 'en'));

        // Shown as written: the agent's text is the message, what the customer got beside it.
        $message = $this->paneMessage($this->actingAs($this->agent)->followingRedirects()->get($this->conversation->url()), $reply->id);
        $this->assertStringContainsString('I will look into it.', $message['translation']['html']);
        $this->assertSame(['written', 'Dutch'], [$message['translation']['mode'], $message['translation']['otherLanguageName']], 'Sent to the customer in Dutch:');
        $this->assertStringContainsString('Ik zoek het voor u uit.', $message['bodyHtml']);
        $this->assertSame(320, (int) \App\Ai\Usage::where('conversation_id', $this->conversation->id)->where('feature', 'reply_translation')->sum(\DB::raw('input_tokens + output_tokens')));
    }

    /**
     * An AI draft put in a translated reply: in the agent's language, with the draft as written (the
     * customer's language) as its translation, sent without translating it again.
     */
    public function testAnInsertedAiDraftIsNotTranslatedAgain()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake()->preventStrayPrompts();

        $composer = $this->composer()
            ->call('aiDraft', '<p>I will look into it.</p>', '', '', 'I will look into it.')
            ->call('aiDraftTranslated', '<p>I will look into it.</p>', '<p>Ik zoek het voor u uit.</p>')
            ->assertSee('Ik zoek het voor u uit.')->assertSee('Will be sent in Dutch');
        $composer->call('sendTranslation', '<p>I will look into it.</p>')->assertReturned('sent');

        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('Ik zoek het voor u uit.', $reply->body);
        $this->assertSame('<p>I will look into it.</p>', Translations::get($reply, 'en'));
        ReplyTranslator::assertNeverPrompted();

        // Not translated (the customer reads the agent's language): nothing set.
        $this->setCustomerLanguage(null);
        $this->composer()->call('aiDraftTranslated', '<p>Hi</p>', '<p>Hoi</p>')->assertSet('translation', null);
    }

    /**
     * Sent, its preview is gone: also when the browser sends it with the emptied field's draft
     * save, which has nothing to save (the same request), so Send Translation can't be clicked again.
     */
    public function testThePreviewIsGoneOnceSent()
    {
        $this->setCustomerLanguage('nl');
        $composer = $this->composer()
            ->call('aiDraft', '<p>I will look into it.</p>', '', '', 'I will look into it.')
            ->call('aiDraftTranslated', '<p>I will look into it.</p>', '<p>Ik zoek het voor u uit.</p>')
            ->assertSee('Will be sent in Dutch');

        $composer->update(calls: [
            ['method' => 'saveDraft', 'params' => [false], 'path' => ''],
            ['method' => 'sendTranslation', 'params' => ['<p>I will look into it.</p>'], 'path' => ''],
        ], updates: ['body' => '']);

        $composer->assertSet('translation', null)->assertDontSee('Will be sent in Dutch')->assertDontSee('Ik zoek het voor u uit.');
        $this->assertSame(1, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());
    }

    /**
     * The AI unavailable (or the mailbox's tokens used up): the reply isn't sent; the agent
     * sees why and can send it as written. One in the chat's language already goes as written.
     */
    public function testWhenTheAiFailsTheReplyCanBeSentAsWritten()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake(function () {
            throw new \RuntimeException('Service unavailable');
        });
        $composer = $this->composer()
            ->call('previewTranslation', '<p>I will look into it.</p>')->assertReturned('error')
            ->assertSee('The reply could not be translated: Error occurred (ID:')->assertSee('Send as Written');
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        // The AI unavailable (an error page from Cloudflare in front of it): it says so.
        ReplyTranslator::fake(function () {
            throw \Laravel\Ai\Exceptions\ProviderOverloadedException::forProvider('xai');
        });
        $composer->call('previewTranslation', '<p>I will look into it.</p>')->assertReturned('error')
            ->assertSee('The reply could not be translated: The AI isn’t answering right now (ID:')->assertSee('Send as Written');

        // As written: the reply as it is, no translation kept.
        $composer->call('send', null, '<p>I will look into it.</p>', true)->assertReturned(true)->assertSet('translation', null);
        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('I will look into it.', $reply->body);
        $this->assertNull(Translations::get($reply, 'en'));

        // Over the mailbox's tokens: no AI call.
        Option::set('aiassistant.daily_tokens', 1);
        Option::$cache = [];
        \App\Ai\Usage::create(['mailbox_id' => $this->mailbox->id, 'feature' => 'summary', 'input_tokens' => 5]);
        ReplyTranslator::fake([['translation' => 'x', 'same_language' => false]]);
        $this->composer()->call('previewTranslation', '<p>Thanks!</p>')->assertReturned('error')->assertSee('This mailbox has used its AI tokens for today.');
        ReplyTranslator::assertNotPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Thanks!'));

        // In Dutch already: sent as written (the browser sends it).
        Option::set('aiassistant.daily_tokens', 0);
        Option::$cache = [];
        ReplyTranslator::fake([['translation' => '', 'same_language' => true, 'note' => '']]);
        $this->composer()->call('previewTranslation', '<p>Bedankt!</p>')->assertReturned('same')->assertSet('translation', null);
    }

    /**
     * The customer's language known only after the chat showed (from their first message, a few
     * seconds later): sending still shows the translation first, nothing goes out as written. A
     * translation no longer needed (they read the agent's language now) goes as written.
     */
    public function testTranslatedEvenWhenTheLanguageBecameKnownAfterThePageShowed()
    {
        $this->setCustomerLanguage(null);
        $composer = $this->composer()->assertSet('translating', false)->assertDontSee('data-translating', false);
        $this->setCustomerLanguage('nl');
        $composer->call('send', null, '<p>I will look into it.</p>')->assertReturned('translate');
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        $this->setCustomerLanguage(null);
        $composer->call('previewTranslation', '<p>Thanks!</p>')->assertReturned('off');
        $composer->call('send', null, '<p>Thanks!</p>')->assertReturned(true);
        $this->assertSame(1, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());
    }

    public function testAnEmptyTranslationCannotBeMistakenForTheSameLanguage()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake([['translation' => '', 'same_language' => false, 'note' => '']]);

        $this->composer()->call('previewTranslation', '<p>I will look into it.</p>')->assertReturned('error')
            ->assertSee('The reply could not be translated: Error occurred (ID:');
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        ReplyTranslator::fake([['translation' => '', 'same_language' => true, 'note' => '']]);
        $this->composer()->call('previewTranslation', '<p>Bedankt!</p>')->assertReturned('same');
    }

    /**
     * "Already in the customer's language" isn't believed of a reply in another script: an English
     * reply to a Chinese customer isn't sent as written, the agent sees the error; a Chinese one is.
     */
    public function testAReplyInAnotherScriptIsNotTakenForTheCustomersLanguage()
    {
        $this->setCustomerLanguage('zh-Hans');
        ReplyTranslator::fake([['translation' => '', 'same_language' => true, 'note' => '']]);

        $this->composer()->call('previewTranslation', '<p>Thank you for your report. We have to wait for the Beijing meeting to conclude.</p>')->assertReturned('error')
            ->assertSee('The reply could not be translated: Error occurred (ID:')->assertSee('Send as Written');
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        ReplyTranslator::fake([['translation' => '', 'same_language' => true, 'note' => '']]);
        $this->composer()->call('previewTranslation', '<p>谢谢您的报告。请在 12VPX 应用里选择 Tokyo M 服务器。</p>')->assertReturned('same');
    }

    public function testWhetherAReplyCanBeInALanguageByItsScript()
    {
        $this->assertFalse(ChatTranslation::mayBeIn('<p>We&rsquo;re still waiting.</p>', 'zh-Hans'));
        $this->assertFalse(ChatTranslation::mayBeIn('<p>OK</p>', 'ja'));
        $this->assertFalse(ChatTranslation::mayBeIn('<p>谢谢您的报告。</p>', 'en'));
        $this->assertFalse(ChatTranslation::mayBeIn('<p>Thanks, see https://12vpx.com/zh/帮助</p>', 'zh-Hans'));
        $this->assertFalse(ChatTranslation::mayBeIn('<p>We are looking into it.</p>', 'ru'));

        $this->assertTrue(ChatTranslation::mayBeIn('<p>请在 12VPX 应用里打开“设置” → “协议”，把协议从 Automatic 改成 Stealth，然后重新连接 Tokyo M。</p>', 'zh-Hans'));
        $this->assertTrue(ChatTranslation::mayBeIn('<p>ありがとうございます。</p>', 'ja'));
        $this->assertTrue(ChatTranslation::mayBeIn('<p>Дякуємо!</p>', 'uk'));
        $this->assertTrue(ChatTranslation::mayBeIn('<p>Bedankt, ik kijk ernaar.</p>', 'nl'));
        $this->assertTrue(ChatTranslation::mayBeIn('<p><a href="https://12vpx.com/help">https://12vpx.com/help</a></p>', 'zh-Hans'));
    }

    /**
     * A customer's burst of messages: translated together, a few seconds after the latest,
     * with the chat before them for context; the customer's messages per hour count each.
     */
    /**
     * A chat's messages translated together: the language they're written in becomes the
     * customer's (replies go out in it).
     */
    public function testAChatsTranslationGivesTheCustomersLanguage()
    {
        $this->setCustomerLanguage(null);
        $burst = collect(['你好', '我的包裹在哪里？'])->map(fn ($text) => Thread::create($this->conversation, Thread::TYPE_CUSTOMER, $text, ['customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB]));
        \App\Ai\Agents\ChatTranslator::fake(fn () => ['messages' => $burst->map(fn ($thread) => ['id' => $thread->id, 'translation' => 'Hi', 'same_language' => false])->all(), 'detected_language' => 'zh-Hans']);
        (new \App\Jobs\AiTranslateChat($this->conversation->id, 'en'))->handle();
        $this->assertSame('Hi', Translations::get($burst->last()->fresh(), 'en'));
        $this->assertSame('zh-Hans', $this->conversation->customer->fresh()->language);
    }

    /**
     * Text the customer's app wrote (shared logs, in English): not their language; what they
     * write next is.
     */
    public function testTheAppsTextIsNotTheCustomersLanguage()
    {
        $this->setCustomerLanguage(null);
        $logs = Thread::createExtended(['type' => Thread::TYPE_CUSTOMER, 'body' => 'Shared diagnostic logs: vpx-logs.txt', 'app_text' => true], $this->conversation, $this->conversation->customer);
        \App\Ai\Agents\ChatTranslator::fake(fn () => ['messages' => [['id' => $logs->id, 'translation' => '', 'same_language' => true]], 'detected_language' => 'en']);
        (new \App\Jobs\AiTranslateChat($this->conversation->id, 'en'))->handle();
        $this->assertNull($this->conversation->customer->fresh()->language);

        $question = Thread::create($this->conversation, Thread::TYPE_CUSTOMER, '休眠以后会断联', ['customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB]);
        \App\Ai\Agents\ChatTranslator::fake(fn () => ['messages' => [['id' => $question->id, 'translation' => 'It disconnects after sleep', 'same_language' => false]], 'detected_language' => 'zh-Hans']);
        (new \App\Jobs\AiTranslateChat($this->conversation->id, 'en'))->handle();
        $this->assertSame('zh-Hans', $this->conversation->customer->fresh()->language);
    }

    public function testACustomersMessagesAreTranslatedTogether()
    {
        $first = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        Translations::translate($first, 'en');
        $burst = collect(['Hallo?', 'Is daar iemand?', 'Het pakket is nog niet aangekomen.'])
            ->map(fn ($text) => Thread::create($this->conversation, Thread::TYPE_CUSTOMER, $text, ['customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB]));

        \App\Ai\Agents\ChatTranslator::fake([new \Laravel\Ai\Responses\TextResponse(json_encode([
            'messages' => $burst->map(fn ($thread, $i) => ['id' => $thread->id, 'translation' => ['Hello?', 'Is anyone there?', 'The parcel has not arrived yet.'][$i], 'same_language' => false])->all(),
            'detected_language' => 'nl',
        ]), new \Laravel\Ai\Responses\Data\TextUsage(400, 30), new \Laravel\Ai\Responses\Data\Meta)]);
        (new \App\Jobs\AiTranslateChat($this->conversation->id, 'en'))->handle();

        \App\Ai\Agents\ChatTranslator::assertPromptedTimes(1);
        \App\Ai\Agents\ChatTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Waar blijft mijn bestelling?') && str_contains($prompt->prompt, 'Is daar iemand?'));
        $this->assertSame(['Hello?', 'Is anyone there?', 'The parcel has not arrived yet.'], $burst->map(fn ($thread) => Translations::get($thread->fresh(), 'en'))->all());
        $this->assertSame(5, \App\Ai\Usage::customerTranslationsLastHour($this->conversation->customer_id));

        // Over the customer's messages per hour: the latest translated, the earlier ones say why.
        Option::set('aiassistant.translations_per_customer_hour', 6);
        Option::$cache = [];
        $more = collect(['Een', 'Twee', 'Drie'])->map(fn ($text) => Thread::create($this->conversation, Thread::TYPE_CUSTOMER, $text, ['customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB]));
        \App\Ai\Agents\ChatTranslator::fake(fn () => ['messages' => [['id' => $more->last()->id, 'translation' => 'Three', 'same_language' => false]], 'detected_language' => 'nl']);
        \App\Jobs\AiTranslateChat::dispatch($this->conversation->id, 'en');
        $this->assertSame('Three', Translations::get($more->last()->fresh(), 'en'));
        $this->assertSame(['customer_limit'], Translations::reason($more->first()->fresh(), 'en'));

        // A chat's new message: the chat's translation, a few seconds later.
        $next = Thread::create($this->conversation, Thread::TYPE_CUSTOMER, 'Vier', ['customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB]);
        \Illuminate\Support\Facades\Queue::fake();
        \App\Jobs\AiTranslateThread::request($next, 'en');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AiTranslateChat::class, fn ($job) => $job->conversation_id == $this->conversation->id && $job->delay);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\AiTranslateThread::class);
    }

    public function testTerminalChatTranslationFailureReplacesWaitingMessages()
    {
        $first = Thread::create($this->conversation, Thread::TYPE_CUSTOMER, 'Nieuwe vraag', [
            'customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB,
        ]);
        $second = Thread::create($this->conversation, Thread::TYPE_CUSTOMER, 'Nog een vraag', [
            'customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB,
        ]);

        (new \App\Jobs\AiTranslateChat($this->conversation->id, 'en'))->failed(new \RuntimeException('Worker timed out'));

        $this->assertSame('error', Translations::reason($first->fresh(), 'en')[0]);
        $this->assertSame('error', Translations::reason($second->fresh(), 'en')[0]);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', Translations::reason($second->fresh(), 'en')[1]);
    }

    /**
     * The mailbox's glossary goes with every translation; translated replies say so when the
     * mailbox wants it, in the customer's language.
     */
    public function testGlossaryAndTranslatedNote()
    {
        Option::set('aiassistant.translation_glossary', [$this->mailbox->id => "12VPX\nserver = Server"]);
        Option::set('aiassistant.mailbox_translation_note', [$this->mailbox->id => 1]);
        Option::$cache = [];
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake([['translation' => '<p>Herstart de 12VPX Server.</p>', 'same_language' => false, 'note' => 'Automatisch vertaald']]);

        $composer = $this->composer();
        $this->streamed(fn () => $composer->call('previewTranslation', '<p>Please restart the 12VPX server.</p>'));
        $composer->assertReturned('ready')
            ->assertSet('translation.html', '<p>Herstart de 12VPX Server.</p><p><em>(Automatisch vertaald)</em></p>');
        ReplyTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, "<glossary>") && str_contains($prompt->prompt, 'server = Server'));

        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        Translations::translate($thread, 'en');
        ThreadTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'server = Server'));
    }

    /**
     * Notes, and chats in the agent's own language, aren't translated.
     */
    public function testNotesAndTheAgentsOwnLanguageAreNotTranslated()
    {
        $this->setCustomerLanguage('nl');
        $this->composer()->call('switchToNote')->assertSet('translating', false)
            ->call('previewTranslation', '<p>Internal</p>')->assertReturned('off');

        $this->setCustomerLanguage('en');
        $this->composer()->assertSet('translating', false)->assertDontSee('data-translating', false);
    }
}
