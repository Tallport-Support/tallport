<?php

namespace Tests\Feature;

use App\KbArticle;
use App\Mailbox;
use App\MailboxAutoReply;
use App\Misc\Markdown;
use App\Option;
use App\SavedReply;
use App\Workflow;
use Tests\FeatureTestCase;

/**
 * Saved replies, signatures, auto replies, knowledge base articles, workflows' texts and
 * branding are written in Markdown and stored as written; the HTML next to it is rendered
 * from it. Texts written in rich text before stay so until rewritten.
 */
class MarkdownTextsTest extends FeatureTestCase
{
    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox([$this->admin], ['name' => 'Support']);
    }

    protected function postForm($uri, array $data, array $headers = [])
    {
        \Session::start();

        return $this->actingAs($this->admin)->post($uri, array_merge(['_token' => csrf_token()], $data), $headers);
    }

    public function testEditorNamesTheFieldByItsFormat()
    {
        $this->assertSame(Markdown::fromInput(['text_markdown' => '**Hi**'], 'text'), ["<p><strong>Hi</strong></p>", '**Hi**']);
        $this->assertSame(Markdown::fromInput(['text' => '<b>Hi</b>'], 'text'), ['<b>Hi</b>', null]);
        $this->assertNull(Markdown::fromInput([], 'text'));
        // Stored with plain line breaks, as forms send them or not.
        $this->assertSame("a\nb", Markdown::fromInput(['text_markdown' => "a\r\nb"], 'text')[1]);
        $this->assertTrue(Markdown::isMarkdown(null, '<p>&nbsp;</p>'));
        $this->assertFalse(Markdown::isMarkdown(null, '<p>Hi</p>'));
        $this->assertTrue(Markdown::isMarkdown('', '<p>Hi</p>'));
    }

    public function testSavedReplies()
    {
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, [
            'name' => 'Thanks', 'textMarkdown' => "Hi {%customer.firstName%},\r\n**thanks** & <i>bye</i>",
        ]));
        $saved_reply = SavedReply::where('name', 'Thanks')->first();
        $this->assertSame("Hi {%customer.firstName%},\n**thanks** & <i>bye</i>", $saved_reply->text_markdown);
        $this->assertSame("<p>Hi {%customer.firstName%},<br />\n<strong>thanks</strong> &amp; bye</p>", $saved_reply->text);

        // Inserted as written, the variables filled in; the HTML for a rich text reply.
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Ann & Co <ann@example.com>', 'to' => $this->mailbox->email, 'subject' => 'Order']));
        $conversation = \App\Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $conversation->customer->first_name = 'Ann & Co';
        $conversation->customer->save();
        $response = $this->postAjax($this->admin, route('saved_replies.ajax'), [
            'action' => 'get', 'saved_reply_id' => $saved_reply->id, 'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id,
        ])->json();
        $this->assertSame("Hi Ann & Co,\n**thanks** & <i>bye</i>", $response['markdown']);
        $this->assertStringContainsString('Hi Ann &amp; Co,', $response['text']);

        // Written in rich text before: edited and inserted as such.
        $saved_reply->text_markdown = null;
        $saved_reply->text = '<p style="color:red">Red</p>';
        $saved_reply->save();
        // ...with Switch to Markdown on its page (js/app/savedreplies.js).
        $page = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.saved_replies.edit', ['id' => $this->mailbox->id, 'saved_reply_id' => $saved_reply->id])));
        $this->assertSame([false, '<p style="color:red">Red</p>', null], [$page['savedReply']['list'][0]['isMarkdown'], $page['savedReply']['list'][0]['text'], $page['savedReply']['list'][0]['textMarkdown']]);
        $this->assertSame('Switch to Markdown', $page['labels']['switch_markdown']);
        $this->assertNull($this->postAjax($this->admin, route('saved_replies.ajax'), [
            'action' => 'get', 'saved_reply_id' => $saved_reply->id, 'mailbox_id' => $this->mailbox->id,
        ])->json('markdown'));

        // Switched and saved: Markdown from then on.
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Thanks', 'textMarkdown' => '**Red**'], $saved_reply->id));
        $this->assertSame(['**Red**', '<p><strong>Red</strong></p>'], [$saved_reply->fresh()->text_markdown, $saved_reply->fresh()->text]);
        $page = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.saved_replies.edit', ['id' => $this->mailbox->id, 'saved_reply_id' => $saved_reply->id])));
        $this->assertTrue($page['savedReply']['list'][0]['isMarkdown']);
        // Rich text again: as written.
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['text' => '<p>Rich</p>', 'textMarkdown' => null], $saved_reply->id));
        $this->assertSame([null, '<p>Rich</p>'], [$saved_reply->fresh()->text_markdown, $saved_reply->fresh()->text]);
    }

    public function testSignature()
    {
        // Someone who may change the signature only.
        $this->admin = $this->createUser();
        $this->mailbox->users()->attach($this->admin->id, ['access' => json_encode([Mailbox::ACCESS_PERM_SIGNATURE])]);
        // A new mailbox's signature is Markdown.
        $this->assertSame(Mailbox::DEFAULT_SIGNATURE, Markdown::toHtml(Mailbox::DEFAULT_SIGNATURE_MARKDOWN));
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => $this->mailbox->id])))['email'];
        $this->assertSame(Mailbox::DEFAULT_SIGNATURE_MARKDOWN, $email['signatureMarkdown']);

        $this->assertNull($this->changeEmail($this->admin, $this->mailbox, [
            'signatureMarkdown' => "Best,\r\n[{%mailbox.name%}](https://example.com/{%mailbox.name%})",
        ]));
        $mailbox = $this->mailbox->fresh();
        $this->assertSame("Best,\n[{%mailbox.name%}](https://example.com/{%mailbox.name%})", $mailbox->signature_markdown);
        $this->assertStringContainsString('href="https://example.com/{%mailbox.name%}"', $mailbox->signature);

        // Rich text, as before: shown as such, with Switch to Markdown.
        $this->assertNull($this->changeEmail($this->admin, $this->mailbox, ['signature' => '<p><b>Old</b></p><script>alert(1)</script>']));
        $this->assertNull($this->mailbox->fresh()->signature_markdown);
        $this->assertStringContainsString('<b>Old</b>', $this->mailbox->fresh()->signature);
        $this->assertStringNotContainsString('script', $this->mailbox->fresh()->signature, 'Purified: it goes to customers.');
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => $this->mailbox->id])))['email'];
        $this->assertNull($email['signatureMarkdown']);
        $this->assertStringContainsString('<b>Old</b>', $email['signature']);
    }

    public function testAutoReplies()
    {
        // An empty message is refused on its own field.
        $refused = $this->changeAutomaticMessages($this->admin, $this->mailbox, ['autoReply' => ['isEnabled' => true, 'texts' => [
            'default' => ['subject' => 'Thanks', 'messageMarkdown' => " \n"],
        ]]]);
        $this->assertSame(['autoReply/mailbox/default'], array_keys($refused['messages']));

        $this->assertNull($this->changeAutomaticMessages($this->admin, $this->mailbox, ['autoReply' => ['isEnabled' => true, 'texts' => [
            'default' => ['subject' => 'Thanks', 'messageMarkdown' => "We got it.\n\n- Mon to Fri"],
            'de'      => ['subject' => 'Danke', 'messageMarkdown' => '**Danke**'],
        ]]]));
        $mailbox = $this->mailbox->fresh();
        $this->assertSame("We got it.\n\n- Mon to Fri", $mailbox->auto_reply_message_markdown);
        $this->assertSame("<p>We got it.</p>\n<ul>\n<li>Mon to Fri</li>\n</ul>", $mailbox->auto_reply_message);
        $version = MailboxAutoReply::where('mailbox_id', $mailbox->id)->where('language', 'de')->first();
        $this->assertSame('**Danke**', $version->message_markdown);
        $this->assertSame('<p><strong>Danke</strong></p>', $version->message);
        // Edited in Markdown again.
        $texts = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.auto_reply', ['id' => $this->mailbox->id])))['messages']['list'][0]['autoReply']['texts'];
        $this->assertSame([[true, "We got it.\n\n- Mon to Fri"], [true, '**Danke**']], [[$texts['default']['isMarkdown'], $texts['default']['messageMarkdown']], [$texts['de']['isMarkdown'], $texts['de']['messageMarkdown']]]);
    }

    public function testKnowledgeBase()
    {
        \Session::start();
        $this->actingAs($this->admin)->post(route('kb.save'), [
            '_token' => csrf_token(), 'title' => 'Refunds', 'mailbox_id' => '', 'body_markdown' => "Refunds take **5 days**.\n\n<script>x</script>",
        ]);
        $article = KbArticle::where('title', 'Refunds')->first();
        $this->assertSame("<p>Refunds take <strong>5 days</strong>.</p>", $article->body);
        // The AI reads the Markdown as written.
        $this->assertSame("# Refunds\n\nRefunds take **5 days**.\n\n<script>x</script>", $article->documentContent());
        $this->postAjax($this->admin, route('kb.ajax'), ['action' => 'get', 'article_id' => $article->id])
            ->assertJson(['markdown' => "Refunds take **5 days**.\n\n<script>x</script>"]);
        $this->actingAs($this->admin)->get(route('kb.edit', ['id' => $article->id]))->assertSee('name="body_markdown"', false);
    }

    public function testWorkflowTexts()
    {
        $this->assertNull($this->saveWorkflow($this->admin, $this->mailbox, [
            'name' => 'Note', 'type' => 'manual', 'actions' => [[['type' => 'note', 'value' => ['body_markdown' => 'Check **{%customer.email%}**']]]],
        ]));
        $value = \App\Workflows\Actions::email(Workflow::where('name', 'Note')->first()->getActions()[0][0]['value']);
        $this->assertSame('Check **{%customer.email%}**', $value['body_markdown']);
        $this->assertSame('<p>Check <strong>{%customer.email%}</strong></p>', $value['body']);
    }

    public function testBranding()
    {
        Option::set('branding.footer_markdown', 'Before');
        $this->assertNull($this->changeAppSettings($this->admin, ['emailFooterMarkdown' => '*Example Inc.*', 'footer' => '<p>Old</p>', 'footerMarkdown' => null]));
        Option::$cache = [];
        $this->assertSame('*Example Inc.*', Option::get('branding.email_footer_markdown'));
        $this->assertSame('<p><em>Example Inc.</em></p>', Option::get('branding.email_footer'));
        $this->assertSame('<p>Old</p>', Option::get('branding.footer'));
        $this->assertNull(Option::get('branding.footer_markdown', null));
    }

    /**
     * What customers receive is saved with a Save button, never as it's typed: the greeting and
     * auto replies, the website chat, the signature and From name, and the emails' branding.
     */
    public function testCustomerFacingTextsHaveASaveButton()
    {
        // Appearance and Retention: drawn in the browser, each saved with its button.
        $this->actingAs($this->admin)->get(route('settings', ['section' => 'branding']))->assertOk()->assertSee('data-app-settings', false);
        $forms = '#<form id="page-form" class="settings-form" onSubmit=\$\{submit\}>.*?<\$\{Button\} type="submit" variant="primary"[^>]*>\$\{label\(\'save\'\)\}<//>\s*</footer>\s*</form>#s';
        $this->assertSame(2, preg_match_all($forms, file_get_contents(public_path('js/app/appsettings.js'))));
        // A mailbox's General (its name and image) is drawn in the browser: its form, saved with its button.
        $this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $this->mailbox->id]))->assertOk()->assertSee('data-app-mailbox-general', false);
        $this->assertMatchesRegularExpression(
            '#<form id="mailbox-form" class="settings-form" onSubmit=\$\{submit\}>.*<\$\{Button\} type="submit" variant="primary"[^>]*>\$\{label\(\'save\'\)\}<//>\s*</footer>\s*</form>#s',
            file_get_contents(public_path('js/app/mailboxsettings.js'))
        );
        // So are Website Chat (what visitors see), Telegram and Nostr (its public profile), and the
        // Greeting and Auto Reply (one form).
        $forms = '#<form id="page-form" class="settings-form" onSubmit=\$\{submit\}>.*?<\$\{Button\} type="submit" variant="primary"[^>]*>\$\{label\(\'save\'\)\}<//>\s*</footer>\s*</form>#s';
        $this->assertSame(3, preg_match_all($forms, file_get_contents(public_path('js/app/mailboxchannels.js'))));
        $this->assertSame(1, preg_match_all($forms, file_get_contents(public_path('js/app/mailboxmessages.js'))));
        $this->actingAs($this->admin)->get(route('mailboxes.auto_reply', ['id' => $this->mailbox->id]))->assertOk()->assertSee('data-app-mailbox-auto-reply', false);
    }
}
