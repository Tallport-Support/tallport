<?php

namespace Tests\Feature;

use App\Ai\Agents\ReplyTranslator;
use App\Ai\Agents\ThreadTranslator;
use App\Ai\ChatTranslation;
use App\Ai\Settings;
use App\Ai\Translations;
use App\Conversation;
use App\Jobs\SendNotificationToUsers;
use App\Option;
use App\Telegram\Telegram;
use App\Thread;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * Email conversations translated both ways (App\Ai\ChatTranslation, the mailbox's Translate
 * Emails): the agent reads and writes in their own language; a reply goes out in the
 * customer's language after a preview, or as written. Forwards and notes stay as written.
 */
class EmailTranslationTest extends FeatureTestCase
{
    use ComposesReplies;

    protected $agent;
    protected $mailbox;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Http::fake();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        $this->mailbox->signature = '<p>Kind regards, Support</p>';
        $this->mailbox->save();
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.translation_language', 'en');
        Option::set('aiassistant.mailbox_email_translation', [$this->mailbox->id => 1]);
        Option::$cache = [];
        ThreadTranslator::fake(fn () => ['translation' => 'Where is my order?', 'same_language' => false, 'detected_language' => 'nl']);

        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Bestelling', 'body' => 'Waar blijft mijn bestelling?',
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
    }

    /**
     * Whether a reply goes out translated now (the composer's translation.needed).
     */
    protected function translated()
    {
        return (bool) ($this->composerFor($this->conversation->fresh())['translation']['needed'] ?? false);
    }

    protected function preview(array $posted)
    {
        return $this->translationOutcome($this->conversation, $posted);
    }

    protected function send(array $message)
    {
        return $this->sendFromComposer($this->conversation->fresh(), $message);
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function setCustomerLanguage($language, array $languages = [])
    {
        $customer = $this->conversation->customer;
        $customer->language = $language;
        $customer->languages = $languages ?: null;
        $customer->save();
    }

    public function testTheMailboxSwitch()
    {
        $admin = $this->createUser(['role' => \App\User::ROLE_ADMIN]);
        $page = route('mailboxes.ai', ['id' => $this->mailbox->id]);
        Option::set('aiassistant.mailbox_email_translation', []);
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => Settings::FEATURES]);
        Option::$cache = [];
        $this->assertSame('Off', Settings::mailboxSummary($this->mailbox));

        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSeeInOrder(['Translation', 'Translate Chats', 'Translate Emails', 'Email conversations, both ways', 'Mark Translated Replies', 'Replies sent translated end with'], false);

        // Emails alone: the note goes with them.
        $this->postForm($admin, route('mailboxes.ai.save', ['id' => $this->mailbox->id]), ['email_translation' => 1, 'translation_note' => 1])->assertRedirect($page);
        Option::$cache = [];
        $this->assertTrue(Settings::emailTranslation($this->mailbox));
        $this->assertFalse(Settings::chatTranslation($this->mailbox));
        $this->assertTrue(Settings::translationNote($this->mailbox));
        $this->assertStringStartsWith('On', Settings::mailboxSummary($this->mailbox));

        $this->postForm($admin, route('mailboxes.ai.save', ['id' => $this->mailbox->id]), []);
        Option::$cache = [];
        $this->assertFalse(Settings::emailTranslation($this->mailbox));
        $this->assertTrue(Settings::translationNote($this->mailbox), 'Kept while its control is off.');
    }

    /**
     * A reply: its translation for a look, then emailed in the customer's language with the
     * status the agent chose; the agent's text kept beside it. Only the reply's text is
     * translated: the signature and subject go as they are.
     */
    public function testAReplyGoesOutTranslatedWithTheChosenStatus()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake([['translation' => '<p>Ik zoek het voor u uit.</p>', 'same_language' => false, 'note' => '']]);

        $this->assertSame(['language' => 'nl', 'name' => 'Dutch', 'needed' => true], $this->composerFor($this->conversation)['translation']);
        $preview = $this->preview(['html' => '<p>I will look into it.</p>']);
        $this->assertSame(['status' => 'ready', 'html' => '<p>Ik zoek het voor u uit.</p>'], $preview);
        ReplyTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Waar blijft mijn bestelling?') && str_contains($prompt->prompt, 'I will look into it.')
            && !str_contains($prompt->prompt, 'Kind regards'));
        $this->assertCount(0, $this->sentEmailsTo('casey@customer.example.org'));

        $this->send(['bodyHtml' => $preview['html'], 'aiTranslation' => ['html' => '<p>I will look into it.</p>', 'language' => 'en'], 'status' => Conversation::STATUS_PENDING]);

        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('Ik zoek het voor u uit.', $reply->body);
        $this->assertSame('<p>I will look into it.</p>', Translations::get($reply, 'en'));
        $this->assertSame(Conversation::STATUS_PENDING, $this->conversation->fresh()->status);

        $emails = $this->sentEmailsTo('casey@customer.example.org');
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('Ik zoek het voor u uit.', $emails[0]->getBody());
        $this->assertStringContainsString('Kind regards, Support', $emails[0]->getBody());
        $this->assertStringNotContainsString('I will look into it.', $emails[0]->getBody());
        $this->assertStringContainsString('Bestelling', $emails[0]->getSubject());
    }

    /**
     * A reply sent translated shows as the agent wrote it, its formatting and pictures too.
     */
    public function testAReplySentTranslatedShowsItsPicturesAsWritten()
    {
        $this->setCustomerLanguage('nl');
        $this->agent->markdown_replies = true;
        $this->agent->save();
        $attachment = \App\Attachment::create('screen.png', 'image/png', \App\Attachment::TYPE_IMAGE, 'PNGDATA', null, true, null, $this->agent->id);
        $markdown = "See **this**:\n\n![screen.png](".$attachment->url().')';
        ReplyTranslator::fake([['translation' => '<p>Zie <strong>dit</strong>:</p><p><img src="'.e($attachment->url()).'" alt="screen.png" /></p>', 'same_language' => false, 'note' => '']]);

        $preview = $this->preview(['markdown' => $markdown]);
        ReplyTranslator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'See <strong>this</strong>'));
        $this->send([
            'bodyHtml'    => $preview['html'], 'aiTranslation' => ['markdown' => $markdown, 'language' => 'en'],
            'attachments' => [['id' => encrypt($attachment->id), 'embed' => true]],
        ]);

        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $message = $this->paneMessage($this->actingAs($this->agent)->followingRedirects()->get($this->conversation->url()), $reply->id);
        // The picture right after the text, a thumbnail; what the customer got folded beside it.
        $this->assertMatchesRegularExpression('#See <strong>this</strong>:</p>\s*<p><a class="f-message__image attachment-link"[^>]*data-attachment-id="'.$attachment->id.'"#', $message['translation']['html']);
        $this->assertSame(['written', 'Dutch'], [$message['translation']['mode'], $message['translation']['otherLanguageName']], 'Sent to the customer in Dutch:');
        $this->assertStringContainsString('Zie <strong>dit</strong>', $message['bodyHtml']);
    }

    /**
     * A saved reply that isn't translated (Don't Translate: one in several languages) goes as
     * written, with the agent's words around it too; changed, it's translated as any reply.
     */
    public function testASavedReplyInSeveralLanguagesGoesAsWritten()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake(fn () => ['translation' => '<p>Vertaald</p>', 'same_language' => false, 'note' => '']);
        $saved_reply = new \App\SavedReply();
        $saved_reply->mailbox_id = $this->mailbox->id;
        $saved_reply->name = 'Opening Hours';
        $saved_reply->text = '<p>We are open from 9 to 5, {%customer.firstName%}.</p><p>Wij zijn open van 9 tot 5.</p><p>Wir haben von 9 bis 17 Uhr geöffnet.</p>';
        $saved_reply->as_written = true;
        $saved_reply->save();
        // As the editor has it: filled in, its formatting its own.
        $inserted = "<p>Hi Casey,</p>\n<p>We are open from 9 to 5, Casey.</p>\n<p>Wij zijn open van 9 tot 5.</p>\n<p>Wir haben von 9 bis 17&nbsp;Uhr geöffnet.</p>";

        $id = (string) $saved_reply->id;
        $this->assertSame(['status' => 'same'], $this->preview(['html' => $inserted, 'savedReplyId' => $id]));
        ReplyTranslator::assertNeverPrompted();

        // Changed: translated.
        $this->assertSame('ready', $this->preview(['html' => '<p>We are open from 9 to 6, Casey.</p><p>Wij zijn open van 9 tot 5.</p>', 'savedReplyId' => $id])['status']);
        $saved_reply->as_written = false;
        $saved_reply->save();
        $this->assertSame('ready', $this->preview(['html' => $inserted, 'savedReplyId' => $id])['status']);

        // Sent as written, as the composer does on "same".
        $this->send(['bodyHtml' => $inserted, 'savedReplyId' => $id, 'asWritten' => true]);
        $this->assertStringContainsString('Wir haben von 9 bis 17', $this->sentEmailsTo('casey@customer.example.org')[0]->getBody());
    }

    /**
     * The AI unavailable: nothing is sent until the agent sends it as written, with their status.
     */
    public function testWhenTheAiFailsTheReplyCanBeSentAsWritten()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake(function () {
            throw new \RuntimeException('Service unavailable');
        });
        $this->assertSame('error', $this->preview(['html' => '<p>I will look into it.</p>'])['status']);
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        $this->send(['bodyHtml' => '<p>I will look into it.</p>', 'asWritten' => true, 'status' => Conversation::STATUS_CLOSED]);
        $reply = $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('I will look into it.', $reply->body);
        $this->assertNull(Translations::get($reply, 'en'));
        $this->assertSame(Conversation::STATUS_CLOSED, $this->conversation->fresh()->status);
    }

    public function testForwardsAndNotesAreNotTranslated()
    {
        $this->setCustomerLanguage('nl');

        ReplyTranslator::fake()->preventStrayPrompts();

        // Sent as written (the composer previews a reply's translation only).
        $this->send(['kind' => 'forward', 'to' => ['repairs@vendor.example.org'], 'bodyHtml' => '<p>Please check this.</p>']);
        $this->send(['kind' => 'note', 'bodyHtml' => '<p>Internal</p>']);
        $this->assertStringContainsString('Please check this.', $this->sentEmailsTo('repairs@vendor.example.org')[0]->getBody());
        $this->assertSame('<p>Internal</p>', $this->conversation->threads()->where('type', Thread::TYPE_NOTE)->orderBy('id', 'desc')->value('body'), 'A forward is a note too.');
        ReplyTranslator::assertNeverPrompted();
    }

    /**
     * Not translated when the customer reads the agent's language, or theirs is unknown.
     */
    public function testNotTranslatedWhenTheCustomerReadsTheAgentsLanguage()
    {
        $this->setCustomerLanguage('nl', ['en']);
        $this->assertFalse($this->translated());
        $this->setCustomerLanguage('en');
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->setCustomerLanguage(null);
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->assertFalse($this->translated());
    }

    /**
     * The chat switch translates chats only, the email switch emails only.
     */
    public function testEachSwitchTranslatesItsOwnConversations()
    {
        $this->setCustomerLanguage('nl');
        $chat = Conversation::find($this->conversation->id)->replicate();
        $chat->channel = Telegram::CHANNEL;
        $chat->save();

        $this->assertTrue(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->assertFalse(ChatTranslation::needed($chat, $this->agent));

        Option::set('aiassistant.mailbox_email_translation', []);
        Option::set('aiassistant.mailbox_chat_translation', [$this->mailbox->id => 1]);
        Option::$cache = [];
        $this->assertFalse(ChatTranslation::needed($this->conversation->fresh(), $this->agent));
        $this->assertTrue(ChatTranslation::needed($chat, $this->agent));
        $this->assertFalse($this->translated());
    }

    /**
     * The customer's language is set in the conversation's inspector (public/js/app/inspector.js) by
     * agents who may edit the customer; an open composer's next preview is in it.
     */
    public function testTheSidebarSetsTheCustomersLanguage()
    {
        $this->setCustomerLanguage('nl', ['de']);
        $pane = $this->paneData($this->actingAs($this->agent)->get($this->conversation->url())->assertOk());
        $this->assertTrue($pane['details']['isTranslated']);
        $this->assertSame(['nl', ['de']], [$pane['customer']['language'], $pane['customer']['languages']]);

        $this->postAjax($this->agent, '/customers/ajax', ['action' => 'set_language', 'customer_id' => $this->conversation->customer_id, 'language' => 'ja'])->assertJson(['status' => 'success']);
        $this->assertSame('ja', $this->conversation->customer->fresh()->language);
        $this->assertSame(['de'], $this->conversation->customer->fresh()->languages, 'Those they read besides are kept.');
        $this->postAjax($this->agent, '/customers/ajax', ['action' => 'set_language', 'customer_id' => $this->conversation->customer_id, 'language' => 'klingon'])->assertJson(['status' => 'error']);
        $this->assertSame('ja', $this->conversation->customer->fresh()->language);
        // An agent without access to the customer can't.
        config(['app.limit_user_customer_visibility' => true]);
        $this->postAjax($this->createUser(), '/customers/ajax', ['action' => 'set_language', 'customer_id' => $this->conversation->customer_id, 'language' => 'fr'])->assertJson(['status' => 'error']);
        $this->assertSame('ja', $this->conversation->customer->fresh()->language);
        config(['app.limit_user_customer_visibility' => false]);

        // An open composer's next preview is in it (it drops one in the language before, and reads Composer/get again).
        $this->assertSame('Japanese', $this->composerFor($this->conversation)['translation']['name']);
        $this->postAjax($this->agent, '/customers/ajax', ['action' => 'set_language', 'customer_id' => $this->conversation->customer_id, 'language' => 'en'])->assertJson(['status' => 'success']);
        $this->assertFalse($this->translated());

        // Detect Automatically: none until their next message says.
        $this->postAjax($this->agent, '/customers/ajax', ['action' => 'set_language', 'customer_id' => $this->conversation->customer_id, 'language' => ''])->assertJson(['status' => 'success']);
        $this->assertNull($this->conversation->customer->fresh()->language);
        $translated = fn () => $this->paneData($this->actingAs($this->agent)->get($this->conversation->url()))['details']['isTranslated'];
        $this->assertTrue($translated());

        // Without AI set up: no select.
        Option::set('aiassistant.api_key', '');
        Option::$cache = [];
        $this->assertFalse($translated());
    }

    /**
     * Customer emails are translated for reading with email translation on (the mailbox's
     * Translations feature off), one message at a time, not as a chat's batch.
     */
    protected function notify()
    {
        $conversation = $this->conversation->fresh();
        (new SendNotificationToUsers(collect([$this->agent]), $conversation, $conversation->getThreads()))->withFakeQueueInteractions()->handle();
    }

    /**
     * A notification email shows the messages as the agent reads them on the page: a customer's
     * translated, saying from which language; a reply as written, saying in which it was sent.
     */
    public function testNotificationsShowMessagesAsTheAgentReadsThem()
    {
        $this->setCustomerLanguage('nl');
        ReplyTranslator::fake([['translation' => '<p>Ik zoek het voor u uit.</p>', 'same_language' => false, 'note' => '']]);
        $preview = $this->preview(['html' => '<p>I will look into it.</p>']);
        $this->send(['bodyHtml' => $preview['html'], 'aiTranslation' => ['html' => '<p>I will look into it.</p>', 'language' => 'en'], 'status' => Conversation::STATUS_PENDING]);
        $this->captured_mail->flush();

        $this->notify();

        $email = $this->sentEmailsTo($this->agent->email)[0];
        foreach ([$email->getBody(), $email->getTextBody()] as $body) {
            $this->assertMatchesRegularExpression('/I will look into it\..*Sent to the customer in Dutch.*Where is my order\?.*Translated from Dutch/s', $body);
            $this->assertStringNotContainsString('Ik zoek het voor u uit.', $body);
            $this->assertStringNotContainsString('Waar blijft mijn bestelling?', $body);
        }
    }

    /**
     * A customer's message still being translated: its notification waits (as a new job, a
     * moment later), for a minute after the message at most, then shows it as written.
     */
    public function testANotificationWaitsForItsMessagesTranslation()
    {
        $thread = Thread::create($this->conversation, Thread::TYPE_CUSTOMER, 'Is er al nieuws?', [
            'customer_id' => $this->conversation->customer_id, 'source_via' => Thread::PERSON_CUSTOMER, 'source_type' => Thread::SOURCE_TYPE_EMAIL,
        ]);
        $this->captured_mail->flush();
        \Illuminate\Support\Facades\Queue::fake();

        $this->notify();

        \Illuminate\Support\Facades\Queue::assertPushed(SendNotificationToUsers::class, fn ($job) => $job->delay > now());
        $this->assertCount(0, $this->sentEmailsTo($this->agent->email));

        $thread->created_at = now()->subSeconds(SendNotificationToUsers::TRANSLATION_WAIT + 1);
        $thread->save();
        $this->notify();

        $this->assertStringContainsString('Is er al nieuws?', $this->sentEmailsTo($this->agent->email)[0]->getBody());
        \Illuminate\Support\Facades\Queue::assertPushed(SendNotificationToUsers::class, 1);
    }

    public function testIncomingEmailsAreTranslatedForReading()
    {
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['translations']]);
        Option::$cache = [];
        $thread = $this->conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $this->assertTrue(Translations::isWanted($thread));

        \Illuminate\Support\Facades\Queue::fake();
        \App\Jobs\AiTranslateThread::request($thread, 'de');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AiTranslateThread::class);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\AiTranslateChat::class);

        Option::set('aiassistant.mailbox_email_translation', []);
        Option::$cache = [];
        $this->assertFalse(Translations::isWanted($thread->fresh()));
    }
}
