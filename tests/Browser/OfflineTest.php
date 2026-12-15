<?php

namespace Tests\Browser;

use App\Conversation;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * Without a connection: what the browser keeps can be read, what needs the server is disabled, and
 * what happened meanwhile comes once it's back.
 */
class OfflineTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_the_inbox_is_read_without_a_connection()
    {
        [$first, $second, $closed] = $this->receiveEmails('First', 'Second', 'Closed');
        $closed->changeStatus(Conversation::STATUS_CLOSED, $this->user);
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$second->number);
        $this->waitForRows([$first, $second]);
        // The next ones are fetched ahead, a moment after one opened.
        $this->waitFor('window.TallportInbox.messages("'.$first->id.'").then(kept => !!kept)', 'The browser keeps the next conversation.');
        $this->settle();

        $this->network(offline: true);
        $this->waitForElement('.app-offline');
        $this->waitForElement('.conv-reply:disabled');
        $this->click('.conv-row__link[data-conversation_id="'.$first->id.'"]');
        $this->waitFor('document.querySelector("#conv-subject h2")?.textContent.trim() === "First" && document.querySelector(".conv-thread").innerText.includes("Where is my order?")', 'A conversation kept here opens.');
        $this->openFolder('/mailbox/support/closed');
        $this->waitForRows([$closed]);
        $this->openFolder('/mailbox/support/unassigned');
        $this->waitForRows([$first, $second]);

        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'third@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Third']));
        $this->network();
        $this->waitForNoElement('.app-offline');
        $this->waitForRows([$first, $second, Conversation::where('subject', 'Third')->sole()]);
        $this->waitForElement('.conv-reply:enabled');
        $this->expectPageError('ERR_INTERNET_DISCONNECTED');
    }
}
