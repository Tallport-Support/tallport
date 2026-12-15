<?php

namespace Tests\Feature;

use App\Ai\Document;
use App\Conversation;
use App\KbArticle;
use App\User;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * The knowledge base: articles for agents, inserted in replies, used by the
 * AI Assistant.
 */
class KnowledgeBaseTest extends FeatureTestCase
{
    use ComposesReplies;

    protected $admin;
    protected $agent;
    protected $support;
    protected $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->support = $this->createMailbox([$this->agent], ['name' => 'Support']);
        $this->sales = $this->createMailbox([], ['name' => 'Sales']);
    }

    /**
     * What a knowledge base page draws from (js/app/kb.js): the 'articles' its address asks for, or
     * the one open ('article'; a new one: what the editor offers).
     */
    protected function kbPage($response)
    {
        $request = $response->baseRequest;
        $id = $request->route('id');
        if ($request->route()->getName() != 'kb') {
            return $this->asks($response, [['KbArticle/get', ['ids' => $id ? [(string) $id] : []], 'article']]);
        }
        $category = $request->query('category');
        $filter = array_filter(['text' => $request->query('q')]) + ($category !== null ? ['category' => $category == '-' ? null : $category] : []);

        return $this->asks($response, [
            ['KbArticle/query', ['filter' => (object) $filter], 'query'],
            ['KbArticle/get', ['properties' => ['title', 'category', 'mailboxName', 'updatedAt'], '#ids' => ['resultOf' => 'query', 'name' => 'KbArticle/query', 'path' => '/ids']], 'articles'],
        ]);
    }

    protected function titles(array $page)
    {
        return array_column($page['articles']['list'], 'title');
    }

    public function testArticles()
    {
        $page = $this->kbPage($this->actingAs($this->admin)->get(route('kb')));
        $this->assertSame([[], true, true], [$page['articles']['list'], $page['articles']['choices']['canManage'], $page['articles']['choices']['allMailboxes']]);
        // Its pages open in place of one another (js/app/kb.js).
        $urls = \App\Misc\BrowserApp::config($this->admin)['urls'];
        $this->assertSame([route('kb'), route('kb.create'), route('kb.article', ['id' => 7]), route('kb.edit', ['id' => 7])],
            [$urls['kb'], $urls['kb_new'], str_replace(':id', '7', $urls['kb_article']), str_replace(':id', '7', $urls['kb_edit'])]);
        $page = $this->kbPage($this->get(route('kb.create', ['category' => 'Billing'])));
        $this->assertSame(['Sales', 'Support'], array_column($page['article']['choices']['mailboxes'], 'name'));

        $this->assertNull($this->saveKbArticle($this->admin, ['title' => 'Refunds', 'category' => 'Billing', 'mailboxId' => null, 'body' => '<p>Refunds take 5 days.</p><script>x</script>']));
        $refunds = KbArticle::where('title', 'Refunds')->first();
        $this->assertNull($refunds->mailbox_id);
        $this->assertStringNotContainsString('<script>', $refunds->body);
        $this->assertSame([$this->admin->id, $this->admin->id], [$refunds->created_by_user_id, $refunds->updated_by_user_id]);
        $this->assertNull($this->saveKbArticle($this->admin, ['title' => 'Sales prices', 'mailboxId' => (string) $this->sales->id, 'body' => '<p>Ask Sam.</p>']));
        $prices = KbArticle::where('title', 'Sales prices')->first();
        $this->assertSame('invalidProperties', $this->saveKbArticle($this->admin, ['category' => 'Billing'])['type'], 'A new one needs its title.');

        $article = $this->kbPage($this->get(route('kb.article', ['id' => $refunds->id])))['article']['list'][0];
        $this->assertSame(['Refunds', 'Billing', null, '<p>Refunds take 5 days.</p>', true], [$article['title'], $article['category'], $article['mailboxName'], $article['body'], $article['canEdit']]);
        $this->assertSame(['Sales prices', 'Refunds'], $this->titles($this->kbPage($this->get(route('kb')))), 'By category, those without one first.');
        $this->assertSame(['Refunds'], $this->titles($this->kbPage($this->get(route('kb', ['q' => '5 days'])))));
        $this->assertSame(['Refunds'], $this->titles($this->kbPage($this->get(route('kb', ['category' => 'Billing'])))));
        $this->assertSame(['Sales prices'], $this->titles($this->kbPage($this->get(route('kb', ['category' => '-'])))));
        $this->assertSame('Refunds', $this->kbPage($this->get(route('kb.edit', ['id' => $refunds->id])))['article']['list'][0]['title']);
        $this->assertSame(['error' => 'unsupportedFilter'], $this->kbArticles($this->admin, 'query', ['filter' => ['mailboxId' => '1']]));

        // Agents read the articles of their mailboxes; writing needs the permission.
        $page = $this->kbPage($this->actingAs($this->agent)->get(route('kb')));
        $this->assertSame([['Refunds'], false], [$this->titles($page), $page['articles']['choices']['canManage']]);
        $this->get(route('kb.article', ['id' => $prices->id]))->assertNotFound();
        $this->get(route('kb.create'))->assertForbidden();
        $this->assertSame(['error' => 'forbidden'], $this->saveKbArticle($this->agent, ['title' => 'Mine', 'mailboxId' => (string) $this->support->id]));
        $this->assertSame(['error' => 'forbidden'], $this->kbArticles($this->agent, 'set', ['destroy' => [(string) $refunds->id]]));
        $this->agent->permissions = [User::PERM_EDIT_KB => true];
        $this->agent->save();
        $agent = $this->agent->fresh();
        $this->assertSame(['mailboxId'], $this->saveKbArticle($agent, ['title' => 'Everywhere', 'mailboxId' => null])['properties']);
        $this->assertSame(['mailboxId'], $this->saveKbArticle($agent, ['title' => 'Sales', 'mailboxId' => (string) $this->sales->id])['properties']);
        $this->assertNull($this->saveKbArticle($agent, ['title' => 'Support only', 'mailboxId' => (string) $this->support->id, 'body' => '<p>Hi</p>']));
        // An article of all mailboxes changed, not moved.
        $this->assertNull($this->saveKbArticle($agent, ['body' => '<p>Refunds take 3 days.</p>'], $refunds->id));
        $this->assertSame([null, $agent->id, '<p>Refunds take 3 days.</p>'], [$refunds->fresh()->mailbox_id, $refunds->fresh()->updated_by_user_id, $refunds->fresh()->body]);
        $this->assertSame('notFound', $this->saveKbArticle($agent, ['title' => 'Mine'], $prices->id)['type']);
        $this->assertSame(['title'], $this->saveKbArticle($agent, ['title' => ' <b></b> '], $refunds->id)['properties']);

        $this->assertSame([(string) $prices->id], $this->kbArticles($this->admin, 'set', ['destroy' => [(string) $prices->id]])['destroyed']);
        $this->assertNull(KbArticle::find($prices->id));
    }

    public function testInsertInReplies()
    {
        $this->saveKbArticle($this->admin, ['title' => 'Refunds', 'category' => 'Billing', 'mailboxId' => null, 'body' => '<p>Refunds take 5 days.</p>']);
        $this->saveKbArticle($this->admin, ['title' => 'Sales prices', 'mailboxId' => (string) $this->sales->id, 'body' => '<p>Ask Sam.</p>']);
        $this->receiveEmail($this->support, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->support->email]));
        $conversation = Conversation::where('mailbox_id', $this->support->id)->first();

        // The reply composer's Knowledge Base menu (Composer/get).
        $this->assertSame([['Refunds', 'Billing']], array_map(fn ($article) => [$article['title'], $article['category']], $this->composerFor($conversation)['articles']));

        // An article picked there: its text (KbArticle/get), of the agent's mailboxes only.
        $refunds = KbArticle::where('title', 'Refunds')->first();
        $prices = KbArticle::where('title', 'Sales prices')->first();
        $answer = $this->kbArticles($this->agent, 'get', ['ids' => [(string) $refunds->id, (string) $prices->id], 'properties' => ['body', 'bodyMarkdown']]);
        $this->assertSame([['id' => (string) $refunds->id, 'body' => '<p>Refunds take 5 days.</p>', 'bodyMarkdown' => null]], $answer['list']);
        $this->assertSame([(string) $prices->id], $answer['notFound']);
    }

    public function testAiAssistantDocuments()
    {
        $article = new KbArticle();
        $article->title = 'Refunds';
        $article->body = '<p>Refunds take <b>5 days</b>.</p>';
        $article->save();

        $documents = Document::where('source_identifier', 'kb:'.$article->id)->get();
        $this->assertEqualsCanonicalizing([$this->support->id, $this->sales->id], $documents->pluck('mailbox_id')->all(), 'Every mailbox.');
        $this->assertStringContainsString('# Refunds', $documents[0]->content);
        $this->assertStringContainsString('5 days', $documents[0]->content);
        $this->assertTrue($documents[0]->isPrivate());
        $new = $this->createMailbox([], ['name' => 'New']);
        $this->assertTrue(Document::where('source_identifier', 'kb:'.$article->id)->where('mailbox_id', $new->id)->exists(), 'A new mailbox too.');

        $article->mailbox_id = $this->support->id;
        $article->save();
        $this->assertSame([$this->support->id], Document::where('source_identifier', 'kb:'.$article->id)->pluck('mailbox_id')->all());

        $article->delete();
        $this->assertSame(0, Document::where('source_identifier', 'kb:'.$article->id)->count());
    }

    /**
     * Saved often while writing: indexed once, half an hour after the first save, with the latest text.
     */
    public function testAiAssistantIndexesHalfAnHourAfterSaving()
    {
        \App\Option::set('aiassistant.api_key', encrypt('sk-test'));
        \Illuminate\Support\Facades\Queue::fake();

        $article = new KbArticle();
        $article->title = 'Refunds';
        $article->body = '<p>Refunds take 5 days.</p>';
        $article->mailbox_id = $this->support->id;
        $article->save();
        $article->body = '<p>Refunds take 3 days.</p>';
        $article->save();

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AiIndexDocument::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AiIndexDocument::class, function ($job) {
            return $job->delay->diffInSeconds(now(), true) > KbArticle::INDEX_DELAY - 60;
        });
        $this->assertStringContainsString('3 days', Document::where('source_identifier', 'kb:'.$article->id)->value('content'));
    }
}
