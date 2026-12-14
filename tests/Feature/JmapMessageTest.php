<?php

namespace Tests\Feature;

use App\Conversation;
use App\Inbox\Changes;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A conversation's history through the API (Message/query, Message/get), as the browser draws
 * it: messages, notes, drafts and events, with what the page showed of each.
 */
class JmapMessageTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex', 'last_name' => 'Agent']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
        Changes::forget();
    }

    protected function conversation($html = '<p>Where is my order?</p>')
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'My order', 'body' => $html, 'html' => true,
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    /**
     * The history: its IDs, then the messages.
     */
    protected function history(Conversation $conversation, array $query = [], $user = null)
    {
        $responses = $this->jmap([
            ['Message/query', array_merge(['filter' => ['conversationId' => (string) $conversation->id]], $query), 'q'],
            ['Message/get', ['#ids' => ['resultOf' => 'q', 'name' => 'Message/query', 'path' => '/ids']], 'g'],
        ], $user);
        $this->assertSame('Message/get', $responses['g'][0], json_encode($responses['g'][1]));

        return $responses['g'][1]['list'];
    }

    public function testAConversationsHistoryIsItsMessagesNotesAndEventsOldestFirst()
    {
        $conversation = $this->conversation();
        $reply = $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>It ships today.</p>', 'status' => Conversation::STATUS_PENDING]);
        $this->assertSame('success', $reply['status'], json_encode($reply));
        $this->result('Conversation/set', ['update' => [(string) $conversation->id => ['status' => Conversation::STATUS_CLOSED]]]);
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Checked with the warehouse</p>', 'is_note' => 1]);

        $messages = $this->history($conversation);
        $this->assertSame([Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_LINEITEM, Thread::TYPE_NOTE], array_column($messages, 'type'), json_encode(array_column($messages, 'eventHtml')));
        [$question, $answer, $event, $note] = $messages;

        $this->assertSame((string) $conversation->id, $question['conversationId']);
        $this->assertTrue($question['isFirst']);
        $this->assertSame(['customer', 'Casey Customer', 'CC'], [$question['author']['type'], $question['author']['name'], $question['author']['initials']]);
        $this->assertStringContainsString('Where is my order?', $question['bodyHtml']);
        $this->assertSame('casey@customer.example.org', $question['headers']['from']);
        $this->assertFalse($question['headers']['showFrom'], 'The customer’s usual address.');
        $this->assertFalse($question['mayDelete'], 'Only notes are deleted.');

        $this->assertSame(['user', 'Alex Agent', (string) $this->agent->id], [$answer['author']['type'], $answer['author']['name'], $answer['createdByUserId']]);
        $this->assertSame(Conversation::STATUS_PENDING, $answer['status'], 'The status the reply left.');
        $this->assertStringContainsString('It ships today.', $answer['bodyHtml']);
        $this->assertSame(['casey@customer.example.org'], $answer['headers']['to']);
        $this->assertFalse($answer['mayEdit'], 'Only notes are edited.');

        $this->assertNull($event['author'], 'An event says who in its sentence.');
        $this->assertNull($event['bodyHtml']);
        $this->assertSame(Thread::ACTION_TYPE_STATUS_CHANGED, $event['actionType']);
        $this->assertStringContainsString('Closed', $event['eventHtml']);

        $this->assertNull($note['headers'], 'A note goes to nobody.');
        $this->assertTrue($note['mayDelete'], 'The user’s own note, not the first message.');

        $this->assertSame(array_reverse(array_column($messages, 'id')), array_column($this->history($conversation, ['sort' => [['property' => 'createdAt', 'isAscending' => false]]]), 'id'), 'Newest first, as the email view shows it.');
        $this->assertSame([$answer['id']], $this->result('Message/query', ['filter' => ['conversationId' => (string) $conversation->id], 'position' => 1, 'limit' => 1])['ids']);
    }

    public function testADraftIsShownAsWritten()
    {
        $conversation = $this->conversation();
        $draft = $this->saveDraft($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Half an answer</p>']);
        $this->assertSame('success', $draft['status'], json_encode($draft));

        $shown = collect($this->history($conversation))->firstWhere('state', Thread::STATE_DRAFT);
        $this->assertSame(Thread::TYPE_MESSAGE, $shown['type']);
        $this->assertStringContainsString('Half an answer', $shown['bodyHtml']);
        $this->assertNull($shown['headers'], 'Not sent to anyone yet.');
    }

    public function testImagesFromOtherServersAreLeftOutAndCounted()
    {
        $conversation = $this->conversation('<p>See the box</p><img src="https://images.example.net/box.jpg">');

        $question = $this->history($conversation)[0];
        $this->assertStringContainsString('data-blocked-src="https://images.example.net/box.jpg"', $question['bodyHtml']);
        $this->assertDoesNotMatchRegularExpression('/\ssrc="https:/', $question['bodyHtml']);
        $this->assertSame(['count' => 1, 'customerName' => 'Casey Customer', 'customerId' => (string) $conversation->customer_id], $question['externalImages']);
    }

    public function testOnlyConversationsTheUserSeesHaveAHistoryForThem()
    {
        $conversation = $this->conversation();
        $outsider = $this->createUser();
        $this->createMailbox([$outsider]);
        $thread_id = (string) $conversation->threads()->first()->id;

        $this->assertSame([], $this->result('Message/query', ['filter' => ['conversationId' => (string) $conversation->id]], $outsider)['ids']);
        $this->assertSame([$thread_id], $this->result('Message/get', ['ids' => [$thread_id]], $outsider)['notFound']);
        $this->assertSame([$thread_id], array_column($this->result('Message/get', ['ids' => [$thread_id]])['list'], 'id'));
    }

    /**
     * The page draws the conversation at once from the history it carries
     * (BrowserApp::paneData()), with its toolbar and customer; printed or embedded, the
     * conversation alone (drawn by the browser without the app around it).
     */
    public function testTheConversationsPageCarriesItsHistory()
    {
        $conversation = $this->conversation();
        $page = $this->actingAs($this->agent)->get(route('conversations.view', ['id' => $conversation->id]))->assertOk()
            ->assertSee('app-inbox-data', false)->assertDontSee('app-pane-data', false)->assertDontSee('id="conv-layout-main"', false);
        foreach (['print', 'x_embed'] as $alone) {
            $this->actingAs($this->agent)->get(route('conversations.view', ['id' => $conversation->id, $alone => 1]))->assertOk()
                ->assertSee('app-pane-data', false)->assertSee('data-app-routes', false)->assertDontSee('app-inbox-data', false)
                ->assertDontSee('id="app-sidebar"', false);
        }

        $responses = array_column($this->inboxData($page)['pane'], null, 2);
        $this->assertSame((string) $conversation->id, $responses['c'][1]['list'][0]['id']);
        $this->assertStringContainsString('Where is my order?', $responses['g0'][1]['list'][0]['bodyHtml']);
        $this->assertSame((string) $conversation->id, $responses['d'][1]['list'][0]['id']);
        $this->assertSame((string) $conversation->customer_id, $responses['cu'][1]['list'][0]['id']);
        // Their previous conversations: this one alone.
        $this->assertSame([(string) $conversation->id], $responses['pq'][1]['ids']);
    }

    /**
     * A message without the empty space emails pile up, its signature apart (shown folded).
     */
    public function testTheSignatureIsApartAndEmptySpaceLeftOut()
    {
        $conversation = $this->conversation();
        $thread = $conversation->threads()->first();
        $thread->body = '<p>&nbsp;</p><div>Yes, that works.</div><div class="gmail_signature">Jordan Lee<br>Example Ltd</div><p>&nbsp;</p><p><br></p>';
        $thread->save();

        $question = $this->history($conversation)[0];
        $this->assertStringContainsString('Yes, that works.', $question['bodyHtml']);
        $this->assertStringNotContainsString('<p>&nbsp;</p>', $question['bodyHtml']);
        $this->assertStringNotContainsString('Jordan Lee', $question['bodyHtml']);
        $this->assertStringContainsString('Jordan Lee<br>Example Ltd', $question['signatureHtml']);
    }

    /**
     * A note edited (its text before kept) and deleted; only notes are, and messages are sent
     * from the composer, not made here.
     */
    public function testANoteIsEditedAndDeleted()
    {
        $this->agent = $this->createUser(['first_name' => 'Erin', 'last_name' => 'Editor', 'permissions' => [\App\User::PERM_EDIT_CONVERSATIONS => true]]);
        $this->mailbox->users()->attach($this->agent->id);
        $conversation = $this->conversation();
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>First thought</p>', 'is_note' => 1]);
        $id = (string) $conversation->threads()->where('type', Thread::TYPE_NOTE)->first()->id;
        $update = fn ($patch) => $this->result('Message/set', ['update' => [$id => $patch]]);

        $this->assertSame(['invalidProperties', 'Message cannot be empty'], array_values(array_intersect_key($update(['bodyHtml' => ''])['notUpdated'][$id], ['type' => 1, 'description' => 1])));
        $this->assertSame(['subject'], $update(['subject' => 'Notes'])['notUpdated'][$id]['properties']);
        $this->assertSame('invalidProperties', $update(['bodyMarkdown' => 'Second thought'])['notUpdated'][$id]['type'], 'Edited as it was written: rich text.');
        $this->assertSame([$id => null], $update(['bodyHtml' => '<p>Second thought</p>'])['updated']);

        $note = collect($this->history($conversation))->firstWhere('id', $id);
        $this->assertStringContainsString('Second thought', $note['bodyHtml']);
        $this->assertSame('you', $note['edited']['byName'], 'Edited by you.');
        $this->assertStringContainsString('First thought', $note['edited']['originalHtml']);
        $this->assertTrue($note['mayEdit']);

        $question = (string) $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first()->id;
        $answer = $this->result('Message/set', ['destroy' => [$id, $question, '999999'], 'create' => ['k' => ['bodyHtml' => '<p>Hi</p>']]]);
        $this->assertSame([$id], $answer['destroyed']);
        $this->assertSame(['forbidden', 'notFound'], [$answer['notDestroyed'][$question]['type'], $answer['notDestroyed']['999999']['type']]);
        $this->assertSame('notFound', $answer['notCreated']['k']['type'], 'A draft is written in a conversation.');
        $this->assertNull(Thread::find($id));
        $this->assertNotNull(Thread::find($question));

        $other = $this->createUser(['permissions' => [\App\User::PERM_EDIT_CONVERSATIONS => true]]);
        $this->mailbox->users()->attach($other->id);
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Mine</p>', 'is_note' => 1]);
        $mine = (string) $conversation->threads()->where('type', Thread::TYPE_NOTE)->first()->id;
        $this->assertFalse(collect($this->history($conversation, [], $other))->firstWhere('id', $mine)['mayEdit'], 'Another agent’s note.');
        $this->assertSame('forbidden', $this->result('Message/set', ['update' => [$mine => ['bodyHtml' => '<p>Theirs</p>']]], $other)['notUpdated'][$mine]['type']);
    }

    /**
     * A reply that failed is sent again (its Retry); one in a conversation the user doesn't see
     * isn't found.
     */
    public function testAFailedReplyIsSentAgain()
    {
        $conversation = $this->conversation();
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Our answer</p>']);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        \DB::table('jobs')->where('queue', 'emails')->delete();
        $reply->send_status = \App\SendLog::STATUS_SEND_ERROR;
        $reply->updateSendStatusData(['msg' => '550 Mailbox unavailable']);
        $reply->save();
        $this->assertTrue(collect($this->history($conversation))->firstWhere('id', (string) $reply->id)['sendError']['canRetry']);
        $sent = count($this->sentEmailsTo('casey@customer.example.org'));

        $this->assertSame([(string) $reply->id], $this->result('Message/retry', ['ids' => [(string) $reply->id]])['retried']);
        $this->assertCount($sent + 1, $this->sentEmailsTo('casey@customer.example.org'));
        $reply->refresh();
        $this->assertSame(\App\SendLog::STATUS_ACCEPTED, (int) $reply->send_status);
        $this->assertSame('', $reply->getSendStatusData()['msg'] ?? '');
        $this->assertNull(collect($this->history($conversation))->firstWhere('id', (string) $reply->id)['sendError']);

        $outsider = $this->createUser();
        $elsewhere = $this->createMailbox([$outsider]);
        $this->receiveEmail($elsewhere, $this->makeEmail(['from' => 'pat@customer.example.org', 'to' => $elsewhere->email]));
        $theirs = (string) Conversation::where('mailbox_id', $elsewhere->id)->first()->threads()->first()->id;
        $this->assertSame('notFound', $this->result('Message/retry', ['ids' => [$theirs]])['notRetried'][$theirs]['type']);
    }

    public function testMessagesAreAskedForByConversation()
    {
        $this->assertSame('unsupportedFilter', $this->failure('Message/query', ['filter' => ['type' => 1]]));
        $this->assertSame('unsupportedSort', $this->failure('Message/query', ['filter' => ['conversationId' => '1'], 'sort' => [['property' => 'type']]]));
        $this->assertSame('requestTooLarge', $this->failure('Message/get', []), 'Not every message at once.');
    }
}
