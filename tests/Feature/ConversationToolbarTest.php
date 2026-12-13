<?php

namespace Tests\Feature;

use App\Conversation;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The open conversation's toolbar and heading, drawn by the browser (public/js/app/toolbar.js,
 * pane.js) from the conversation and its details (Details/get), changed through the API.
 */
class ConversationToolbarTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Broken zipper',
        ]));
        $this->conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
    }

    protected function details($user = null)
    {
        return $this->result('Details/get', ['ids' => [(string) $this->conversation->id]], $user)['list'][0];
    }

    public function testWhatTheUserMayDo()
    {
        $actions = $this->details()['actions'];
        $this->assertSame(['reply', 'note', 'forward', 'delete', 'follow', 'merge', 'move', 'print'], array_keys($actions));
        $this->assertTrue($actions['reply'] && $actions['note'] && $actions['merge']);
        // Agents may not delete conversations by default; moving needs another mailbox.
        $this->assertFalse($actions['delete']);
        $this->assertFalse($actions['move']);
        $admin = $this->createAdmin();
        $this->createMailbox([$this->agent]);
        $this->assertTrue($this->details($admin)['actions']['delete']);
        $this->assertTrue($this->details()['actions']['move']);

        // A chat isn't merged.
        $this->conversation->channel = \App\Telegram\Telegram::CHANNEL;
        $this->conversation->save();
        $this->assertFalse($this->details()['actions']['merge']);
    }

    /**
     * Not Spam: back to the status it had before.
     */
    public function testNotSpamGoesBackToTheStatusBefore()
    {
        $id = (string) $this->conversation->id;
        $this->assertNull($this->details()['unspamStatus']);
        $this->result('Conversation/set', ['update' => [$id => ['status' => Conversation::STATUS_PENDING]]]);
        $this->result('Conversation/set', ['update' => [$id => ['status' => Conversation::STATUS_SPAM]]]);
        $this->assertSame(Conversation::STATUS_PENDING, $this->details()['unspamStatus']);
    }

    public function testFollows()
    {
        $id = (string) $this->conversation->id;
        $follow = fn ($on) => $this->result('Conversation/set', ['update' => [$id => ['isFollowing' => $on]]]);
        $following = fn () => $this->result('Conversation/get', ['ids' => [$id], 'properties' => ['isFollowing']])['list'][0]['isFollowing'];

        $this->assertFalse($following());
        $follow(true);
        $this->assertTrue($this->conversation->fresh()->isUserFollowing($this->agent->id));
        $this->assertTrue($following());
        $follow(false);
        $this->assertFalse($this->conversation->fresh()->isUserFollowing($this->agent->id));
        $this->assertFalse($following());
        $this->assertSame(['isFollowing'], $follow('yes')['notUpdated'][$id]['properties']);
    }

    public function testTheHeadingNamesTheChannel()
    {
        // The heading the browser draws (public/js/app/pane.js): the mailbox's address for email,
        // the channel for a chat, led by the customer's picture and name.
        $heading = fn () => $this->jmap([
            ['Conversation/get', ['ids' => [(string) $this->conversation->id], 'properties' => ['mailboxId', 'channel', 'channelName', 'customer']], 'c'],
            ['Mailbox/get', ['ids' => [(string) $this->mailbox->id]], 'm'],
        ]);
        $answer = $heading();
        $this->assertSame([null, null], [$answer['c'][1]['list'][0]['channelName'], $answer['c'][1]['list'][0]['channel']]);
        $this->assertSame([$this->mailbox->name, $this->mailbox->email], [$answer['m'][1]['list'][0]['name'], $answer['m'][1]['list'][0]['email']]);

        $this->conversation->channel = \App\Telegram\Telegram::CHANNEL;
        $this->conversation->save();
        $conversation = $heading()['c'][1]['list'][0];
        $this->assertSame('Telegram', $conversation['channelName']);
        $this->assertSame(['CC', 'Casey Customer'], [$conversation['customer']['initials'], $conversation['customer']['name']]);
        $this->assertTrue($this->conversation->hasChannel());
    }

    public function testOutsiderIsForbidden()
    {
        $outsider = $this->createUser();
        $id = (string) $this->conversation->id;
        $this->assertSame([$id], $this->result('Conversation/get', ['ids' => [$id]], $outsider)['notFound']);
        $this->assertSame('notFound', $this->result('Conversation/set', ['update' => [$id => ['subject' => 'Mine now']]], $outsider)['notUpdated'][$id]['type']);
        $this->assertSame([$id], $this->result('Details/get', ['ids' => [$id]], $outsider)['notFound']);
        $this->assertSame('notFound', $this->result('Details/set', ['update' => [$id => ['isOnLegalHold' => true]]], $outsider)['notUpdated'][$id]['type']);
        $this->assertSame('notFound', $this->failure('Conversation/open', ['id' => $id], $outsider));
    }

    public function testStarsAndRenames()
    {
        // The heading's star and subject (public/js/app/pane.js) change it through the API.
        $id = (string) $this->conversation->id;
        $set = fn ($patch) => $this->jmap([['Conversation/set', ['update' => [$id => $patch]], 's'], ['Conversation/get', ['ids' => [$id], 'properties' => ['subject', 'keywords']], 'c']]);
        $this->assertArrayNotHasKey('$flagged', $set([])['c'][1]['list'][0]['keywords']);

        // The sidebar's unread Starred count follows (the local inbox's sync).
        $starred = $this->mailbox->folders()->where('type', \App\Folder::TYPE_STARRED)->where('user_id', $this->agent->id)->first();
        $this->assertTrue($set(['keywords/$flagged' => true])['c'][1]['list'][0]['keywords']['$flagged']);
        $this->assertSame(1, \App\Misc\Sidebar::unreadCounts($this->agent)['folders'][$starred->id]);
        $this->assertTrue($this->conversation->isStarredByUser($this->agent->id));
        $set(['keywords/$flagged' => null]);
        $this->assertSame(0, \App\Misc\Sidebar::unreadCounts($this->agent)['folders'][$starred->id]);

        $this->assertSame('Zipper replaced', $set(['subject' => 'Zipper replaced'])['c'][1]['list'][0]['subject']);
        $this->assertSame('Zipper replaced', $this->conversation->fresh()->subject);
        $this->assertSame(['subject'], $set(['subject' => '  '])['s'][1]['notUpdated'][$id]['properties']);
    }

    public function testDetailsAreChangedOnlyAsAllowed()
    {
        $id = (string) $this->conversation->id;
        $set = fn ($patch) => $this->result('Details/set', ['update' => [$id => $patch]], $this->createAdmin())['notUpdated'][$id] ?? null;

        $this->assertSame(['actions'], $set(['actions' => []])['properties']);
        $this->assertSame(['isOnLegalHold'], $set(['isOnLegalHold' => 1])['properties']);
        $this->assertSame(['visitor/isBlocked'], $set(['visitor/isBlocked' => true])['properties'], 'Not a website chat.');
        $this->assertSame('invalidArguments', $this->failure('Details/set', ['create' => ['a' => []]]));
    }
}
