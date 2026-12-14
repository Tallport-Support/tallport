<?php

namespace Tests\Feature;

use App\Ai\Agents\MessageTranslator;
use App\AutoReply\ChannelMessages;
use App\Mailbox;
use App\MailboxAutoReply;
use App\Option;
use App\WebChat\WebChat;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A mailbox's greeting and auto reply, written once for all its channels, with a channel's own (or
 * none) on the same page (App\AutoReply\ChannelMessages, AutomaticMessages/*).
 */
class AutomaticMessagesTest extends FeatureTestCase
{
    use CallsJmap;

    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox([], ['name' => 'Forma']);
        WebChat::saveSettings($this->mailbox, ['enabled' => true, 'widget' => 'forma']);
        Option::$cache = [];
    }

    protected function version($language, $enabled)
    {
        $version = MailboxAutoReply::firstOrNew(['mailbox_id' => $this->mailbox->id, 'language' => $language]);
        $version->enabled = $enabled;
        $version->subject = 'Danke';
        $version->message = '<p>Danke.</p>';
        $version->save();
    }

    protected function url($page)
    {
        return route('mailboxes.'.$page, ['id' => $this->mailbox->getSlug()]);
    }

    /**
     * A page's messages as it has them (AutomaticMessages/get in its data), and its choices.
     */
    protected function page($page, $user = null)
    {
        $data = $this->mailboxesPage($this->actingAs($user ?: $this->admin)->get($this->url($page)));

        return [$data['messages']['list'][0] ?? null, $data['messageChoices']];
    }

    /**
     * Saves a page's messages (AutomaticMessages/set: greeting or autoReply): null, or why not (its SetError).
     */
    protected function save(array $patch, $user = null)
    {
        return $this->changeAutomaticMessages($user ?: $this->admin, $this->mailbox, $patch);
    }

    protected function translate(array $arguments)
    {
        return $this->result('AutomaticMessages/translate', ['mailboxId' => (string) $this->mailbox->id] + $arguments, $this->admin);
    }

    /**
     * Its rows under Automatic Messages, with their values; each page has the channels the
     * mailbox has (that can greet, for the greeting).
     */
    public function testPagesForTheChannelsTheMailboxHas()
    {
        $pages = collect($this->mailboxesPage($this->actingAs($this->admin)->get($this->url('general')))['settings']['pages'])->keyBy('label');
        $this->assertSame(['channels', 'messages', 'messages', null], [$pages['Nostr']['group'], $pages['Greeting']['group'], $pages['Auto Reply']['group'], $pages['AI']['group']]);
        $this->assertSame(['Tallport’s', 'Off'], [$pages['Greeting']['value'], $pages['Auto Reply']['value']]);

        $this->actingAs($this->admin)->get($this->url('auto_reply'))->assertSee('data-app-routes="mailbox:', false)->assertSee('<title>Auto Reply - ', false);
        [$messages, $choices] = $this->page('auto_reply');
        $this->assertSame(['id', 'autoReply', 'canTranslate'], array_keys($messages));
        $this->assertSame([false, true, false], [$messages['autoReply']['isEnabled'], $messages['autoReply']['hasSubject'], $messages['canTranslate']]);
        $this->assertSame([['email', 'Email', true, 'mailbox'], ['webchat', 'Website Chat', false, 'mailbox']],
            array_map(fn ($channel) => [$channel['key'], $channel['label'], $channel['isEmail'], $channel['mode']], $messages['autoReply']['channels']));
        $this->assertSame(['default' => ['subject' => 'Re: {%subject%}', 'message' => '', 'messageMarkdown' => null, 'isMarkdown' => true]], $messages['autoReply']['texts']);
        $this->assertSame(['default' => ''], $messages['autoReply']['channels'][1]['texts']);
        $this->assertContains(['code' => 'ja', 'name' => 'Japanese', 'option' => 'Japanese (日本語)'], $choices['languages']);
        $this->assertNotContains('user.', array_merge(...array_map(fn ($group) => array_map(fn ($var) => substr($var['name'], 0, 5), $group['vars']), $choices['editorVars'])));

        $this->actingAs($this->admin)->get($this->url('greeting'))->assertSee('data-app-routes="mailbox:', false)->assertSee('<title>Greeting - ', false);
        [$messages] = $this->page('greeting');
        $this->assertSame(['mode' => 'tallport', 'texts' => ['default' => ''], 'channels' => [['key' => 'webchat', 'label' => 'Website Chat', 'mode' => 'mailbox', 'texts' => ['default' => '']]]],
            $messages['greeting']);

        WebChat::saveSettings($this->mailbox, ['enabled' => false]);
        $this->assertSame([], $this->page('greeting')[0]['greeting']['channels']);
    }

    /**
     * The mailbox's greeting (Built-in, its own in languages, or none) and a channel's own, saved
     * as a whole: its own needs a text; languages left out go.
     */
    public function testGreeting()
    {
        $this->assertNull($this->save(['greeting' => ['mode' => 'own', 'texts' => ['default' => ' Hi there. ', 'nl' => 'Hallo daar.', 'tlh' => 'nuqneH'], 'channels' => ['webchat' => ['mode' => 'mailbox']]]]));
        $this->assertSame(['mode' => 'own', 'texts' => ['' => 'Hi there.', 'nl' => 'Hallo daar.']], ChannelMessages::settings($this->mailbox->fresh())['greeting']);
        $this->assertSame('Hallo daar.', ChannelMessages::greeting($this->mailbox->fresh(), 'webchat', 'nl-BE'));
        $this->assertSame(['default' => 'Hi there.', 'nl' => 'Hallo daar.'], $this->page('greeting')[0]['greeting']['texts']);

        // The website chat's own needs its Default, and every version a text.
        $refused = $this->save(['greeting' => ['channels' => ['webchat' => ['mode' => 'own', 'texts' => ['default' => ' ', 'de' => '']]]]]);
        $this->assertSame('invalidProperties', $refused['type']);
        $this->assertSame(['greeting/webchat/default', 'greeting/webchat/de'], array_keys($refused['messages']));
        $this->assertSame('mailbox', ChannelMessages::mode($this->mailbox->fresh(), 'webchat', 'greeting'));
        $this->assertNull($this->save(['greeting' => ['channels' => ['webchat' => ['mode' => 'own', 'texts' => ['default' => 'Welcome to the shop.']]]]]));
        $this->assertSame('Welcome to the shop.', ChannelMessages::greeting($this->mailbox->fresh(), 'webchat', 'nl'));
        $this->assertSame(['mode' => 'own', 'texts' => ['' => 'Hi there.', 'nl' => 'Hallo daar.']], ChannelMessages::settings($this->mailbox->fresh())['greeting'], 'Not given: as it was.');
        $rows = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.web_chat', ['id' => $this->mailbox->id])))['channel']['list'][0]['automaticMessages'];
        $this->assertSame([['Greeting', 'Its Own'], ['Auto Reply', 'The Mailbox’s']], array_map(fn ($row) => [$row['label'], $row['value']], $rows));

        // Off, Dutch removed; a channel the mailbox doesn't have, or that can't greet, is left out.
        $this->assertNull($this->save(['greeting' => ['mode' => 'off', 'texts' => ['default' => 'Hi there.'], 'channels' => ['webchat' => ['mode' => 'mailbox'], 'email' => ['mode' => 'own'], 'telegram' => ['mode' => 'own']]]]));
        $settings = ChannelMessages::settings($this->mailbox->fresh());
        $this->assertSame(['mode' => 'off', 'texts' => ['' => 'Hi there.']], $settings['greeting']);
        $this->assertSame(['webchat'], array_keys($settings['channels']));
        $this->assertSame('', ChannelMessages::greeting($this->mailbox->fresh(), 'webchat'));

        $this->assertSame('invalidProperties', $this->save(['greeting' => ['mode' => 'loud']])['type']);
        $this->assertSame('invalidProperties', $this->save(['greeting' => ['channels' => ['webchat' => ['mode' => 'loud']]]])['type']);
        $this->assertSame('invalidProperties', $this->save(['greeting' => [], 'colour' => 'red'])['type']);
    }

    /**
     * The mailbox's auto reply (its switch for all channels) and a channel's own: Email's with a
     * subject, a chat's plain text. While it's off, the mailbox's versions stay as they were.
     */
    public function testAutoReply()
    {
        $mailbox_texts = ['default' => ['subject' => 'Thanks', 'message' => '<p>We got it.</p>'], 'de' => ['subject' => 'Danke', 'message' => '<p>Erhalten.</p><script>alert(1)</script>']];
        $this->assertNull($this->save(['autoReply' => ['isEnabled' => true, 'texts' => $mailbox_texts]]));
        $version = MailboxAutoReply::where('mailbox_id', $this->mailbox->id)->where('language', 'de')->firstOrFail();
        $this->assertSame(['Danke', '<p>Erhalten.</p>', true], [$version->subject, $version->message, (bool) $version->enabled]);

        // Every version needs a subject (when the mailbox has email) and a message.
        $refused = $this->save(['autoReply' => ['isEnabled' => true, 'texts' => ['default' => ['subject' => '', 'message' => '<p> </p>']]]]);
        $this->assertSame(['autoReply/mailbox/default/subject', 'autoReply/mailbox/default'], array_keys($refused['messages']));
        $this->assertSame(['autoReply/mailbox/default/subject'], array_keys($this->save(['autoReply' => ['texts' => ['default' => ['subject' => str_repeat('a', 129), 'message' => 'x']]]])['messages']));

        $own = [
            'email'   => ['mode' => 'own', 'texts' => ['default' => ['subject' => 'Re: {%subject%}', 'messageMarkdown' => 'Your email **arrived**.']]],
            'webchat' => ['mode' => 'own', 'texts' => ['default' => ' ']],
        ];
        $mailbox_texts = ['default' => $mailbox_texts['default']];
        $this->assertSame(['autoReply/webchat/default'], array_keys($this->save(['autoReply' => ['isEnabled' => true, 'texts' => $mailbox_texts, 'channels' => $own]])['messages']));
        $own['webchat']['texts']['default'] = "Thanks!\nWe reply within the hour.";
        $this->assertNull($this->save(['autoReply' => ['isEnabled' => true, 'texts' => $mailbox_texts, 'channels' => $own]]));
        $this->assertSame(0, MailboxAutoReply::where('mailbox_id', $this->mailbox->id)->count(), 'Not sent: removed.');
        $channels = ChannelMessages::settings($this->mailbox->fresh())['channels'];
        $this->assertSame(['subject' => 'Re: {%subject%}', 'message_markdown' => 'Your email **arrived**.'], array_intersect_key($channels['email']['auto_reply']['texts'][''], ['subject' => 1, 'message_markdown' => 1]));
        $this->assertStringContainsString('<strong>arrived</strong>', $channels['email']['auto_reply']['texts']['']['message']);
        $this->assertSame(['' => "Thanks!\nWe reply within the hour."], $channels['webchat']['auto_reply']['texts']);
        $this->assertTrue($this->page('auto_reply')[0]['autoReply']['channels'][0]['texts']['default']['isMarkdown']);

        // Off: the channels' choices saved, nothing required, the mailbox's texts as they were.
        $this->assertNull($this->save(['autoReply' => ['isEnabled' => false, 'texts' => ['default' => ['subject' => '', 'message' => '']], 'channels' => [
            'email' => ['mode' => 'off'], 'webchat' => ['mode' => 'own', 'texts' => ['default' => '']],
        ]]]));
        $mailbox = $this->mailbox->fresh();
        $this->assertFalse((bool) $mailbox->auto_reply_enabled);
        $this->assertSame(['Thanks', '<p>We got it.</p>'], [$mailbox->auto_reply_subject, $mailbox->auto_reply_message]);
        $this->assertSame(['off', 'own'], [ChannelMessages::mode($mailbox, 'email', 'auto_reply'), ChannelMessages::mode($mailbox, 'webchat', 'auto_reply')]);
        $this->assertSame('<p>We got it.</p>', $this->page('auto_reply')[0]['autoReply']['texts']['default']['message']);

        $this->assertSame('invalidProperties', $this->save(['autoReply' => ['isEnabled' => 'yes']])['type']);
        $this->assertSame('invalidProperties', $this->save(['autoReply' => ['mode' => 'own']])['type']);
    }

    /**
     * Without email, the mailbox's auto reply has no subjects: they stay as they are.
     */
    public function testAutoReplyWithoutEmail()
    {
        $this->mailbox->email = null;
        $this->mailbox->auto_reply_subject = 'Thanks';
        $this->mailbox->save();
        $this->assertFalse($this->page('auto_reply')[0]['autoReply']['hasSubject']);

        $this->assertNull($this->save(['autoReply' => ['isEnabled' => true, 'texts' => ['default' => ['message' => '<p>We got it.</p>'], 'de' => ['message' => '<p>Erhalten.</p>']]]]));
        $this->assertSame(['Thanks', '<p>We got it.</p>'], [$this->mailbox->fresh()->auto_reply_subject, $this->mailbox->fresh()->auto_reply_message]);
        $this->assertSame('Thanks', MailboxAutoReply::where('mailbox_id', $this->mailbox->id)->where('language', 'de')->value('subject'));
    }

    /**
     * Only for those who may change the mailbox's auto reply.
     */
    public function testOnlyWithThePermission()
    {
        $agent = $this->createUser();
        $this->mailbox->users()->attach($agent->id);
        $this->actingAs($agent)->get($this->url('auto_reply'))->assertForbidden();
        $this->assertSame([], $this->result('AutomaticMessages/get', ['ids' => [(string) $this->mailbox->id]], $agent)['list']);
        $this->assertSame('notFound', $this->save(['greeting' => ['mode' => 'off']], $agent)['type']);
        $this->assertSame('forbidden', $this->failure('AutomaticMessages/translate', ['mailboxId' => (string) $this->mailbox->id, 'message' => 'Hi', 'format' => 'text', 'languages' => ['de']], $agent));
        $this->assertSame('tallport', ChannelMessages::settings($this->mailbox->fresh())['greeting']['mode']);
    }

    /**
     * Email's own auto reply: its subject and message, in place of the mailbox's; none for None.
     */
    public function testEmailsOwnAutoReply()
    {
        $this->mailbox->auto_reply_enabled = true;
        $this->mailbox->auto_reply_subject = 'Thanks';
        $this->mailbox->auto_reply_message = '<p>We got it.</p>';
        $this->mailbox->save();
        $own = fn ($mode, $texts = []) => ChannelMessages::saveSettings($this->mailbox, ['greeting' => ['mode' => 'tallport', 'texts' => []], 'channels' => ['email' => ['auto_reply' => ['mode' => $mode, 'texts' => $texts]]]]);

        $own('own', ['' => ['subject' => 'Your email: {%subject%}', 'message' => '<p>Your email arrived.</p>']]);
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Order']));
        $email = $this->sentEmailsTo('casey@customer.example.org')[0];
        $this->assertSame('Your email: Order', $email->getSubject());
        $this->assertStringContainsString('Your email arrived.', $email->getBody());

        $own('off');
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'dana@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Order']));
        $this->assertSame([], $this->sentEmailsTo('dana@customer.example.org'));
    }

    /**
     * Translate from Default, with the AI Assistant: a group's default text (an email's with its
     * subject) in other languages, for the page to fill in.
     */
    public function testTranslateFromDefault()
    {
        $data = ['message' => "Thanks, {%customer.firstName%}.\n\nWe reply **soon**.", 'subject' => 'Thanks', 'format' => 'markdown', 'languages' => ['de']];
        $this->assertSame(['translations' => null, 'error' => 'The AI Assistant isn’t available for this mailbox.'], $this->translate($data));

        Option::set('aiassistant.api_key', encrypt('sk-test'));
        MessageTranslator::fake([['message' => "Danke, {%customer.firstName%}.\n\nWir antworten **bald**.", 'subject' => 'Danke']]);
        $this->assertSame(['translations' => ['de' => ['message' => "Danke, {%customer.firstName%}.\n\nWir antworten **bald**.", 'subject' => 'Danke']], 'error' => null], $this->translate($data));
        MessageTranslator::assertPrompted(fn ($prompt) => $prompt->agent->language == 'de' && $prompt->agent->format == 'markdown' && str_contains($prompt->prompt, 'We reply **soon**.'));

        $this->assertSame('invalidArguments', $this->failure('AutomaticMessages/translate', ['mailboxId' => (string) $this->mailbox->id, 'languages' => ['tlh']] + $data, $this->admin));
        $this->assertTrue($this->page('auto_reply')[0]['canTranslate']);

        MessageTranslator::fake(fn () => throw new \RuntimeException('Overloaded'));
        $this->assertSame(['translations' => null, 'error' => 'The translation failed. Try again later.'], $this->translate($data));
    }

    /**
     * A line break the model wrote as the characters "\r\n" (the message reaches it as a JSON
     * string) is a line break again; a default with those characters keeps them.
     */
    public function testTranslateFromDefaultKeepsLineBreaks()
    {
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        MessageTranslator::fake([
            ['message' => '<p>接続が遅い場合：</p>\r\n\r\n<p>カレンダー：</p>', 'subject' => 'ありがとう'],
            ['message' => '<p>Pfad: C:\new</p>'],
        ]);

        $this->assertSame(['ja' => ['message' => "<p>接続が遅い場合：</p>\n\n<p>カレンダー：</p>", 'subject' => 'ありがとう']],
            $this->translate(['message' => "<p>Slow connections:</p>\r\n\r\n<p>Calendar:</p>", 'subject' => 'Thanks', 'format' => 'html', 'languages' => ['ja']])['translations']);
        $this->assertSame(['de' => ['message' => '<p>Pfad: C:\new</p>']], $this->translate(['message' => '<p>Path: C:\new</p>', 'format' => 'html', 'languages' => ['de']])['translations']);
    }

    /**
     * Each channel as before: the website chat's greeting becomes the mailbox's; Telegram's Start
     * text its own greeting; Nostr's auto reply its own (the switch on, Email's none, when the
     * mailbox's was off); Matrix none of either. Versions that were off go.
     */
    public function testMigrationKeepsEachChannelAsItWas()
    {
        WebChat::saveSettings($this->mailbox, ['greeting_mode' => 'custom', 'greeting' => 'Welcome!', 'greetings' => ['nl' => 'Welkom!']]);
        \App\Telegram\Telegram::saveSettings($this->mailbox, ['enabled' => true, 'token' => '1:T', 'auto_reply' => 'Hi from the bot.', 'auto_replies' => ['de' => 'Hallo vom Bot.']]);
        $nostr = \App\Nostr\NostrMailbox::forMailbox($this->mailbox->id);
        $nostr->enabled = true;
        $nostr->auto_reply_enabled = true;
        $nostr->auto_reply_text = ' We will answer soon. ';
        $nostr->save();
        \App\Matrix\MatrixMailbox::create(['mailbox_id' => $this->mailbox->id, 'active_mailbox_id' => $this->mailbox->id, 'homeserver' => 'https://matrix.example.org',
            'user_id' => '@support:example.org', 'user_hash' => hash('sha256', '@support:example.org'), 'device_id' => 'TALLPORT', 'status' => 'ready', 'credentials' => []]);
        $this->version('de', true);
        $this->version('fr', false);

        require_once database_path('migrations/2026_12_01_010101_mailbox_auto_reply_for_all_channels.php');
        (new \MailboxAutoReplyForAllChannels())->up();

        $mailbox = Mailbox::find($this->mailbox->id);
        $settings = ChannelMessages::settings($mailbox);
        $this->assertSame(['mode' => 'own', 'texts' => ['' => 'Welcome!', 'nl' => 'Welkom!']], $settings['greeting']);
        $this->assertSame(['mode' => 'own', 'texts' => ['' => 'Hi from the bot.', 'de' => 'Hallo vom Bot.']], $settings['channels']['telegram']['greeting']);
        $this->assertSame(['mode' => 'own', 'texts' => ['' => 'We will answer soon.']], $settings['channels']['nostr']['auto_reply']);
        $this->assertTrue((bool) $mailbox->auto_reply_enabled);
        foreach (['email' => 'auto_reply', 'webchat' => 'auto_reply', 'telegram' => 'auto_reply', 'matrix' => 'auto_reply'] as $key => $kind) {
            $this->assertSame('off', ChannelMessages::mode($mailbox, $key, $kind), $key);
        }
        $this->assertSame('off', ChannelMessages::mode($mailbox, 'matrix', 'greeting'));
        $this->assertSame(['de'], MailboxAutoReply::where('mailbox_id', $mailbox->id)->pluck('language')->all());
    }
}
