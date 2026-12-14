<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use Illuminate\Support\Facades\Storage;
use Tests\FeatureTestCase;

/**
 * Smaller features around conversations: undoing a sent reply, cloning a
 * conversation from a thread, in-app (web) notifications,
 * and the general file upload used by the editors.
 */
class ConversationExtrasTest extends FeatureTestCase
{
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function receiveConversation(array $options = [])
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(array_merge([
            'from'    => 'Casey Customer <casey@customer.example.org>',
            'to'      => $this->mailbox->email,
            'subject' => 'Question about my order',
        ], $options)));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function reply(Conversation $conversation, $user = null)
    {
        $this->sendReply($user ?: $this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Oops, wrong answer</p>',
        ]);

        return $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->orderBy('id', 'desc')->first();
    }

    // Undo.

    public function testUndoTurnsSentReplyBackIntoDraft()
    {
        $conversation = $this->receiveConversation();
        $reply = $this->reply($conversation);
        $this->assertSame($reply->id, session('flash_undo_floating')['thread_id'], 'Kept for the toast (Message/send).');

        $undone = $this->undoSend($this->agent, $reply);

        $this->assertSame([(string) $reply->id, (string) $conversation->id], [$undone['id'], $undone['conversationId']]);
        $this->assertStringContainsString('show_draft='.$reply->id, $undone['url'], 'Its page with the draft open.');
        $this->assertEquals(Thread::STATE_DRAFT, $reply->fresh()->state);
    }

    public function testUndoNeedsARecentReply()
    {
        $conversation = $this->receiveConversation();
        $reply = $this->reply($conversation);
        \DB::table('threads')->where('id', $reply->id)->update(['created_at' => now()->subMinutes(10)]);

        $this->assertSame(['error' => 'forbidden'], $this->undoSend($this->agent, $reply), 'Too late to undo.');
        $this->assertEquals(Thread::STATE_PUBLISHED, $reply->fresh()->state);
        $this->assertSame(['error' => 'notFound'], $this->mailboxApi($this->agent, 'Message/undo', ['id' => '999999']));
    }

    public function testOthersCannotUndoYourReply()
    {
        $conversation = $this->receiveConversation();
        $reply = $this->reply($conversation);
        $colleague = $this->createUser();
        $this->mailbox->users()->attach($colleague->id);

        $this->assertSame(['error' => 'forbidden'], $this->undoSend($colleague, $reply));
        $this->assertEquals(Thread::STATE_PUBLISHED, $reply->fresh()->state);
    }

    // Clone.

    public function testCloneConversationFromThread()
    {
        $conversation = $this->receiveConversation(['body' => 'Two questions in one email.']);
        $thread = $conversation->threads()->first();

        $cloned = $this->mailboxApi($this->agent, 'Conversation/clone', ['messageId' => (string) $thread->id]);

        $clone = Conversation::find($cloned['id']);
        $this->assertNotNull($clone, 'No clone was created.');
        $this->assertNotEquals($conversation->id, $clone->id);
        $this->assertSame('Question about my order', $clone->subject);
        $this->assertEquals($this->mailbox->id, $clone->mailbox_id);
        $this->assertEquals($conversation->customer_id, $clone->customer_id);
        $this->assertStringContainsString('Two questions in one email.', $clone->threads()->first()->body);
        $this->assertSame(1, $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->count(), 'The original keeps its thread.');
    }

    public function testCloneNeedsAMessageTheUserSees()
    {
        $conversation = $this->receiveConversation();
        $thread = $conversation->threads()->first();
        $this->sendReply($this->agent, ['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>A note</p>', 'is_note' => 1]);
        $note = $conversation->threads()->where('type', Thread::TYPE_NOTE)->first();

        $clone = fn ($user, $id) => $this->mailboxApi($user, 'Conversation/clone', ['messageId' => (string) $id]);
        $this->assertSame(['error' => 'notFound'], $clone($this->createUser(), $thread->id), 'Not outside the mailbox.');
        $this->assertSame(['error' => 'notFound'], $clone($this->agent, 999999));
        $this->assertSame(['error' => 'notFound'], $clone($this->agent, $note->id), 'Not a note.');

        $this->assertSame(1, Conversation::where('mailbox_id', $this->mailbox->id)->count());
    }

    // Uploads.

    public function testUploadStoresFileAndRenamesExecutables()
    {
        Storage::fake('local');
        $upload = fn ($name, $contents) => $this->mailboxApi($this->agent, 'EditorImage/upload', ['blobId' => $this->uploadBlob($this->agent, $contents), 'name' => $name]);

        $image = $upload('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->assertArrayHasKey('url', $image, json_encode($image));
        $this->assertMatchesRegularExpression('#/uploads/[A-Za-z0-9]{25}\.png$#', $image['url']);

        $script = $upload('shell.php', '<?php echo "pwned";');
        $this->assertStringEndsWith('.php_', $script['url'], 'Executables are renamed so they cannot run.');
        $this->assertCount(2, Storage::disk('local')->files('uploads'));
    }
}
