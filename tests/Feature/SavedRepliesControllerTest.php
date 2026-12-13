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

    protected function ajax($user, array $data)
    {
        return $this->postAjax($user, route('saved_replies.ajax'), $data);
    }

    /**
     * Don't Translate (a reply in several languages): kept as checked, and off when unchecked.
     */
    public function testDontTranslate()
    {
        $labels = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.saved_replies.create', ['id' => $this->mailbox->id])))['labels'];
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

        $this->ajax($this->agent, ['action' => 'get', 'mailbox_id' => $other_mailbox->id, 'saved_reply_id' => $saved_reply->id])
            ->assertJson(['status' => 'error', 'msg' => 'Not enough permissions']);
        $this->ajax($this->agent, ['action' => 'nonsense'])
            ->assertJson(['status' => 'error', 'msg' => 'Unknown error occurred']);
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

        $text = $this->ajax($this->agent, ['action' => 'get', 'mailbox_id' => $this->mailbox->id, 'saved_reply_id' => $saved_reply->id, 'conversation_id' => $hidden->id])
            ->assertJsonPath('status', 'success')->json('text');
        $this->assertStringContainsString('{%conversation.number%}', $text);

        $text = $this->ajax($this->agent, ['action' => 'get', 'mailbox_id' => $this->mailbox->id, 'saved_reply_id' => $saved_reply->id, 'conversation_id' => $visible->id])->json('text');
        $this->assertStringContainsString('Ticket #'.$visible->number, $text);
    }

    public function testSaveFromReply()
    {
        $this->savedReply('Thanks');

        $this->ajax($this->agent, ['action' => 'save_from_reply', 'mailbox_id' => $this->mailbox->id, 'name' => 'Mine', 'text' => '<p>x</p>'])
            ->assertJson(['status' => 'error', 'msg' => 'Not enough permissions']);
        $this->ajax($this->admin, ['action' => 'save_from_reply', 'mailbox_id' => $this->mailbox->id, 'name' => '  ', 'text' => '<p>x</p>'])
            ->assertJson(['status' => 'error', 'msg' => 'Enter a name']);
        $this->ajax($this->admin, ['action' => 'save_from_reply', 'mailbox_id' => $this->mailbox->id, 'name' => 'Thanks', 'text' => '<p>x</p>'])
            ->assertJson(['status' => 'error', 'msg' => 'A saved reply with this name already exists in this mailbox.']);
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
