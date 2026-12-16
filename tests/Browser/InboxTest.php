<?php

namespace Tests\Browser;

use App\Conversation;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * A folder's list: opening folders, and what a change does to the list it's made in.
 */
class InboxTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_the_subject_stands_out_more_than_the_sender_even_when_unread()
    {
        [$open, $unread] = $this->receiveEmails('Order', 'Delivery');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$open->number);
        $this->waitForRows([$open, $unread]);

        $weight = fn ($selector) => $this->js('Number(getComputedStyle(document.querySelector(".conv-row__link'.$selector.'")).fontWeight)');
        $sender = $weight('[aria-current] .f-item-row__title');
        $subject = $weight('[aria-current] .conv-row__subject');
        $this->assertSame($sender, $weight('[data-unread] .f-item-row__title'));
        $this->assertGreaterThan($sender, $subject);
        $this->assertGreaterThan($subject, $weight('[data-unread] .conv-row__subject'));
    }

    public function test_chat_and_attachment_icons_do_not_add_a_line_to_the_conversation_row()
    {
        [$email, $chat] = $this->receiveEmails('Order', 'Delivery');
        $chat->channel = config('nostr.channel');
        $chat->has_attachments = true;
        $chat->save();
        $this->signIn($this->user);

        $this->open('/mailbox/support/unassigned/'.$email->number);
        $this->waitForRows([$email, $chat]);

        $this->waitForElement('.conv-row .conv-channel svg');
        $this->waitForElement('.conv-row svg[aria-label="Attachments"]');
        $this->assertSame(1, $this->js('new Set([...document.querySelectorAll(".conv-row")].map(row => row.offsetHeight)).size'));
    }

    public function test_folders_show_their_conversations()
    {
        // With another mailbox there's All Mailboxes, with Sent.
        $this->createMailbox([$this->user], ['name' => 'Sales']);
        [$closed, $mine, $waiting] = $this->receiveEmails('Closed', 'Mine', 'Waiting');
        $closed->changeStatus(Conversation::STATUS_CLOSED, $this->user);
        $mine->changeUser($this->user->id, $this->user);
        $this->sendReply($this->user, ['conversation_id' => $closed->id, 'mailbox_id' => $this->mailbox->id, 'body' => '<p>Done.</p>', 'status' => Conversation::STATUS_CLOSED, 'user_id' => -1]);
        $this->signIn($this->user);

        $this->open('/mailbox/support/unassigned');
        $this->waitForRows([$waiting]);
        $this->openFolder('/mailbox/support/mine');
        $this->waitForRows([$mine]);
        $this->openFolder('/mailbox/support/closed');
        $this->waitForRows([$closed]);
        $this->openFolder('/mailbox/all/sent');
        $this->waitForRows([$closed]);
        $this->openFolder('/mailbox/support/assigned');
        $this->waitForRows([]);
        $this->waitForElement('.f-empty-state');

        // As does an address opened by itself.
        $this->open('/mailbox/all/sent');
        $this->waitForRows([$closed]);
    }

    public function test_closing_a_conversation_takes_only_its_row_from_the_list()
    {
        [$first, $second, $third] = $this->receiveEmails('First', 'Second', 'Third');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$second->number);
        $this->waitForRows([$first, $second, $third]);

        $this->network(latency: 400);
        $this->watchList();
        $this->chooseStatus(Conversation::STATUS_CLOSED);
        $this->waitForRows([$first, $third]);
        $this->waitFor('!document.querySelector(".conv-row[inert]")', 'The row has left.');
        $this->settle();

        $seen = $this->js('window.watched');
        $this->assertSame(2, $seen['fewest'], 'The others stayed all the while.');
        $this->assertSame(1, $seen['lists'], 'The list wasn\'t drawn anew.');
        $this->assertTrue($seen['faded'], 'Its row left with an animation.');
        $this->assertEquals(Conversation::STATUS_CLOSED, $second->fresh()->status);
        // On to the one below it.
        $this->waitForPath('/mailbox/support/unassigned/'.$first->number);
        $this->assertUnreadCount('/mailbox/support/unassigned', 1);
    }

    public function test_undo_puts_a_closed_conversation_back()
    {
        [$first, $second] = $this->receiveEmails('First', 'Second');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$first->number);
        $this->waitForRows([$first, $second]);

        $this->chooseStatus(Conversation::STATUS_CLOSED);
        $this->waitForRows([$second]);
        $this->click('.f-toast button', 'Undo');
        $this->waitForRows([$first, $second]);
        $this->settle();

        $this->assertRows([$first, $second]);
        $this->assertEquals(Conversation::STATUS_ACTIVE, $first->fresh()->status);
    }

    public function test_the_last_conversation_leaves_an_empty_folder()
    {
        [$only] = $this->receiveEmails('Only');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$only->number);
        $this->waitForRows([$only]);

        $this->chooseStatus(Conversation::STATUS_CLOSED);
        $this->waitForRows([]);
        $this->waitForElement('[data-app-list] .f-empty-state');
        $this->openFolder('/mailbox/support/closed');
        $this->waitForRows([$only]);
    }

    public function test_selected_conversations_change_together()
    {
        [$first, $second, $third] = $this->receiveEmails('First', 'Second', 'Third');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $this->waitForRows([$first, $second, $third]);

        foreach ([$first, $third] as $conversation) {
            $this->js('document.getElementById("cb-'.$conversation->id.'").click()');
        }
        $this->click('#conversations-bulk-actions .conv-user > summary');
        $this->click('#conversations-bulk-actions .conv-user [data-user_id="'.$this->user->id.'"]');
        $this->waitForRows([$second]);
        $this->openFolder('/mailbox/support/mine');
        $this->waitForRows([$first, $third]);
        $this->settle();

        $this->assertEquals([$this->user->id, null, $this->user->id], [$first->fresh()->user_id, $second->fresh()->user_id, $third->fresh()->user_id]);
    }

    public function test_a_conversation_is_moved_to_another_mailbox()
    {
        $sales = $this->createMailbox([$this->user], ['name' => 'Sales']);
        [$first, $second] = $this->receiveEmails('First', 'Second');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$first->number);
        $this->waitForRows([$first, $second]);

        $this->click('.conv-more-actions > summary');
        $this->click('.conv-more-actions .conv-move');
        $this->select('#move-conv-mailbox-id', $sales->id);
        $this->click('dialog[open] .btn-move-conv');
        $this->waitForElement('.f-toast', 'Conversation moved');
        $this->waitForNoElement('dialog[open]');
        $this->openFolder('/mailbox/support/unassigned');
        $this->waitForRows([$second]);
        $this->openFolder('/mailbox/sales/unassigned');
        $this->waitForRows([$first]);

        $this->assertEquals($sales->id, $first->fresh()->mailbox_id);
    }

    public function test_a_new_message_shows_as_it_comes()
    {
        [$first] = $this->receiveEmails('First');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $this->waitForRows([$first]);
        $this->settle();

        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'second@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Second']));
        $this->waitForRows([$first, Conversation::where('subject', 'Second')->sole()]);
        // The first is read: it's open.
        $this->assertUnreadCount('/mailbox/support/unassigned', 1);
    }

    /**
     * Watch the list at every frame from here (window.watched): the fewest rows it had, how many
     * times it was drawn anew, and whether a row faded as it left.
     */
    protected function watchList()
    {
        $this->js('(() => { const list = document.querySelector("[data-app-list]"); const lists = new Set(); const seen = window.watched = {fewest: Infinity, lists: 0, faded: false};'
            .' const look = () => { const rows = [...list.querySelectorAll(".conv-row")]; lists.add(list.querySelector(".conv-list__items")); seen.lists = lists.size;'
            .' seen.fewest = Math.min(seen.fewest, rows.length); seen.faded ||= rows.some(row => row.inert && Number(getComputedStyle(row).opacity) < 1); requestAnimationFrame(look); }; look(); })()');
    }
}
