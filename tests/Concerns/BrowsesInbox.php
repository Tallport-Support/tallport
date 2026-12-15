<?php

namespace Tests\Concerns;

use App\Conversation;

/**
 * The inbox in a browser test (Tests\BrowserTestCase): an admin, their mailbox Support, the emails
 * it receives, and its folders' lists.
 */
trait BrowsesInbox
{
    protected $user;
    protected $mailbox;
    protected $received = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createAdmin();
        $this->mailbox = $this->createMailbox([$this->user], ['name' => 'Support']);
    }

    /**
     * A conversation for each subject, from a customer's email, each received a minute after the
     * one before (the lists have the newest first).
     */
    protected function receiveEmails(...$subjects)
    {
        return array_map(function ($subject) {
            $this->travelTo(now()->subMinutes(30 - $this->received++));
            $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => strtolower($subject).'@customer.example.org', 'to' => $this->mailbox->email, 'subject' => $subject]));
            $this->travelBack();

            return Conversation::where('subject', $subject)->firstOrFail();
        }, $subjects);
    }

    /**
     * Open a folder from the sidebar (its mailbox first, if that's folded up).
     */
    protected function openFolder($path)
    {
        $link = '.app-folder-link[href$="'.$path.'"]';
        $group = 'document.querySelector(\''.$link.'\').closest("details:not([open])")';
        for ($tries = 0; $tries < 3 && $this->waitFor('document.querySelector(\''.$link.'\') && ['.$group.'?.dataset.mailbox_id ?? ""]', 'The sidebar has '.$path.'.') !== ['']; $tries++) {
            $this->js($group.'.querySelector("summary").click()');
        }
        $this->click($link);
        $this->waitForPath($path);
    }

    protected function chooseStatus($status)
    {
        $this->click('#conv-status > summary');
        $this->click('#conv-status [data-status="'.$status.'"]');
    }

    /**
     * Wait until the list shows these conversations (in any order) and no other.
     */
    protected function waitForRows(array $conversations)
    {
        $this->waitFor('(list => list && !list.querySelector("[aria-busy]") && JSON.stringify([...list.querySelectorAll(".conv-row:not([inert])")].map(row => Number(row.dataset.conversation_id)).sort((a, b) => a - b)) === "'
            .$this->idsOf($conversations).'")(document.querySelector("[data-app-list]"))', 'The list shows '.(implode(', ', array_map(fn ($conversation) => $conversation->subject, $conversations)) ?: 'nothing').'.');
    }

    protected function assertRows(array $conversations)
    {
        $this->assertSame($this->idsOf($conversations), $this->js('JSON.stringify([...document.querySelectorAll("[data-app-list] .conv-row")].map(row => Number(row.dataset.conversation_id)).sort((a, b) => a - b))'));
    }

    private function idsOf(array $conversations)
    {
        $ids = array_map(fn ($conversation) => (int) $conversation->id, $conversations);
        sort($ids);

        return json_encode($ids);
    }

    protected function assertUnreadCount($path, $count)
    {
        $this->waitFor('document.querySelector(\'.app-folder-link[href$="'.$path.'"] .active-count\')?.textContent.trim() === "'.$count.'"', 'The sidebar says '.$count.' unread in '.$path.'.');
    }
}
