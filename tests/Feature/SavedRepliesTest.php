<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Jmap\Blobs;
use App\SavedReply;
use App\User;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * Saved replies: managed per mailbox, put in replies with variables and
 * files, global ones in every mailbox, a default reply template.
 */
class SavedRepliesTest extends FeatureTestCase
{
    use ComposesReplies;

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

    protected function savedReply($attributes, $mailbox = null)
    {
        $saved_reply = new SavedReply();
        $saved_reply->mailbox_id = ($mailbox ?: $this->mailbox)->id;
        $saved_reply->name = $attributes['name'];
        $saved_reply->text = $attributes['text'] ?? '<p>'.$attributes['name'].'</p>';
        foreach (['parent_saved_reply_id', 'global', 'auto_load', 'sort_order', 'attachments'] as $field) {
            if (isset($attributes[$field])) {
                $saved_reply->$field = $attributes[$field];
            }
        }
        $saved_reply->save();

        return $saved_reply;
    }

    /**
     * A saved reply as it goes in a reply in the mailbox (SavedReply/render), as the user.
     */
    protected function render($user, array $arguments)
    {
        return $this->savedReplies($user, $this->mailbox, 'render', $arguments);
    }

    public function testManage()
    {
        $page = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.saved_replies', ['id' => $this->mailbox->id])));
        $this->assertSame(['list', []], [$page['savedReplyPage'], $page['savedReplies']['list']]);
        $this->assertSame('New Saved Reply', $this->words('mailboxes')['new_saved_reply']);
        $this->actingAs($this->admin)->get(route('mailboxes.saved_replies.create', ['id' => $this->mailbox->id]))->assertOk()->assertSee('data-app-routes="mailbox:'.$this->mailbox->id.' ', false)
            ->assertSee('<title>New Saved Reply - ', false);

        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['name' => ' Shipping ', 'text' => '<p>Shipping</p>']));
        $category = SavedReply::where('name', 'Shipping')->first();

        $blob = Blobs::store($this->admin, 'Label', 'text/plain')['blobId'];
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, [
            'name' => 'Where is my order', 'text' => '<p>Hi {%customer.firstName%}<script>x</script></p>',
            'parentId' => (string) $category->id, 'isGlobal' => true, 'isDefault' => true, 'files' => [['blobId' => $blob, 'name' => 'label.txt']],
        ]));
        $reply = SavedReply::where('name', 'Where is my order')->first();
        $this->assertSame($category->id, $reply->parent_saved_reply_id);
        $this->assertTrue($reply->global);
        $this->assertTrue($reply->auto_load);
        $this->assertStringNotContainsString('<script>', $reply->text);
        $this->assertCount(1, $reply->attachments);
        $this->assertSame('Label', Attachment::find($reply->attachments[0])->getFileContents());
        // The upload is used up.
        $this->assertNull(Blobs::get($this->admin, $blob));

        $refused = $this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Shipping']);
        $this->assertSame(['name' => 'A saved reply with this name already exists in this mailbox.'], $refused['messages']);
        $this->assertSame('The Name field is required.', $this->saveSavedReply($this->admin, $this->mailbox, ['text' => '<p>x</p>'])['messages']['name']);
        $this->assertSame('blobNotFound', $this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Lost', 'files' => [['blobId' => $blob, 'name' => 'x.txt']]])['type']);
        // Not under itself or what's under it.
        $this->assertSame(['parentId'], $this->saveSavedReply($this->admin, $this->mailbox, ['parentId' => (string) $reply->id], $category->id)['properties']);
        $this->assertNull($category->fresh()->parent_saved_reply_id);
        $this->assertSame('notFound', $this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Elsewhere'], $this->savedReply(['name' => 'Other mailbox\'s'], $this->createMailbox())->id)['type']);

        // The page has it all; the list its rows.
        $page = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.saved_replies.edit', ['id' => $this->mailbox->id, 'saved_reply_id' => $reply->id])));
        $this->assertSame('edit', $page['savedReplyPage']);
        $open = $page['savedReply']['list'][0];
        $this->assertSame(['Where is my order', (string) $category->id, 1, true, true, false, false], [$open['name'], $open['parentId'], $open['depth'], $open['isGlobal'], $open['isDefault'], $open['asWritten'], $open['isMarkdown']]);
        $this->assertSame(['label.txt', 5], [$open['files'][0]['name'], $open['files'][0]['size']]);
        $this->assertSame([['Shipping', 0, true], ['Where is my order', 1, false]], array_map(fn ($row) => [$row['name'], $row['depth'], $row['isCategory']], $page['savedReplies']['list']));
        $this->assertArrayNotHasKey('text', $page['savedReplies']['list'][0]);
        $this->assertNotEmpty($page['savedReplyChoices']['editorVars']);
        // Drawn in the browser at the same addresses (js/app/savedreplies.js).
        $urls = \App\Misc\BrowserApp::config($this->admin)['urls'];
        $slug = $this->mailbox->getSlug();
        $this->assertSame(route('mailboxes.saved_replies.edit', ['id' => $slug, 'saved_reply_id' => $reply->id]), str_replace([':id', ':reply'], [$slug, $reply->id], $urls['mailbox_saved_reply']));
        $this->assertSame(route('mailboxes.saved_replies.create', ['id' => $slug]), str_replace(':id', $slug, $urls['mailbox_saved_reply_new']));
        $this->actingAs($this->admin)->get(route('mailboxes.saved_replies.edit', ['id' => $this->mailbox->id, 'saved_reply_id' => 999999]))->assertNotFound();

        // Order of a level.
        $other = $this->savedReply(['name' => 'Refunds']);
        $this->assertArrayHasKey('newState', $this->savedReplies($this->admin, $this->mailbox, 'sort', ['ids' => [(string) $other->id, (string) $category->id]]));
        $this->assertSame(['Refunds', 'Shipping'], SavedReply::ofMailbox($this->mailbox->id)->whereNull('parent_saved_reply_id')->pluck('name')->values()->all());

        // Deleting a category: what's under it moves up; files go too.
        $attachment_id = $reply->attachments[0];
        $this->assertSame([(string) $category->id], $this->savedReplies($this->admin, $this->mailbox, 'set', ['destroy' => [(string) $category->id]])['destroyed']);
        $this->assertNull($reply->fresh()->parent_saved_reply_id);
        $this->savedReplies($this->admin, $this->mailbox, 'set', ['destroy' => [(string) $reply->id]]);
        $this->assertNull(Attachment::find($attachment_id));
    }

    public function testPermissions()
    {
        $this->actingAs($this->agent)->get(route('mailboxes.saved_replies', ['id' => $this->mailbox->id]))->assertForbidden();
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $this->mailbox, 'get'));
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $this->mailbox, 'set', ['create' => ['r' => ['name' => 'Mine']]]));

        $this->agent->permissions = [User::PERM_EDIT_SAVED_REPLIES => true];
        $this->agent->save();
        $this->actingAs($this->agent->fresh())->get(route('mailboxes.saved_replies', ['id' => $this->mailbox->id]))->assertOk();
        $this->assertNull($this->saveSavedReply($this->agent->fresh(), $this->mailbox, ['name' => 'Mine']));

        $other = $this->createMailbox([], ['name' => 'Other']);
        $this->get(route('mailboxes.saved_replies', ['id' => $other->id]))->assertForbidden();
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent->fresh(), $other, 'get'));
    }

    public function testInTheEditor()
    {
        $other = $this->createMailbox([], ['name' => 'Other']);
        $this->savedReply(['name' => 'Own reply']);
        $global = $this->savedReply(['name' => 'Global category', 'global' => true], $other);
        $under_global = $this->savedReply(['name' => 'Under global', 'parent_saved_reply_id' => $global->id], $other);
        $private = $this->savedReply(['name' => 'Private elsewhere'], $other);

        $items = collect(SavedReply::forEditor($this->mailbox, $this->agent));
        $this->assertSame(['Own reply', 'Global category', 'Under global'], $items->pluck('name')->all());
        $this->assertSame([false, true, false], $items->pluck('category')->all());
        $this->assertSame([0, 0, 1], $items->pluck('depth')->all());

        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Order']));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        // The reply composer's Saved Replies menu (Composer/get), each with where it is.
        $menu = collect($this->composerFor($conversation)['savedReplies']);
        $this->assertSame(['Own reply', 'Global category', 'Under global'], $menu->pluck('name')->all());
        $this->assertSame(['', '', 'Global category'], $menu->pluck('path')->all());

        // Under a global category: usable everywhere. Others' private: not.
        $this->assertSame((string) $under_global->id, $this->render($this->agent, ['id' => (string) $under_global->id])['id']);
        $this->assertSame(['error' => 'notFound'], $this->render($this->agent, ['id' => (string) $private->id]));
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $other, 'render', ['id' => (string) $private->id]), 'Only in a mailbox of theirs.');
    }

    public function testVariablesAndFiles()
    {
        $file = Attachment::create('terms.txt', 'text/plain', null, 'Terms', null, false, null, $this->admin->id);
        $reply = $this->savedReply(['name' => 'Hello', 'text' => '<p>Hi {%customer.firstName%}, about #{%conversation.number%}. {%customer.company%}</p>', 'attachments' => [$file->id]]);
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Casey <Customer> <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Order']));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $conversation->customer->first_name = 'Casey & Co';
        $conversation->customer->save();

        $rendered = $this->render($this->agent, ['id' => (string) $reply->id, 'conversationId' => (string) $conversation->id]);
        $this->assertStringContainsString('Hi Casey &amp; Co, about #'.$conversation->number.'.', $rendered['text']);
        $without_conversation = $this->render($this->agent, ['id' => (string) $reply->id]);
        $this->assertStringContainsString('Hi {%customer.firstName%}', $without_conversation['text'], 'Without a customer the variable stays, to be seen.');

        $copy = Attachment::find(decrypt($rendered['attachments'][0]['id']));
        $this->assertNotSame($file->id, $copy->id, 'A copy: the saved reply keeps its file.');
        $this->assertSame('Terms', $copy->getFileContents());
        $this->assertNotNull(Attachment::find($file->id));
    }

    public function testDefaultTemplateAndSavingAReply()
    {
        $this->assertSame(['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'id' => null], $this->render($this->agent, ['id' => null]), 'No default yet.');
        $this->savedReply(['name' => 'Template', 'text' => '<p>Kind regards, {%user.firstName%}</p>', 'auto_load' => true]);
        $this->assertSame('<p>Kind regards, '.$this->agent->first_name.'</p>', $this->render($this->agent, ['id' => null])['text']);

        // The reply written, saved from the editor's menu (SavedReply/set).
        $this->assertSame(['error' => 'forbidden'], $this->savedReplies($this->agent, $this->mailbox, 'set', ['create' => ['reply' => ['name' => 'Mine', 'text' => '<p>x</p>']]]));
        $this->assertNull($this->saveSavedReply($this->admin, $this->mailbox, ['name' => 'Mine', 'text' => '<p>From a reply</p>']));
        $this->assertSame('<p>From a reply</p>', SavedReply::where('name', 'Mine')->value('text'));

        // A deleted mailbox takes its saved replies along.
        $this->mailbox->delete();
        $this->assertSame(0, SavedReply::count());
    }
}
