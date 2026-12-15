<?php

namespace Tests\Feature;

use App\Conversation;
use App\Telegram\Telegram;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The chat view of a channel's conversation (Telegram, Nostr; email shows as email): the composer
 * docked and open. The browser draws the history (public/js/app/pane.js) from the API.
 */
class ConversationChatViewTest extends FeatureTestCase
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

    protected function composer($user = null)
    {
        return $this->result('Composer/get', ['ids' => [(string) $this->conversation->id]], $user)['list'][0];
    }

    public function testEmailShowsAsEmailAndChannelsAsChats()
    {
        // Email: the email view (the composer opens on request).
        $this->assertNull($this->paneData($this->actingAs($this->agent)->get($this->conversation->url()))['conversation']['channel']);
        $this->assertFalse($this->composer()['chat']);

        // Telegram: the chat view, its composer docked below the history (public/js/app/composer.js).
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $this->assertTrue($this->composer()['chat']);
        // The browser takes the view from the conversation's channel.
        $this->assertSame(Telegram::CHANNEL, $this->result('Conversation/get', ['ids' => [(string) $this->conversation->id], 'properties' => ['channel']])['list'][0]['channel']);
    }

    /**
     * A reply being written isn't a message in a chat (public/js/app/pane.js leaves drafts out):
     * the browser puts the user's own back in the composer when the chat opens again.
     */
    public function testDraftsStayInTheComposer()
    {
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $id = $this->result('Message/set', ['create' => ['d' => ['conversationId' => (string) $this->conversation->id, 'kind' => 'reply', 'bodyHtml' => '<p>Half a reply</p>']]])['created']['d']['id'];

        $draft = collect($this->result('Message/get', ['ids' => [$id], 'properties' => ['state', 'createdByUserId', 'draft']])['list'])->first();
        $this->assertSame([Thread::STATE_DRAFT, (string) $this->agent->id, '<p>Half a reply</p>'], [$draft['state'], $draft['createdByUserId'], $draft['draft']['body']]);
    }

    public function testTheChatComposerOnlySends()
    {
        // A message leaves the status as it is (the toolbar's), and stays in the conversation.
        $this->agent->reply_status = Conversation::STATUS_CLOSED;
        $this->agent->save();
        $this->assertSame(Conversation::STATUS_CLOSED, $this->composer()['status'], 'The email view keeps the user\'s choices.');

        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $composer = $this->composer();
        $this->assertSame(Conversation::STATUS_ACTIVE, $composer['status']);
        $sent = $this->result('Message/send', ['send' => ['m' => [
            'conversationId' => (string) $this->conversation->id, 'kind' => 'reply', 'bodyHtml' => '<p>On it.</p>',
            'submissionKey'  => (string) \Illuminate\Support\Str::uuid(), 'status' => $composer['status'],
        ]]])['sent']['m'];
        $this->assertSame('<p>On it.</p>', Thread::find($sent['id'])->body);
        $this->assertSame(Conversation::STATUS_ACTIVE, $this->conversation->fresh()->status);
    }

    /**
     * A reply's formatting, as the channel carries it (a note, internal, has everything).
     */
    public function testTheEditorAllowsTheChannelsFormatting()
    {
        // Email: everything.
        $this->assertNull($this->composer()['formats']);

        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $this->assertSame(['bold', 'italic', 'link', 'blockquote'], $this->composer()['formats']);

        // Nostr: plain text.
        $this->conversation->channel = \App\Nostr\Nostr::channel();
        $this->conversation->save();
        $this->assertSame([], $this->composer()['formats']);
    }

    public function testAPersonsMessagesMinutesApartAreGrouped()
    {
        $first = $this->conversation->threads()->first();
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Re: Broken zipper',
            'in_reply_to' => $first->message_id,
        ]));
        $second = $this->conversation->threads()->orderBy('id', 'desc')->first();
        $this->assertSame($this->conversation->id, $second->conversation_id);
        $this->assertTrue(Thread::continues($second, $first));

        // Not after a gap.
        $second->created_at = $first->created_at->copy()->addMinutes(10);
        $this->assertFalse(Thread::continues($second, $first));
    }
}
