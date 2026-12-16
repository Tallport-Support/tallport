<?php

namespace Tests\Browser;

use App\TeamMessage;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * Team Chat while working elsewhere: a colleague's message shows beside the logo as it's written,
 * until it's read or dismissed.
 */
class TeamChatTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_the_sidebar_keeps_its_layout_when_opening_team_chat()
    {
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $this->waitForElement('.app-team-chat-link');
        $measure = 'Array.from(document.querySelectorAll("#app-sidebar .f-sidebar__item"), item => [item.offsetTop, item.offsetHeight, getComputedStyle(item).fontSize])';
        $inbox = $this->js($measure);

        $this->click('.app-team-chat-link');
        $this->waitForElement('.team-room');

        $this->assertSame($inbox, $this->js($measure));
    }

    public function test_a_colleagues_message_shows_beside_the_logo()
    {
        $ann = $this->createUser(['first_name' => 'Ann', 'last_name' => 'Lee']);
        $this->mailbox->users()->attach($ann);
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $height = $this->js('document.querySelector(".app-workspace__brand").offsetHeight');
        $this->assertNull($this->js('document.querySelector(".team-notice a")'));

        $this->write($ann, 'Can someone take the refund for order 1042? The customer has called twice and I have no access.');
        $this->waitForNotice('Ann Can someone take the refund');
        $this->assertSame($height, $this->js('document.querySelector(".app-workspace__brand").offsetHeight'), 'The row is as high as before.');

        // Dismissed, also on the next page; the next message shows.
        $this->click('.team-notice__dismiss');
        $this->waitForNoElement('.team-notice a');
        $this->open('/mailbox/support/closed');
        $this->waitForElement('.app-team-chat-badge:not([hidden])');
        $this->assertNull($this->js('document.querySelector(".team-notice a")'));
        $this->write($ann, 'Solved.');
        $this->waitForNotice('Ann Solved.');

        // It leads to the room, where it's read.
        $this->click('.team-notice a');
        $this->waitForPath('/chat/'.$this->mailbox->id);
        $this->waitForNoElement('.team-notice a');
        $this->waitForNoElement('.app-team-chat-badge:not([hidden])');
        $this->openFolder('/mailbox/support/mine');
        $this->assertNull($this->js('document.querySelector(".team-notice a")'));
    }

    private function write($user, $text)
    {
        $message = TeamMessage::create(['mailbox_id' => $this->mailbox->id, 'user_id' => $user->id, 'body' => $text]);
        \App\Events\RealtimeTeamMessage::dispatchSelf($message);
    }

    private function waitForNotice($text)
    {
        $this->waitFor('document.querySelector(".team-notice a")?.textContent.replace(/\s+/g, " ").trim().startsWith('.json_encode($text).')', 'Beside the logo: '.$text);
    }
}
