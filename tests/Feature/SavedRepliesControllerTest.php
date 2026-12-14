<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Jmap\Blobs;
use App\SavedReply;
use Tests\FeatureTestCase;

/**
 * Saved replies (SavedRepliesController, Types\SavedReplies): removing a file, and the refusals.
 */
class SavedRepliesControllerTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
    }

    protected function savedReply($name, $text = null, $mailbox = null)
    {
        $saved_reply = new SavedReply();
        $saved_reply->mailbox_id = ($mailbox ?: $this->mailbox)->id;
        $saved_reply->name = $name;
        $saved_reply->text = $text ?? '<p>'.$name.'</p>';
        $saved_reply->save();

        return $saved_reply;
    }

    /**
     * A saved reply as it goes in a reply in the mailbox (SavedReply/render), as the user.
     */
    protected function render($user, array $arguments, $mailbox = null)
    {
        return $this->savedReplies($user, $mailbox ?: $this->mailbox, 'render', $arguments);
    }

    /**
     * Don't Translate (a reply in several languages): kept as checked, and off when unchecked.
     */
    public function testDontTranslate()
    {
        $this->actingAs($this->admin)->get(route('mailboxes.saved_replies.create', ['id' => $this->mailbox->id]))->assertOk();
        $labels = $this->words('mailboxes');
        $this->assertSame(['Don’t Translate', 'Sent as written where replies are translated, for a reply already in several languages'], [$labels['dont_translate'], $labels['dont_translate_help']]);

        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Opening Hours', 'asWritten' => true]));
        $saved_reply = SavedReply::where('name', 'Opening Hours')->firstOrFail();
        $this->assertTrue($saved_reply->as_written);
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['asWritten' => false], $saved_reply->id));
        $this->assertFalse($saved_reply->fresh()->as_written);
        $this->assertSame(['asWritten'], $this->saveSavedReply($this->admin, $this->mailbox, ['asWritten' => 1], $saved_reply->id)['properties']);
    }

    /**
     * Files: those left out are deleted; another saved reply's can't be taken.
     */
    public function testRemovingAFile()
    {
        $blob = fn ($contents) => Blobs::store($this->admin, $contents, 'text/plain')['blobId'];
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Label', 'files' => [
            ['blobId' => $blob('Label'), 'name' => 'label.txt'], ['blobId' => $blob('Terms'), 'name' => 'terms.txt'],
        ]]));
        $saved_reply = SavedReply::where('name', 'Label')->first();
        [$label_id, $terms_id] = $saved_reply->attachments;

        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['files' => [['id' => (string) $terms_id]]], $saved_reply->id));
        $this->assertSame([$terms_id], $saved_reply->fresh()->attachments);
        $this->assertNull(Attachment::find($label_id));
        $this->assertNotNull(Attachment::find($terms_id));

        $other = $this->savedReply('Other');
        $this->assertSame(['files'], $this->saveSavedReply($this->admin, $this->mailbox, ['files' => [['id' => (string) $terms_id]]], $other->id)['properties']);
        $this->assertSame([$terms_id], $saved_reply->fresh()->attachments);
    }

    public function testGetRefusals()
    {
        $other_mailbox = $this->createMailbox([], ['name' => 'Sales']);
        $saved_reply = $this->savedReply('Sales pitch', null, $other_mailbox);

        $this->assertSame(['error' => 'forbidden'], $this->render($this->agent, ['id' => (string) $saved_reply->id], $other_mailbox));
        $this->assertSame(['error' => 'notFound'], $this->render($this->agent, ['id' => (string) $saved_reply->id]), 'Not shared with their mailbox.');
        $this->assertSame(['error' => 'invalidArguments'], $this->render($this->agent, ['id' => 7]));
        $this->assertSame(['error' => 'forbidden'], $this->mailboxApi($this->agent, 'SavedReply/render', ['mailboxId' => 'nonsense', 'id' => null]));
    }

    /**
     * A conversation the user can't see gives no values: its variables stay.
     */
    public function testConversationTheUserCantSeeIsNotUsed()
    {
        $saved_reply = $this->savedReply('Number', '<p>Ticket #{%conversation.number%}</p>');
        $other_mailbox = $this->createMailbox([], ['name' => 'Sales']);
        $this->receiveEmail($other_mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $other_mailbox->email, 'subject' => 'Hidden']));
        $hidden = Conversation::where('mailbox_id', $other_mailbox->id)->first();
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Visible']));
        $visible = Conversation::where('mailbox_id', $this->mailbox->id)->first();

        $text = $this->render($this->agent, ['id' => (string) $saved_reply->id, 'conversationId' => (string) $hidden->id])['text'];
        $this->assertStringContainsString('{%conversation.number%}', $text);

        $text = $this->render($this->agent, ['id' => (string) $saved_reply->id, 'conversationId' => (string) $visible->id])['text'];
        $this->assertStringContainsString('Ticket #'.$visible->number, $text);
    }

    public function testSaveFromReply()
    {
        $this->savedReply('Thanks');

        // The editor's menu saves the reply written with SavedReply/set.
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $this->mailbox, 'set', ['create' => ['reply' => ['name' => 'Mine', 'text' => '<p>x</p>']]]));
        $this->assertSame(['name'], $this->saveSavedReply($this->admin, $this->mailbox, ['name' => '  ', 'text' => '<p>x</p>'])['properties']);
        $this->assertSame(
            ['name' => 'A saved reply with this name already exists in this mailbox.'],
            $this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Thanks', 'text' => '<p>x</p>'])['messages']
        );
        $this->assertSame(1, SavedReply::where('mailbox_id', $this->mailbox->id)->count());
    }

    public function testSortNeedsManaging()
    {
        $first = $this->savedReply('First');
        $second = $this->savedReply('Second');
        $order = [$first->fresh()->sort_order, $second->fresh()->sort_order];

        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $this->mailbox, 'sort', ['ids' => [(string) $second->id, (string) $first->id]]));
        $this->assertSame($order, [$first->fresh()->sort_order, $second->fresh()->sort_order]);
        $this->assertSame(['error' => 'invalidArguments'], $this->savedReplies($this->admin, $this->mailbox, 'sort', ['ids' => [$second->id]]));
    }
}
