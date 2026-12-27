<?php

namespace Tests\Feature;

use App\Ai\Agents\ChatTranslator;
use App\Ai\Agents\ReplyTranslator;
use App\Ai\Bergamot;
use App\Ai\QuickTranslation;
use App\Ai\Translations;
use App\Conversation;
use App\Jobs\AiTranslateChat;
use App\Jobs\AiTranslateThread;
use App\Jobs\QuickTranslate;
use App\Jobs\QuickTranslationModel;
use App\Option;
use App\Telegram\Telegram;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * Quick translations made on the server (App\Ai\QuickTranslation, App\Ai\Bergamot): a customer's
 * message in English at once, till the AI's translation replaces it, and an English reply's preview
 * while the AI translates it, sent when the AI can't. The worker here answers in capitals.
 */
class QuickTranslationTest extends FeatureTestCase
{
    use ComposesReplies;

    protected $agent;
    protected $mailbox;
    protected $conversation;

    /**
     * What Mozilla's site answers: URL => body.
     */
    protected $downloads = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn ($request) => Http::response($this->downloads[$request->url()] ?? ''));

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.translation_language', 'en');
        Option::set('aiassistant.mailbox_chat_translation', [$this->mailbox->id => 1]);
        Option::$cache = [];
        \App\Ai\Agents\ThreadTranslator::fake(fn () => ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'de']);

        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Bestellung', 'body' => 'Wo bleibt meine Bestellung?',
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $customer = $this->conversation->customer;
        $customer->language = 'de';
        $customer->save();

        Bergamot::$command = [PHP_BINARY, base_path('tests/Support/fake-translation-worker.php')];
    }

    protected function installModel($from, $to)
    {
        $folder = Bergamot::folder($from, $to);
        mkdir($folder, 0755, true);
        file_put_contents($folder.'/config.yml', "models: [model.bin]\n");
    }

    protected function customerMessage($text)
    {
        return Thread::create($this->conversation, Thread::TYPE_CUSTOMER, $text, [
            'customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_WEB,
        ]);
    }

    protected function message(Thread $thread)
    {
        return $this->paneMessage($this->actingAs($this->agent)->followingRedirects()->get($this->conversation->url()), $thread->id);
    }

    /**
     * A customer's message: a quick translation at once (the AI's comes a few seconds later, with
     * the chat's other messages), shown as one while the AI's is on its way, then replaced by it.
     */
    public function testACustomersMessageHasAQuickTranslationTillTheAis()
    {
        $this->installModel('de', 'en');
        $thread = $this->customerMessage('Ist sie unterwegs?');

        Queue::fake();
        AiTranslateThread::request($thread, 'en');
        Queue::assertPushed(QuickTranslate::class, fn ($job) => $job->conversation_id == $this->conversation->id && $job->language == 'en' && !$job->delay);
        Queue::assertPushed(AiTranslateChat::class, fn ($job) => $job->delay);

        (new QuickTranslate($this->conversation->id, 'en'))->handle();
        $thread = $thread->fresh();
        $this->assertSame('IST SIE UNTERWEGS?', Translations::get($thread, 'en'));
        $this->assertTrue(Translations::isQuick($thread, 'en'));
        $this->assertTrue(Translations::isMissing($thread, 'en'), 'The AI\'s is still to come.');
        $message = $this->message($thread);
        $this->assertSame([true, 'German', null, true], [$message['translation']['quick'], $message['translation']['otherLanguageName'], $message['translation']['note'], $message['isTranslating']]);
        // Not asked for again.
        Queue::fake();
        AiTranslateThread::request($thread, 'en');
        Queue::assertNotPushed(QuickTranslate::class);

        ChatTranslator::fake(fn () => ['messages' => [['id' => $thread->id, 'translation' => 'Is it on its way?', 'same_language' => false]], 'detected_language' => 'de']);
        (new AiTranslateChat($this->conversation->id, 'en'))->handle();
        $thread = $thread->fresh();
        $this->assertSame('Is it on its way?', Translations::get($thread, 'en'));
        $this->assertFalse(Translations::isQuick($thread, 'en'));
        $message = $this->message($thread);
        $this->assertSame([false, false], [$message['translation']['quick'], $message['isTranslating']]);

        // Once the AI's is there, none.
        (new QuickTranslate($this->conversation->id, 'en'))->handle();
        $this->assertSame('Is it on its way?', Translations::get($thread->fresh(), 'en'));
    }

    /**
     * Only into English, from the customer's language where there's a model, in the script it's
     * written in.
     */
    public function testOnlyToAndFromEnglish()
    {
        $this->assertTrue(QuickTranslation::supports('de', 'en'));
        $this->assertTrue(QuickTranslation::supports('en', 'pt-BR'));
        $this->assertTrue(QuickTranslation::supports('no', 'en'));
        $this->assertTrue(QuickTranslation::supports('zh-Hant', 'en'));
        $this->assertFalse(QuickTranslation::supports('de', 'nl'), 'Two models: the AI\'s only.');
        $this->assertFalse(QuickTranslation::supports('en', 'en'));
        $this->assertFalse(QuickTranslation::supports('kk', 'en'));
        $this->assertFalse(QuickTranslation::supports('el-polyton', 'en'));

        $this->installModel('de', 'en');
        $agent_in_dutch = $this->customerMessage('Hallo');
        $this->assertFalse(QuickTranslation::applies($agent_in_dutch, 'nl'));
        $this->assertTrue(QuickTranslation::applies($agent_in_dutch, 'en'));
        $japanese = $this->customerMessage('ご注文はどこですか');
        QuickTranslate::dispatch($this->conversation->id, 'en');
        $this->assertSame('HALLO', Translations::get($agent_in_dutch->fresh(), 'en'));
        $this->assertNull(Translations::get($japanese->fresh(), 'en'), 'Not German.');

        // Not on a server the worker can't run on.
        Bergamot::$command = false;
        $this->assertFalse(QuickTranslation::applies($this->customerMessage('Hallo?'), 'en'));
    }

    /**
     * Never over the AI's translation; gone when the AI takes the message to be in English.
     */
    public function testTheAisTranslationComesFirst()
    {
        $translated = $this->customerMessage('Danke');
        Translations::store($translated, 'en', 'de', 'Thanks');
        Translations::storeQuick($translated, 'en', 'de', 'THANKS');
        $this->assertSame('Thanks', Translations::get($translated->fresh(), 'en'));
        $this->assertFalse(Translations::isQuick($translated->fresh(), 'en'));

        $english = $this->customerMessage('Thanks');
        Translations::storeQuick($english, 'en', 'de', 'THANKS');
        Translations::store($english, 'en', 'en', null);
        $this->assertNull(Translations::get($english->fresh(), 'en'));
        $this->assertSame(['en'], \App\Ai\Summaries::data($english->fresh())['same'] ?? null);

        \App\Ai\Agents\ThreadTranslator::fake(fn () => ['translation' => '', 'same_language' => true, 'detected_language' => 'en']);
        $also = $this->customerMessage('Thank you');
        Translations::storeQuick($also, 'en', 'de', 'THANK YOU');
        Translations::translate($also->fresh(), 'en');
        $this->assertNull(Translations::get($also->fresh(), 'en'));
        $this->assertArrayNotHasKey('quick', \App\Ai\Summaries::data($also->fresh()));
    }

    /**
     * The AI failed or a limit stopped it: the quick translation stays, saying why the AI's isn't
     * there; the agent can still have the AI translate it.
     */
    public function testWhenTheAiCantTheQuickTranslationStays()
    {
        $thread = $this->customerMessage('Hallo?');
        Translations::storeQuick($thread, 'en', 'de', 'HALLO?');
        Translations::failed($thread->fresh(), 'en', new \RuntimeException('Service unavailable'));
        $thread = $thread->fresh();
        $this->assertSame('HALLO?', Translations::get($thread, 'en'));
        $message = $this->message($thread);
        $this->assertTrue($message['translation']['quick']);
        $this->assertFalse($message['isTranslating']);
        $this->assertStringStartsWith('The AI failed (Error occurred (ID:', $message['translation']['note']);
        $this->assertTrue(Translations::canForce($thread, $this->agent));

        // Over the mailbox's tokens (opening the conversation tries the AI again).
        Option::set('aiassistant.daily_tokens', 1);
        Option::$cache = [];
        \App\Ai\Usage::create(['mailbox_id' => $this->mailbox->id, 'feature' => 'summary', 'input_tokens' => 5]);
        $this->assertSame('This mailbox has used its AI tokens for today.', $this->message($thread->fresh())['translation']['note']);
    }

    /**
     * Links, email addresses, @names, #tags, emoji and code aren't translated (the model would change
     * them); nor is a reply's markup.
     */
    public function testWhatTheModelWouldChangeIsLeftOut()
    {
        $this->installModel('de', 'en');
        $this->installModel('en', 'de');

        $this->assertSame(
            "HALLO @casey, SIEHE https://example.org/order?id=1 👍🏽\nODER SCHREIBEN SIE AN help@example.org: `npm install` #dringend",
            QuickTranslation::text('de', 'en', "Hallo @casey, siehe https://example.org/order?id=1 👍🏽\noder schreiben Sie an help@example.org: `npm install` #dringend")
        );
        $this->assertSame('12345 🇩🇪', QuickTranslation::text('de', 'en', '12345 🇩🇪'), 'Nothing to translate.');
        $this->assertSame(
            '<p>HELLO <b>CASEY</b>,</p><p>SEE <a href="https://example.org">OUR PAGE</a> OR <code>npm install</code>.</p><pre>Keep me</pre>',
            QuickTranslation::html('en', 'de', '<p>Hello <b>Casey</b>,</p><p>see <a href="https://example.org">our page</a> or <code>npm install</code>.</p><pre>Keep me</pre>')
        );
    }

    /**
     * What's kept as written gets its text back: in the model's copy most like it (others lose their
     * element), with the space the model left out after an emoji. A translation that lost one isn't used.
     */
    public function testKeptPartsGetTheirTextBack()
    {
        $this->installModel('de', 'en');
        file_put_contents(Bergamot::folder('de', 'en').'/answers.json', json_encode([
            'Hallo <span data-keep="0">@casey</span>, <kbd data-keep="1">👍</kbd> danke' => 'Hello <span data-keep="0">Casey</span> <span data-keep="0">@kasey</span>,  <kbd data-keep="1">👍</kbd>thanks',
            'Siehe <span data-keep="0">https://example.org</span>' => 'See',
        ]));

        $this->assertSame('Hello Casey @casey, 👍 thanks', QuickTranslation::text('de', 'en', 'Hallo @casey, 👍 danke'));
        $this->expectExceptionMessage('The translation left out a part kept as written.');
        QuickTranslation::text('de', 'en', 'Siehe https://example.org');
    }

    /**
     * A reply's preview: the quick translation first, then the AI's as it's written; when the AI
     * can't translate, the quick one is still there to send. With the mailbox's "translated
     * automatically".
     */
    public function testAReplysPreviewShowsAQuickTranslationFirst()
    {
        $this->installModel('en', 'de');
        ReplyTranslator::fake([['translation' => '<p>Ich sehe nach.</p>', 'same_language' => false, 'note' => '']]);
        $events = $this->previewTranslation($this->conversation, ['html' => '<p>I will look into it.</p>']);
        $this->assertSame(['quick' => '<p>I WILL LOOK INTO IT.</p>'], $events[0]);
        $this->assertSame(['status' => 'ready', 'html' => '<p>Ich sehe nach.</p>'], end($events));

        ReplyTranslator::fake(function () {
            throw \Laravel\Ai\Exceptions\ProviderOverloadedException::forProvider('xai');
        });
        Option::set('aiassistant.mailbox_translation_note', [$this->mailbox->id => 1]);
        Option::$cache = [];
        $events = $this->previewTranslation($this->conversation, ['html' => '<p>Thanks!</p>']);
        $this->assertSame(['quick' => '<p>THANKS!</p><p><em>(TRANSLATED AUTOMATICALLY)</em></p>'], $events[0]);
        $this->assertSame('error', end($events)['status']);

        // Sent as any translation, what the agent wrote with it.
        $this->sendFromComposer($this->conversation->fresh(), ['bodyHtml' => $events[0]['quick'], 'aiTranslation' => ['html' => '<p>Thanks!</p>', 'language' => 'en']]);
        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('THANKS!', $reply->body);
        $this->assertSame('<p>Thanks!</p>', Translations::get($reply, 'en'));
    }

    /**
     * Without the model yet, a reply's preview has no quick translation; the model is downloaded for
     * the next. None when the agent doesn't write English.
     */
    public function testWithoutAModelAReplysPreviewAsksForIt()
    {
        Queue::fake();
        $this->assertNull(QuickTranslation::reply($this->conversation, '<p>I will look into it.</p>', $this->agent));
        Queue::assertPushed(QuickTranslationModel::class, fn ($job) => [$job->from, $job->to] == ['en', 'de']);

        $this->installModel('en', 'de');
        $this->installModel('nl', 'en');
        $dutch = $this->createUser(['locale' => 'nl']);
        $this->mailbox->users()->attach($dutch->id);
        $this->assertNull(QuickTranslation::reply($this->conversation, '<p>Ik kijk ernaar.</p>', $dutch));
        $this->assertSame('<p>I WILL LOOK INTO IT.</p>', QuickTranslation::reply($this->conversation, '<p>I will look into it.</p>', $this->agent));
    }

    /**
     * Models come from Mozilla's catalogue, downloaded when first needed (both ways once the
     * customer's language has a message), checked against their hashes; an earlier version goes.
     */
    public function testModelsAreDownloadedAndChecked()
    {
        $pack = fn ($version, $model) => ['version' => $version, 'files' => [
            'lex'   => ['m/lex.bin', hash('sha256', 'lex'), 3],
            'model' => ['m/'.$model.'.bin', hash('sha256', $model), strlen($model)],
            'vocab' => ['m/vocab.spm', hash('sha256', 'vocab'), 5],
        ]];
        Bergamot::$catalogue = ['de_en' => $pack('1.0', 'model'), 'en_de' => $pack('1.0', 'other')];
        foreach (['lex.bin' => 'lex', 'model.bin' => 'model', 'other.bin' => 'other', 'changed.bin' => 'not changed', 'vocab.spm' => 'vocab'] as $file => $content) {
            $this->downloads[Bergamot::CDN.'m/'.$file] = $content;
        }

        $thread = $this->customerMessage('Hallo?');
        (new QuickTranslate($this->conversation->id, 'en'))->handle();
        $this->assertSame('HALLO?', Translations::get($thread->fresh(), 'en'));
        $this->assertTrue(Bergamot::installed('en', 'de'), 'For the replies.');
        $folder = Bergamot::folder('de', 'en');
        $this->assertStringEndsWith('/translation/de_en-1.0-'.substr(hash('sha256', 'model'), 0, 12), $folder);
        $this->assertSame('model', file_get_contents($folder.'/model.bin'));
        $this->assertStringContainsString("vocabs: [vocab.spm, vocab.spm]\nshortlist: [lex.bin, false]\n", file_get_contents($folder.'/config.yml'));
        $size = 13 + filesize($folder.'/config.yml');
        $this->assertSame(['de_en' => $size, 'en_de' => $size], Bergamot::models());

        // A file that isn't what the catalogue says: not installed.
        Bergamot::$catalogue['de_en'] = $pack('1.1', 'changed');
        try {
            (new QuickTranslationModel('de', 'en'))->handle();
            $this->fail('Installed a model that does not match its hash.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('did not match its hash', $e->getMessage());
        }
        $this->assertFalse(Bergamot::installed('de', 'en'));
        $this->assertSame([], glob(Bergamot::folder('de', 'en').'/*.tmp'));

        // Not tried again for a while (a server that can't reach Mozilla).
        Bergamot::$catalogue['de_en'] = $pack('1.1', 'model');
        $sent = count(Http::recorded());
        try {
            (new QuickTranslationModel('de', 'en'))->handle();
            $this->fail('Downloaded again at once.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('failed recently', $e->getMessage());
        }
        Http::assertSentCount($sent);

        // A newer version: downloaded, the earlier one gone.
        $this->travel(Bergamot::RETRY_AFTER + 1)->seconds();
        QuickTranslationModel::dispatch('de', 'en');
        $this->assertTrue(Bergamot::installed('de', 'en'));
        $this->assertSame([Bergamot::folder('de', 'en')], glob(Bergamot::directory().'/de_en-*'));
    }

    /**
     * The worker: kept running for the next translation (at most two models), started again after
     * it fails, closed once unused.
     */
    public function testTheWorker()
    {
        foreach (['de_en', 'en_de', 'fr_en'] as $pair) {
            $this->installModel(...explode('_', $pair));
        }
        $this->assertSame(['EINS', 'ZWEI'], Bergamot::translate('de', 'en', ['eins', 'zwei']));
        Bergamot::translate('en', 'de', ['one']);
        Bergamot::translate('fr', 'en', ['un']);
        $workers = (new \ReflectionProperty(Bergamot::class, 'workers'))->getValue();
        $this->assertSame([Bergamot::folder('en', 'de'), Bergamot::folder('fr', 'en')], array_keys($workers));

        try {
            Bergamot::translate('fr', 'en', ['crash']);
            $this->fail('No error from a worker that stopped.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The translation worker stopped.', $e->getMessage());
        }
        $this->assertSame(['DEUX'], Bergamot::translate('fr', 'en', ['deux']));

        Bergamot::closeIdle(true);
        $this->assertSame([], (new \ReflectionProperty(Bergamot::class, 'workers'))->getValue());
        $this->expectExceptionMessage('is not installed');
        Bergamot::translate('nl', 'en', ['hallo']);
    }

    /**
     * The worker that ships, where a model has been downloaded on this machine
     * (storage/app/translation): German to English.
     */
    public function testTheRealWorker()
    {
        $real = base_path('storage/app/translation');
        Bergamot::$command = null;
        Bergamot::$directory = $real;
        $installed = Bergamot::installed('de', 'en') && !Bergamot::unavailable();
        $folder = Bergamot::folder('de', 'en');
        Bergamot::$directory = null;
        if (!$installed) {
            $this->markTestSkipped('No German to English model downloaded here.');
        }
        mkdir(Bergamot::directory(), 0755, true);
        symlink($folder, Bergamot::folder('de', 'en'));

        $this->assertSame(['Hello, where is my order?'], Bergamot::translate('de', 'en', ['Hallo, wo bleibt meine Bestellung?']));
    }

    public function testSystemStatusSaysWhetherThereAreQuickTranslations()
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);
        $row = function () use ($admin) {
            foreach ($this->systemStatus($admin)['sections'] as $section) {
                foreach ($section['rows'] ?? [] as $row) {
                    if ($row['label'] === 'Quick Translations (optional)') {
                        return $row;
                    }
                }
            }
            $this->fail('No Quick Translations row.');
        };

        $this->installModel('de', 'en');
        $this->assertSame(['text' => 'Available', 'title' => 'de → en'], $row()['check']);

        Bergamot::$command = false;
        $this->assertSame(['tone' => 'warning', 'text' => 'Not found'], $row()['badge']);
    }
}
