<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * Notes are written in Markdown, replies as the agent prefers (Preferences › Reply Editor).
 * What's written in Markdown is stored as written, with the HTML rendered from it; a draft
 * reopens, and a message is edited, the way it was written.
 */
class MarkdownRepliesTest extends FeatureTestCase
{
    use ComposesReplies;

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

    protected function createDraft(array $message)
    {
        return $this->result('Message/set', ['create' => ['d' => $message + ['conversationId' => (string) $this->conversation->id, 'kind' => 'reply']]])['created']['d']['id'];
    }

    public function testThePreference()
    {
        $this->actingAs($this->agent)->get(route('own.preferences'))->assertSee('name="reply_editor"', false);
        \Session::start();
        $this->post(route('users.preferences.save', ['id' => $this->agent->id]), ['_token' => csrf_token(), 'reply_editor' => 'markdown'])->assertRedirect();
        $this->assertTrue($this->agent->fresh()->markdown_replies);
        $this->post(route('users.preferences.save', ['id' => $this->agent->id]), ['_token' => csrf_token(), 'reply_editor' => 'html'])->assertSessionHasErrors('reply_editor');
        $this->post(route('users.preferences.save', ['id' => $this->agent->id]), ['_token' => csrf_token(), 'reply_editor' => 'rich']);
        $this->assertFalse($this->agent->fresh()->markdown_replies);
    }

    public function testNotesAreMarkdown()
    {
        // A reply follows the preference (rich text here), a note is always Markdown (public/js/app/composer.js).
        $this->assertFalse($this->composerFor($this->conversation)['markdown']);
        $this->sendFromComposer($this->conversation, ['kind' => 'note', 'bodyMarkdown' => "Ask **Casey**\n- size"]);

        $note = Thread::where('conversation_id', $this->conversation->id)->where('type', Thread::TYPE_NOTE)->first();
        $this->assertSame("Ask **Casey**\n- size", $note->body_markdown);
        $this->assertSame("<p>Ask <strong>Casey</strong></p>\n<ul>\n<li>size</li>\n</ul>", $note->body);

        // Edited in Markdown (public/js/app/pane.js: in place).
        $this->agent->permissions = [\App\User::PERM_EDIT_CONVERSATIONS => true];
        $this->agent->save();
        $got = $this->result('Message/get', ['ids' => [(string) $note->id], 'properties' => ['bodyMarkdown', 'bodyEditable']])['list'][0];
        $this->assertSame(["Ask **Casey**\n- size", "Ask **Casey**\n- size"], [$got['bodyMarkdown'], $got['bodyEditable']]);
        $set = fn ($patch) => $this->result('Message/set', ['update' => [(string) $note->id => $patch]]);
        $this->assertSame('invalidProperties', $set(['bodyHtml' => '<p>Ask</p>'])['notUpdated'][$note->id]['type'], 'Edited as it was written.');
        $set(['bodyMarkdown' => 'Ask *Casey*']);
        $note->refresh();
        $this->assertSame('Ask *Casey*', $note->body_markdown);
        $this->assertSame('<p>Ask <em>Casey</em></p>', $note->body);

        // Not the user's to edit: nothing to edit.
        $this->agent->permissions = [];
        $this->agent->save();
        $other = $this->createUser();
        $this->mailbox->users()->attach($other->id);
        $this->assertNull($this->result('Message/get', ['ids' => [(string) $note->id], 'properties' => ['bodyEditable']], $other)['list'][0]['bodyEditable']);
    }

    public function testRepliesFollowThePreferenceAndDraftsReopenAsWritten()
    {
        // Rich text: as before.
        $this->assertFalse($this->composerFor($this->conversation)['markdown']);

        $this->agent->markdown_replies = true;
        $this->agent->save();
        $this->assertTrue($this->composerFor($this->conversation)['markdown']);
        $id = $this->createDraft(['bodyMarkdown' => "Hi Casey,\nwe'll send a **new zipper**."]);
        $draft = Thread::find($id);
        $this->assertSame("Hi Casey,\nwe'll send a **new zipper**.", $draft->body_markdown);
        $this->assertSame("<p>Hi Casey,<br />\nwe'll send a <strong>new zipper</strong>.</p>", $draft->body);

        // A Markdown draft reopens as written, also for someone writing rich text; a rich text one as rich text.
        $this->agent->markdown_replies = false;
        $this->agent->save();
        $reopened = fn () => array_values(array_intersect_key($this->result('Message/get', ['ids' => [$id], 'properties' => ['draft']])['list'][0]['draft'], ['body' => 1, 'markdown' => 1]));
        $this->assertSame(["Hi Casey,\nwe'll send a **new zipper**.", true], $reopened());
        $draft->body_markdown = null;
        $draft->save();
        $this->agent->markdown_replies = true;
        $this->agent->save();
        $this->assertSame([$draft->body, false], $reopened());

        // Sent: the email has the HTML.
        $this->sendFromComposer($this->conversation, ['draftId' => $id, 'bodyMarkdown' => 'Sent **now**']);
        $reply = $draft->fresh();
        $this->assertSame(Thread::STATE_PUBLISHED, $reply->state);
        $this->assertSame('Sent **now**', $reply->body_markdown);
        $this->assertSame('<p>Sent <strong>now</strong></p>', $reply->body);
    }

    /**
     * A channel's reply renders only what the channel takes.
     */
    public function testChannelFormatsLimitTheRenderedReply()
    {
        $limit = fn ($formats) => ['bold'];
        \Eventy::addFilter('channel.formats', $limit, 20, 1);
        try {
            $this->conversation->channel = 99;
            $this->conversation->save();
            $this->assertSame(['bold'], $this->composerFor($this->conversation)['formats']);
            $draft = Thread::find($this->createDraft(['bodyMarkdown' => '**Yes**, *see* [here](https://example.com)']));
            $this->assertSame('<p><strong>Yes</strong>, see here</p>', $draft->body);
        } finally {
            \Eventy::removeFilter('channel.formats', $limit, 20);
        }
    }
}
