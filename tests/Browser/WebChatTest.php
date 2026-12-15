<?php

namespace Tests\Browser;

use App\Conversation;
use App\WebChat\Identity;
use App\WebChat\Spam;
use App\WebChat\WebChat;
use Tests\BrowserTestCase;

/**
 * The website chat as a visitor has it: its window (public/js/webchat.js) on a page of its own, and
 * on a website, with the launcher public/t/t.js places there.
 */
class WebChatTest extends BrowserTestCase
{
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'last_name' => 'Moss']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Forma']);
        WebChat::saveSettings($this->mailbox, ['enabled' => true, 'widget' => 'forma', 'origins' => [], 'reply_time' => 'We usually reply within an hour']);
        // An answer shows at once.
        $this->mailbox->setMetaParam('undo_seconds', 0, true);
    }

    public function test_a_visitor_chats_with_the_team()
    {
        $this->open('/t/w?widget=forma');
        $this->waitForElement('h1', 'Forma');
        $this->waitForBubble('team', 'Hi, how can we help?');

        // Their first message, sent with Enter: it's a conversation, and the reply can go by email too.
        $conversation = $this->write('Where is my order? See www.forma.example/orders.');
        $this->assertSame('https://www.forma.example/orders', $this->js('document.querySelector("[data-kind=visitor] .widget-bubble a").href'));
        $this->fill('#widget-email', 'nobody');
        $this->click('.widget-email button', 'Send Code');
        $this->waitForElement('.widget-email .f-error', 'Enter an email address, like name@example.com.');
        $this->fill('#widget-email', 'ann@customer.example.org');
        $this->click('.widget-email button', 'Send Code');
        $this->waitForElement('#widget-code');
        $this->waitForElement('.widget-email-text strong', 'ann@customer.example.org');

        // The team's answer, by name, once for its messages in a row.
        $this->answer($conversation, 'It left this morning.');
        $this->waitForBubble('team', 'It left this morning.');
        $this->answer($conversation, 'You have it tomorrow.');
        $this->waitForBubble('team', 'You have it tomorrow.');
        $this->assertSame(1, $this->js('[...document.querySelectorAll(".widget-author:not(.f-sr-only)")].filter(author => author.textContent === "Alex").length'));

        // With a file; Shift+Enter makes a line of its own.
        file_put_contents($file = $this->app->storagePath('order.txt'), 'Order 1042');
        $input = $this->devtools('Runtime.evaluate', ['expression' => 'document.querySelector("input[type=file]")'])['result']['objectId'];
        $this->devtools('DOM.setFileInputFiles', ['files' => [$file], 'objectId' => $input]);
        $this->waitForElement('.widget-files .f-chip');
        $this->click('#widget-message');
        $this->type('Thanks!');
        $this->press('Shift+Enter');
        $this->type('This is the one.');
        $this->press('Enter');
        $this->waitForBubble('visitor', "Thanks!\nThis is the one.");
        $this->waitForElement('.widget-attachment a[href^="f?"]');
        $this->assertSame('', $this->js('document.getElementById("widget-message").value'));
        $this->waitForNoElement('.widget-files .f-chip');
        $this->assertSame('order.txt', $conversation->threads()->orderBy('id', 'desc')->first()->attachments()->first()->file_name);

        // Here again after a reload, in the same conversation.
        $this->open('/t/w?widget=forma');
        $this->waitForBubble('team', 'You have it tomorrow.');

        // They need nothing more.
        $this->click('.widget-header summary');
        $this->click('.widget-header [role=menuitem]', 'End Chat');
        $this->waitForElement('.widget-event', 'You ended the chat.');
        $this->assertSame(Conversation::STATUS_CLOSED, (int) $conversation->fresh()->status);
        $this->waitForNoElement('.widget-header summary');
    }

    public function test_messages_wait_while_offline()
    {
        $this->open('/t/w?widget=forma');
        $conversation = $this->write('Hello?');
        $this->write('Anyone?');
        $this->network(true);
        $this->js('dispatchEvent(new Event("offline"))');
        $this->waitForElement('.widget-offline');
        $this->click('#widget-message');
        $this->type('Still there?');
        $this->press('Enter');
        // Together with the one before it.
        $this->waitForNoElement('[data-kind=visitor][data-first] [data-state=waiting]');
        $this->waitFor('document.querySelector("[data-state=waiting] .widget-meta")?.innerText.endsWith("Waiting to send")', 'The message waits.');
        $this->network(false);
        $this->js('dispatchEvent(new Event("online"))');
        $this->waitForNoElement('[data-state=waiting]');
        $this->waitForNoElement('.widget-offline');
        $this->assertSame(1, $this->js('[...document.querySelectorAll(".widget-bubble")].filter(bubble => bubble.innerText === "Still there?").length'));
        $this->waitFor('!document.querySelector("[data-state=sending]")', 'It was sent.');
        $this->assertSame(['Still there?', 'Anyone?', 'Hello?'], $conversation->threads()->orderBy('id', 'desc')->pluck('body')->all());
    }

    /**
     * Try Again: the message is sent, shown once, and the team's answers still come.
     */
    public function test_a_message_that_was_not_sent_is_sent_once()
    {
        $this->open('/t/w?widget=forma');
        $conversation = $this->write('Hello?');
        // The message doesn't get through, though the browser thinks it's online.
        $this->js('(() => { const fetch = window.fetch; window.fetch = (url, options) => { if (options.method !== "POST" || !url.startsWith("m?")) { return fetch(url, options); }'
            .' window.fetch = fetch; return Promise.reject(new TypeError("Failed to fetch")); }; })()');
        $this->click('#widget-message');
        $this->type('Still there?');
        $this->press('Enter');
        $this->waitForElement('.widget-status', 'Not sent'."\n".'Try Again');
        $this->click('.widget-status button', 'Try Again');
        $this->waitForNoElement('.widget-status');
        $this->waitFor('document.querySelectorAll("[data-kind=visitor] .widget-message[data-state=\"\"]").length === 2', 'It was sent.');
        // Asked for new messages since: still once.
        $this->answer($conversation, 'Yes!');
        $this->waitForBubble('team', 'Yes!');
        $this->assertSame(['Hello?', 'Still there?'], $this->js('[...document.querySelectorAll("[data-kind=visitor] .widget-bubble")].map(bubble => bubble.innerText)'));
        $this->assertNull($this->js('document.querySelector(".widget-status")?.innerText ?? null'));
        $this->assertSame(1, $conversation->threads()->where('body', 'Still there?')->count());
    }

    /**
     * On a website: the launcher opens the window, Escape closes it; an answer that comes while it's
     * closed is counted on the launcher and shows beside it, and opens the chat.
     */
    public function test_the_chat_on_a_website()
    {
        // Any page that isn't the app's.
        $this->open('/robots.txt');
        $this->js('(() => { window.tallport = function () { (tallport.q = tallport.q || []).push(arguments); }; tallport("init", { widget: "forma" });'
            .' const script = document.createElement("script"); script.src = "/t/t.js"; document.body.append(script); })()');
        // In the launcher's own part of the page, and in the window's frame.
        $launcher = '[...document.querySelectorAll("div")].find(e => e.shadowRoot)?.shadowRoot';
        $window = $launcher.'?.querySelector("iframe").contentDocument';
        $this->waitFor($launcher.'?.querySelector(".launcher:not([hidden])")?.textContent.trim() === "Chat with Forma"', 'The launcher shows, named.');

        $this->js($launcher.'.querySelector(".launcher").click()');
        $this->waitFor($launcher.'.querySelector(".root").hasAttribute("data-open")', 'The window is open.');
        $this->waitFor($window.'.activeElement.id === "widget-message" || '.$window.'.activeElement.id === "widget-title"', 'The visitor can type.');
        $this->js($window.'.getElementById("widget-message").focus()');
        $this->waitFor($launcher.'.querySelector("iframe").contentWindow.performance.now() > '.Spam::FAST_MS, 'As long as a person takes.');
        $this->type('Where is my order?');
        $this->press('Enter');
        $this->waitFor('!!'.$window.'.querySelector("[data-kind=visitor] .widget-message[data-state=\"\"]")', 'The message is sent.');
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->firstOrFail();

        // Escape closes the menu first, then the window.
        $this->js($window.'.querySelector(".widget-header summary").focus()');
        $this->press('Enter');
        $this->waitFor('!!'.$window.'.querySelector(".widget-header details[open]")', 'The menu is open.');
        $this->press('Escape');
        $this->waitFor('!'.$window.'.querySelector(".widget-header details[open]")', 'The menu is closed.');
        $this->assertTrue($this->js($launcher.'.querySelector(".root").hasAttribute("data-open")'));
        $this->press('Escape');
        $this->waitFor('!'.$launcher.'.querySelector(".root").hasAttribute("data-open")', 'The window is closed.');
        $this->answer($conversation, 'It left this morning.');
        $this->waitFor($launcher.'.querySelector(".preview:not([hidden]) .preview-text")?.textContent === "It left this morning."', 'The answer shows beside the launcher.');
        $this->assertSame(['1', 'Chat with Forma, 1 unread message'], $this->js('['.$launcher.'.querySelector(".badge").textContent, '.$launcher.'.querySelector(".label").textContent]'));

        $this->js($launcher.'.querySelector(".preview-open").click()');
        $this->waitFor('[...'.$window.'.querySelectorAll("[data-kind=team] .widget-bubble")].some(bubble => bubble.innerText === "It left this morning.")', 'The window shows the answer.');
        $this->waitFor($launcher.'.querySelector(".badge").hidden', 'It\'s read.');

        // The website signs them in: what they wrote goes with them; signed out, it's a new visitor's chat.
        $token = Identity::sign(['sub' => 'acct-42', 'name' => 'Lena Novak', 'exp' => time() + 600], Identity::secret($this->mailbox));
        $bubbles = 'JSON.stringify([...'.$window.'.querySelectorAll(".widget-bubble")].map(bubble => bubble.innerText))';
        $this->js('tallport("identify", "'.$token.'")');
        $this->waitFor($bubbles.' === '.json_encode('["Hi Lena, how can we help?","Where is my order?","It left this morning."]'), 'Greeted by name, with what was written.');
        $this->js('tallport("logout")');
        $this->waitFor($bubbles.' === '.json_encode('["Hi, how can we help?"]'), 'A new chat.');
    }

    /**
     * Write a message as the visitor, online: its conversation.
     */
    private function write($text)
    {
        // Sooner, it would look like a bot's.
        $this->waitFor('performance.now() > '.Spam::FAST_MS, 'As long as a person takes.');
        $this->click('#widget-message');
        $this->type($text);
        $this->press('Enter');
        $this->waitForBubble('visitor', $text);
        $this->waitFor('!document.querySelector("[data-state=sending]")', 'It was sent.');

        return Conversation::where('mailbox_id', $this->mailbox->id)->firstOrFail();
    }

    private function answer(Conversation $conversation, $text)
    {
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => $text]);
    }

    private function waitForBubble($kind, $text)
    {
        $this->waitForElement('[data-kind='.$kind.'] .widget-bubble', $text);
    }
}
