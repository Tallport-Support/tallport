<?php

namespace Tests\Feature;

use App\Conversation;
use App\Livewire\ConversationComposer;
use App\Telegram\Telegram;
use App\Thread;
use Livewire\Livewire;
use Tests\FeatureTestCase;

/**
 * The chat view of a channel's conversation (Telegram, Nostr; email shows as email): the composer
 * docked and open. The browser draws the history (public/js/app/pane.js) from the API.
 */
class ConversationChatViewTest extends FeatureTestCase
{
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

    public function testEmailShowsAsEmailAndChannelsAsChats()
    {
        // Email: the email view (the composer opens on request).
        $this->actingAs($this->agent)->get($this->conversation->url())->assertOk()
            ->assertSee('data-app-server-pane', false)->assertDontSee('conv-composer-docked', false);

        // Telegram: the chat view, its composer docked below the history.
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $this->actingAs($this->agent)->get($this->conversation->url())->assertOk()
            ->assertSee('data-app-server-pane', false)->assertSee('conv-composer-docked', false);
        // The browser takes the view from the conversation's channel.
        $this->assertSame(Telegram::CHANNEL, $this->actingAs($this->agent)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [['Conversation/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'ids' => [(string) $this->conversation->id], 'properties' => ['channel']], 'c']],
        ])->json('methodResponses.0.1.list.0.channel'));
    }

    public function testTheComposerStaysOpenAndSwitches()
    {
        $composer = Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation, 'chat' => true])
            ->assertSet('mode', 'reply');

        // Empty: the toolbar's Note switches it; a discarded note leaves a reply open.
        $composer->call('open', 'note')->assertSet('mode', 'note')
            ->call('discard')->assertSet('mode', 'reply');

        // Written: Note turns it into a note, Reply back into a reply, the text kept.
        $composer->set('body', '<p>Half a reply</p>')->call('open', 'note')->assertSet('mode', 'note')->assertSet('body', '<p>Half a reply</p>')
            ->call('open', 'reply')->assertSet('mode', 'reply')->assertSet('body', '<p>Half a reply</p>');

        // Sent: no page load; the history shows it, the composer is ready for the next one.
        $composer->call('send')->assertReturned(true)->assertNoRedirect()
            ->assertDispatched('conversation-thread-created')->assertDispatched('fruit-editor-set')
            ->assertSet('body', '')->assertSet('mode', 'reply');

        // The email view opens on request only.
        Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation])->assertSet('mode', '');
    }

    /**
     * A reply being written isn't a message in a chat: its draft isn't in the history, and it's
     * back in the composer (for the one who wrote it) when the chat opens again.
     */
    public function testDraftsStayInTheComposer()
    {
        $composer = Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation, 'chat' => true])
            ->set('body', '<p>Half a reply</p>')->call('saveDraft');
        $draft = $this->conversation->threads()->where('state', Thread::STATE_DRAFT)->first();
        $this->assertNotNull($draft);

        Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation->fresh(), 'chat' => true])
            ->assertSet('thread_id', $draft->id)->assertSet('body', '<p>Half a reply</p>');
        // Someone else's draft isn't theirs to continue.
        $colleague = $this->createUser();
        $this->mailbox->users()->attach($colleague->id);
        Livewire::actingAs($colleague)->test(ConversationComposer::class, ['conversation' => $this->conversation->fresh(), 'chat' => true])
            ->assertSet('body', '');
    }

    public function testTheChatComposerOnlySends()
    {
        // A message leaves the status as it is (the toolbar's), and stays in the conversation.
        $this->agent->reply_status = Conversation::STATUS_CLOSED;
        $this->agent->save();

        $composer = Livewire::actingAs($this->agent->fresh())->test(ConversationComposer::class, ['conversation' => $this->conversation, 'chat' => true])
            ->assertSet('status', Conversation::STATUS_ACTIVE)
            ->assertSeeHtml('f-editor--inline')->assertSeeHtml('data-fruit-enter="submit"')->assertSeeHtml('f-composer__send')->assertDontSeeHtml('btn-reply-submit')
            // The pickers open above the field, docked at the bottom, not below it.
            ->assertSeeHtml('f-floating-disclosure--above editor-picker saved-replies-picker')->assertDontSeeHtml('dropdown-send-status')->assertDontSeeHtml('name="status"');
        // The text comes with the send (the browser may have cleared the editor already).
        $composer->set('body', '')->call('send', null, '<p>On it.</p>')->assertReturned(true)->assertNoRedirect();
        $this->assertSame('<p>On it.</p>', $this->conversation->threads()->where('type', \App\Thread::TYPE_MESSAGE)->orderBy('id', 'desc')->value('body'));
        $this->assertSame(Conversation::STATUS_ACTIVE, $this->conversation->fresh()->status);

        // The email view keeps the user's choices.
        Livewire::actingAs($this->agent->fresh())->test(ConversationComposer::class, ['conversation' => $this->conversation])
            ->call('open', 'reply')->assertSet('status', Conversation::STATUS_CLOSED)->assertSeeHtml('dropdown-send-status')->assertSeeHtml('data-fruit-enter="newline"')->assertDontSeeHtml('f-editor--inline')->assertDontSeeHtml('f-floating-disclosure--above');
    }

    public function testTheEditorAllowsTheChannelsFormatting()
    {
        $composer = fn () => Livewire::actingAs($this->agent)->test(ConversationComposer::class, ['conversation' => $this->conversation->fresh(), 'chat' => true]);

        // Email: everything.
        $composer()->assertDontSeeHtml('data-fruit-formats');

        // Telegram: what Telegram carries; a note (internal) has everything.
        $this->conversation->channel = Telegram::CHANNEL;
        $this->conversation->save();
        $composer()->assertSeeHtml('data-fruit-formats="bold italic link blockquote"')
            ->call('open', 'note')->assertDontSeeHtml('data-fruit-formats');

        // Nostr: plain text.
        $this->conversation->channel = \App\Nostr\Nostr::channel();
        $this->conversation->save();
        $composer()->assertSeeHtml('data-fruit-formats=""');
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
