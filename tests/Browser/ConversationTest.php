<?php

namespace Tests\Browser;

use App\Ai\ChatAgent;
use App\Attachment;
use App\Conversation;
use App\Nostr\CustomerKey;
use App\Nostr\NostrEvent;
use App\Option;
use App\Thread;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * What's written in a conversation: replies, notes, drafts and new conversations.
 */
class ConversationTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_chat_translation_and_attachments_stay_close_to_the_last_paragraph()
    {
        [$conversation] = $this->receiveEmails('Tracking');
        $conversation->channel = config('nostr.channel');
        $conversation->has_attachments = true;
        $conversation->save();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->sole();
        Attachment::create('tracking.txt', 'text/plain', null, 'Details', null, false, $thread->id);
        $thread->has_attachments = true;
        $thread->body = '<p>Waar is mijn bestelling?</p>';
        $thread->ai_assistant = json_encode(['language' => 'nl', 'html' => ['en'], 'translations' => ['en' => '<p>Hello,</p><p>Where is my order?</p>']]);
        $thread->save();
        $this->signIn($this->user);

        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.conv-history .f-message__attachments');
        $this->waitForElement('.conv-history .f-message__original');
        [$paragraph, $translation, $file] = $this->js(<<<'JS'
            (() => {
                const rect = selector => document.querySelector('.conv-history ' + selector).getBoundingClientRect();
                const first = rect('.thread-content p:first-child');
                const last = rect('.thread-content p:last-child');
                const label = rect('.f-message__original');
                const attachment = rect('.f-message__attachments');
                return [last.top - first.bottom, label.top - last.bottom, attachment.top - label.bottom];
            })()
            JS);
        $this->assertGreaterThan(0, min($translation, $file));
        $this->assertLessThan($paragraph, $translation);
        $this->assertLessThan($paragraph, $file);
    }

    public function test_a_translated_chat_shows_the_device_and_opens_the_original_message()
    {
        [$conversation] = $this->receiveEmails('Order');
        $conversation->channel = config('nostr.channel');
        $conversation->save();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->sole();
        $thread->body = 'Waar is mijn bestelling?';
        $thread->ai_assistant = json_encode(['language' => 'nl', 'translations' => ['en' => 'Where is my order?']]);
        $thread->save();
        $key = str_repeat('a', 64);
        CustomerKey::link($conversation->customer, $key, CustomerKey::SOURCE_AUTO, 'My phone');
        $event = NostrEvent::claim($this->mailbox->id, str_repeat('b', 64), $key, 14);
        $event->forceFill(['conversation_id' => $conversation->id, 'thread_id' => $thread->id, 'status' => NostrEvent::STATUS_OK])->save();
        $this->signIn($this->user);

        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.conv-history .f-message__original');
        $this->assertStringContainsString('Where is my order?', $this->js('document.querySelector(".conv-history").innerText'));
        $this->assertSame('From: My phone', $this->js('document.querySelector(".conv-heading__device").innerText'));
        $this->click('.f-message__original summary');
        $this->waitForElement('.f-message__original[open]');
        $this->assertStringContainsString('Waar is mijn bestelling?', $this->js('document.querySelector(".conv-history").innerText'));

        $this->waitForElement('.customer-snippet__avatar');
        $this->waitForNoElement('.conv-heading__avatar');
        $this->devtools('Emulation.setDeviceMetricsOverride', ['width' => 960, 'height' => 850, 'deviceScaleFactor' => 1, 'mobile' => false]);
        $this->waitForNoElement('.customer-snippet__avatar');
        $this->waitForElement('.conv-heading__avatar');
        $this->waitForElement('.conv-heading__customer');
        $this->waitForElement('.conv-heading__device', 'From: My phone');
    }

    public function test_a_chat_reply_goes_out_in_its_quick_translation_when_the_ai_cannot_translate()
    {
        [$conversation] = $this->receiveEmails('Order');
        $conversation->channel = config('nostr.channel');
        $conversation->save();
        $conversation->customer->forceFill(['language' => 'de'])->save();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->sole();
        $thread->body = 'Ist sie unterwegs?';
        // Translated quickly; the AI's didn't come: the mailbox has used its tokens.
        $thread->ai_assistant = json_encode(['translations' => ['en' => 'IST SIE UNTERWEGS?'], 'quick' => ['en' => 'de'], 'errors' => ['en' => 'budget']]);
        $thread->save();
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.translation_language', 'en');
        Option::set('aiassistant.mailbox_chat_translation', [$this->mailbox->id => 1]);
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries']]);
        Option::set('aiassistant.daily_tokens', 1);
        \App\Ai\Usage::create(['mailbox_id' => $this->mailbox->id, 'feature' => 'summary', 'input_tokens' => 5]);
        // English to German, by the site's worker (in capitals).
        $folder = \App\Ai\Bergamot::folder('en', 'de');
        mkdir($folder, 0755, true);
        file_put_contents($folder.'/config.yml', "models: [model.bin]\n");
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        // The customer's message: its quick translation, and why the AI's isn't there.
        $this->waitForElement('.conv-history .f-message__original', 'Quick translation from German');
        $this->waitForElement('.conv-history .f-footnote', 'This mailbox has used its AI tokens for today.');

        // The reply: its quick translation, to send as the AI can't translate it.
        $this->click('.conv-composer-docked .tiptap');
        $this->type('I will look into it.');
        $this->press('Enter');
        $this->waitForElement('.conv-translation-preview .conv-translation-preview__text', 'I WILL LOOK INTO IT.');
        $this->click('.conv-translation-preview button', 'Send Quick Translation');
        // Shown as the agent wrote it, what the customer got folded beside it.
        $this->waitForElement('.conv-history .thread-type-message .f-message__original', 'Sent to the customer in German');
        $this->settle();

        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->sole();
        $this->assertStringContainsString('I WILL LOOK INTO IT.', $reply->body);
        $this->assertSame('<p>I will look into it.</p>', \App\Ai\Translations::get($reply, 'en'));
    }

    public function test_long_chat_attachments_leave_room_for_the_editor_and_history()
    {
        [$conversation] = $this->receiveEmails('Order');
        $conversation->channel = config('nostr.channel');
        $conversation->save();
        $this->signIn($this->user);
        $this->devtools('Emulation.setDeviceMetricsOverride', ['width' => 1205, 'height' => 850, 'deviceScaleFactor' => 1, 'mobile' => false]);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.conv-composer-docked .tiptap');
        $this->click('.conv-composer-docked .tiptap');
        $this->type('I have attached the full diagnostic report for your reference.');
        $this->js(<<<'JS'
            (() => {
                const input = document.querySelector('.editor-attach input');
                const files = new DataTransfer();
                for (let i = 0; i < 5; i++) {
                    files.items.add(new File(['Details'], 'diagnostics-' + '0123456789'.repeat(10) + i + '.txt', {type: 'text/plain'}));
                }
                input.files = files.files;
                input.dispatchEvent(new Event('change', {bubbles: true}));
            })()
            JS);
        $this->waitForElement('.attachment-loaded:nth-child(5) button');
        $this->settle();
        [$fits, $scrolls, $editor, $history] = $this->js(<<<'JS'
            (() => {
                const files = document.querySelector('.conv-composer__attachments');
                const dock = files.closest('.conv-action-block');
                return [files.scrollWidth <= files.clientWidth, dock.scrollHeight > dock.clientHeight,
                    dock.querySelector('.tiptap').getBoundingClientRect().bottom <= dock.getBoundingClientRect().bottom,
                    document.querySelector('.conv-history').clientHeight];
            })()
            JS);
        $this->assertTrue($fits);
        $this->assertTrue($scrolls);
        $this->assertTrue($editor);
        $this->assertGreaterThan(0, $history);
        $this->click('.attachment-loaded:last-child button');
        $this->waitForNoElement('.attachment-loaded:nth-child(5)');
    }

    public function test_an_image_pasted_into_a_chat_reply_is_attached()
    {
        [$conversation] = $this->receiveEmails('Order');
        $conversation->channel = \App\WebChat\WebChat::CHANNEL;
        $conversation->save();
        $this->mailbox->setMetaParam('undo_seconds', 0, true);
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.conv-composer-docked .tiptap');

        // A screenshot from the clipboard: the chat's messages have no pictures in the text.
        $this->js(<<<'JS'
            (() => {
                const png = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), c => c.charCodeAt(0));
                const data = new DataTransfer();
                data.items.add(new File([png], 'image.png', {type: 'image/png'}));
                const field = document.querySelector('.conv-composer-docked .tiptap');
                field.focus();
                field.dispatchEvent(new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true}));
            })()
            JS);
        $this->waitForElement('.attachment-loaded a', 'image.png');
        $this->assertFalse($this->js('!!document.querySelector(".conv-composer-docked .tiptap img")'));
        $this->click('.conv-composer-docked .tiptap');
        $this->type('This is what I see.');
        $this->press('Enter');
        $this->waitFor('[...document.querySelectorAll("[id^=thread-]")].some(message => message.innerText.includes("This is what I see."))', 'The reply shows in the conversation.');
        $this->settle();

        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->sole();
        $this->assertStringNotContainsString('<img', $reply->body);
        $this->assertSame(['image.png'], $reply->attachments()->pluck('file_name')->all());
    }

    public function test_email_reply_controls_follow_the_pane_width()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->write('.conv-reply', 'It is on its way.');
        $layout = <<<'JS'
            (() => {
                const rect = selector => document.querySelector('.form-reply ' + selector).getBoundingClientRect();
                const footer = rect('.conv-composer__footer');
                const status = rect('select[name=status]');
                const assignee = rect('select[name=user_id]');
                const send = rect('.btn-group-send');
                return [status.bottom, assignee.bottom, send.bottom, footer.right, send.right];
            })()
            JS;
        [$status, $assignee, $send, $end, $right] = $this->js($layout);
        $this->assertSame([$status, $status, $end], [$assignee, $send, $right]);

        $this->devtools('Emulation.setDeviceMetricsOverride', ['width' => 1205, 'height' => 850, 'deviceScaleFactor' => 1, 'mobile' => false]);
        $this->settle();
        [$status, $assignee, $send, $end, $right] = $this->js($layout);
        $this->assertSame($status, $assignee);
        $this->assertGreaterThan($status, $send);
        $this->assertSame($end, $right);

        $this->assertSame('order@customer.example.org', $this->js('document.querySelector(".conv-recipient-to .f-chip").textContent.trim()'));
        $this->click('#toggle-cc');
        $this->waitForElement('#cc-row input');
        $this->waitForElement('#bcc-row input');
    }

    public function test_a_research_warning_is_answered()
    {
        [$conversation] = $this->receiveEmails('Questions');
        \DB::table('conversations')->where('id', $conversation->id)->update(['ai_assistant' => json_encode(['research' => [
            'level' => 'likely', 'signals' => ['many_subjects', 'cant_find'], 'questions' => 7, 'subjects' => 4, 'documented' => 5,
            'sensitive' => ['server hosting providers'], 'thread_id' => 1, 'at' => now()->toDateTimeString(),
        ]])]);
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $shows = fn ($text) => 'document.querySelector(".research-warning")?.innerText.includes('.json_encode($text).')';
        $this->waitFor($shows('This reads like research'), 'The warning shows.');
        $this->click('.research-warning summary', 'Why');
        $this->waitFor('document.querySelector(".research-warning").innerText.includes("Questions: 7 · Subjects: 4 · Answered in the documentation: 5")', 'The reasons open.');
        $this->assertStringContainsString('server hosting providers', $this->js('document.querySelector(".research-warning").innerText'));

        $this->click('.research-warning button', 'Genuine');
        $this->waitForNoElement('.research-warning');
        $this->waitForElement('.f-toast button', 'Undo');
        $this->assertSame('genuine', json_decode($conversation->fresh()->ai_assistant, true)['research']['answer']);
        $this->click('.f-toast button', 'Undo');
        $this->waitFor($shows('This reads like research'), 'The warning is back.');

        $this->click('.research-warning button', 'Research');
        $this->waitFor($shows('Admin Smith marked this as research.'), 'Who marked it shows.');
        $this->settle();
        $this->assertSame('research', json_decode($conversation->fresh()->ai_assistant, true)['research']['answer']);
    }

    public function test_draft_with_ai_waits_while_the_ai_agent_asks()
    {
        [$conversation] = $this->receiveEmails('Hello');
        $conversation->channel = config('nostr.channel');
        $conversation->setUser(ChatAgent::user()->id);
        $conversation->setMeta(ChatAgent::META, ['questions' => 1]);
        $conversation->save();
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries', 'translations']]);
        $this->signIn($this->user);
        $this->open('/conversation/'.$conversation->id);

        // Disabled, in the toolbar and beside the chat field, saying why when pointed at.
        $buttons = ['#conv-toolbar .ai-draft-action', '.conv-composer .ai-draft-action'];
        foreach ($buttons as $button) {
            $this->waitForElement($button.'[aria-disabled="true"][title="Draft with AI is available once the AI hands this conversation to your team."]');
            $this->assertSame('0.45', $this->js('getComputedStyle('.$this->element($button).').opacity'));
            $this->click($button);
        }
        $this->settle();
        $this->assertNull($this->js($this->element('.ai-draft-panel').' || null'));

        // Handed over: there.
        ChatAgent::handOver($conversation->fresh(), '', [], 'The AI couldn’t continue this conversation.');
        foreach ($buttons as $button) {
            $this->waitForElement($button.':not([aria-disabled])[title="Draft with AI"]');
        }
    }

    public function test_a_reply_is_sent()
    {
        // Their preference: not on to the folder once it's sent.
        $this->user->forceFill(['stay_in_conversation' => true])->save();
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $this->write('.conv-reply', 'It is on its way.');
        $this->click('.btn-reply-submit');
        $this->waitFor('[...document.querySelectorAll("[id^=thread-]")].some(message => message.innerText.includes("It is on its way."))', 'The reply shows in the conversation.');
        $this->waitForNoElement('.form-reply');
        $this->settle();

        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->sole();
        $this->assertStringContainsString('It is on its way.', $reply->body);
        $this->assertEquals($this->user->id, $reply->created_by_user_id);
        $this->assertSame([], $this->sentEmailsTo('order@customer.example.org'), 'Not sent while it can be undone.');
        $this->runQueue();
        $this->assertCount(1, $this->sentEmailsTo('order@customer.example.org'));
    }

    public function test_a_reply_taken_back_is_a_draft_again()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $this->write('.conv-reply', 'Too soon.');
        $this->click('.btn-reply-submit');
        $this->waitForElement('.f-toast button', 'Undo');
        // The browser has kept it as sent by then.
        $this->settle();
        $this->click('.f-toast button', 'Undo');
        $this->waitFor('document.querySelector(".form-reply .tiptap")?.innerText.trim() === "Too soon."', 'What was written is back.');
        $this->settle();

        $this->runQueue();
        $this->assertSame([], $this->sentEmailsTo('order@customer.example.org'));
        $this->assertSame(0, $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->where('state', Thread::STATE_PUBLISHED)->count());
    }

    public function test_a_draft_is_there_after_loading_the_page_anew()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $this->write('.conv-reply', 'Half a sent');
        // Saved as they leave it (and every few seconds).
        $this->click('#conv-subject h2');
        $this->waitForElement('.draft-saved [role=status]', 'Saved');
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $this->waitFor('document.body.innerText.includes("Half a sent")', 'The draft shows.');
        $this->assertSame(1, $conversation->threads()->where('state', Thread::STATE_DRAFT)->count());
    }

    public function test_a_note_is_added()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);

        $this->write('.conv-add-note', 'Called the courier.');
        $this->click('.btn-reply-submit');
        $this->waitFor('[...document.querySelectorAll("[id^=thread-]")].some(message => message.innerText.includes("Called the courier."))', 'The note shows in the conversation.');
        $this->settle();

        $this->assertStringContainsString('Called the courier.', $conversation->threads()->where('type', Thread::TYPE_NOTE)->sole()->body);
        $this->runQueue();
        $this->assertSame([], $this->sentEmailsTo('order@customer.example.org'));
    }

    public function test_a_new_conversation_is_sent()
    {
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');

        $this->click('.new-conversation-link');
        $this->fill('#field-to input[type=text]', 'new@customer.example.org');
        $this->fill('#subject', 'Your order');
        $this->click('#form-create .tiptap');
        $this->type('It has arrived.');
        $this->click('#form-create .btn-reply-submit');
        $this->waitForPath('/mailbox/support');
        $this->waitForElement('.f-toast');
        $this->settle();

        $conversation = Conversation::where('subject', 'Your order')->sole();
        $this->assertSame('new@customer.example.org', $conversation->customer_email);
        $this->runQueue();
        $this->assertStringContainsString('It has arrived.', $this->sentEmailsTo('new@customer.example.org')[0]->getBody());
    }

    /**
     * The toolbar shows at once, the composer once the site has said what it can offer.
     */
    public function test_reply_pressed_while_the_conversation_loads_opens_the_reply()
    {
        [$first, $second] = $this->receiveEmails('First', 'Second');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$second->number);
        $this->settle();

        $this->network(latency: 1000);
        $this->click('.conv-row__link[data-conversation_id="'.$first->id.'"]');
        $this->waitForPath('/mailbox/support/unassigned/'.$first->number);
        $this->assertTrue($this->js('!!document.querySelector(".conv-action-wrapper[aria-busy=true]")'), 'The composer isn\'t there yet.');
        $this->write('.conv-reply', 'Right away.');
        $this->settle();

        $this->assertSame('Right away.', $this->js('document.querySelector(".form-reply .tiptap").innerText.trim()'));
    }

    /**
     * Open a composer with its toolbar button, and write in it.
     */
    private function write($button, $text)
    {
        $this->click($button);
        $this->waitFor('!!document.activeElement?.closest(".form-reply [contenteditable=true]")', 'The cursor is in the message.');
        $this->type($text);
    }
}
