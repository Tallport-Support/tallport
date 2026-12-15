<?php

namespace Tests\Feature;

use App\Ai\Document;
use App\Ai\DocumentApiKey;
use App\Ai\Documents;
use App\Ai\GitHub;
use App\Ai\Usage;
use App\Jobs\AiIndexDocument;
use App\Option;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Embeddings;
use Tests\FeatureTestCase;

/**
 * AI Assistant documentation: adding pages, indexing them with embeddings
 * (faked), searching them, and the documentation API.
 */
class AiDocumentsTest extends FeatureTestCase
{
    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox();
        Option::$cache = [];
        Option::set('aiassistant.api_key', encrypt('sk-test'));

        // Vectors by topic: [android, invoices, other].
        Embeddings::fake(function ($prompt) {
            return array_map(function ($text) {
                $text = strtolower($text);

                return [str_contains($text, 'android') ? 1.0 : 0.0, str_contains($text, 'invoice') ? 1.0 : 0.0, 0.1];
            }, $prompt->inputs);
        });
    }

    protected function fakePages(array $pages)
    {
        // A fresh fake: earlier ones would answer first.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(array_merge($pages, ['*' => Http::response('Not found', 404)]));
    }

    protected function addDocument($markdown = "# Android setup\n\nOpen the app on Android.")
    {
        $this->fakePages(['https://93.184.215.14/en/android.md' => Http::response($markdown)]);
        $this->assertSame(
            ['message' => 'Documentation added. It is being fetched and indexed.', 'error' => null],
            $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => "https://93.184.215.14/en/android\n"])
        );

        return Document::where('mailbox_id', $this->mailbox->id)->first();
    }

    protected function pageUrl()
    {
        return route('mailboxes.documentation', ['id' => $this->mailbox->id]);
    }

    /**
     * The mailbox's documentation as its page has it (MailboxDocumentation).
     */
    protected function documentationPage()
    {
        return $this->mailboxesPage($this->actingAs($this->admin)->get($this->pageUrl()))['documentation']['list'][0];
    }

    protected function api($token, array $data)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/ai-assistant/api/documents', $data);
    }

    // Chunks and similarity.

    public function testChunksPackParagraphsWithOverlap()
    {
        $paragraph = str_repeat('word ', 80);
        $chunks = Documents::chunks("---\ntitle: X\n---\n".$paragraph."\n\n".$paragraph."\n\n".$paragraph, 500, 50);

        $this->assertCount(3, $chunks);
        $this->assertStringNotContainsString('title:', $chunks[0]);
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(500, mb_strlen($chunk));
        }

        // A paragraph longer than a chunk is cut.
        $this->assertCount(3, Documents::chunks(str_repeat('x', 1200), 500, 0));
        $this->assertSame([], Documents::chunks("---\ntitle: Empty\n---\n", 500, 0));
    }

    public function testOverlapNeverPushesTheNextParagraphBeyondTheChunkSize()
    {
        $first = str_repeat('界', 450);
        $second = str_repeat('語', 450);
        $chunks = Documents::chunks($first."\n\n".$second, 500, 100);

        $this->assertCount(2, $chunks);
        $this->assertSame($first, $chunks[0]);
        $this->assertSame(str_repeat('界', 48)."\n\n".$second, $chunks[1]);
        $this->assertSame(500, mb_strlen($chunks[1]));

        $full_paragraph = str_repeat('語', 500);
        $chunks = Documents::chunks($first."\n\n".$full_paragraph, 500, 100);
        $this->assertSame([$first, $full_paragraph], $chunks);
    }

    public function testSimilarity()
    {
        $this->assertEqualsWithDelta(1.0, Documents::similarity([1, 2], [2, 4]), 0.0001);
        $this->assertSame(0.0, Documents::similarity([1, 0], [0, 1]));
        $this->assertSame(0.0, Documents::similarity([1, 0], [1, 0, 0]));
    }

    public function testExpiredEmbeddingDeadlineDoesNotStartAnotherBatch()
    {
        $calls = 0;
        Embeddings::fake(function () use (&$calls) {
            $calls++;

            return [[1.0, 0.0, 0.1]];
        });

        try {
            Documents::embed(['Android'], microtime(true) - 1);
            $this->fail('The expired deadline should stop before the embedding call.');
        } catch (\RuntimeException $e) {
            $this->assertSame('AI document deadline exceeded', $e->getMessage());
        }
        $this->assertSame(0, $calls);
    }

    public function testIndexAndSearchEmbeddingsClaimAndRecordMailboxTokens()
    {
        Option::set('aiassistant.daily_tokens', 20);
        $calls = 0;
        Embeddings::fake(function ($prompt) use (&$calls) {
            $calls++;
            $this->assertSame(20, Usage::mailboxToday($this->mailbox->id));
            $this->assertSame([null, 'budget'], Usage::reserve($this->mailbox->id));

            return new \Laravel\Ai\Responses\EmbeddingsResponse(
                array_fill(0, count($prompt->inputs), [1.0, 0.0, 0.1]),
                new \Laravel\Ai\Responses\Data\Usage(7),
                new \Laravel\Ai\Responses\Data\Meta('openai', 'text-embedding-3-small')
            );
        });

        $this->addDocument();
        $this->assertCount(1, Documents::search($this->mailbox->id, 'Android'));

        $this->assertSame(2, $calls);
        $this->assertSame(14, Usage::mailboxToday($this->mailbox->id));
        $this->assertSame(0, \DB::table('aiassistant_reservations')->count());
        $this->assertSame(2, Usage::where('mailbox_id', $this->mailbox->id)->where('feature', Usage::FEATURE_EMBEDDING)
            ->where('status', Usage::STATUS_OK)->where('input_tokens', 7)->count());
    }

    public function testFailedEmbeddingWithUnknownUsageKeepsItsClaim()
    {
        Option::set('aiassistant.daily_tokens', 10);
        $calls = 0;
        Embeddings::fake(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('No embedding usage reported');
        });

        try {
            Documents::embed(['Android'], null, $this->mailbox->id);
            $this->fail('The embedding call failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No embedding usage reported', $e->getMessage());
        }

        $this->assertSame(10, Usage::mailboxToday($this->mailbox->id));
        $this->assertSame(1, \DB::table('aiassistant_reservations')->count());
        $this->assertDatabaseHas('aiassistant_usage', ['mailbox_id' => $this->mailbox->id, 'feature' => Usage::FEATURE_EMBEDDING,
            'status' => Usage::STATUS_FAILED, 'input_tokens' => null, 'output_tokens' => null]);
        try {
            Documents::embed(['Android'], null, $this->mailbox->id);
            $this->fail('The budget claim should block another embedding call.');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('This mailbox has used its AI tokens for today.'), $e->getMessage());
        }
        $this->assertSame(1, $calls);
    }

    public function testTitleFromFrontMatterOrHeading()
    {
        $this->assertSame('Setup', Documents::title("---\ntitle: \"Setup\"\n---\n# Other"));
        $this->assertSame('Other', Documents::title("Intro\n\n# Other\n"));
    }

    // Pages.

    public function testPageRendersForAdminsOnly()
    {
        // A page of the mailbox's settings, its row in the list; Settings › AI doesn't list pages.
        $row = collect($this->mailboxesPage($this->actingAs($this->admin)->get($this->pageUrl()))['settings']['pages'])->firstWhere('id', 'mailboxes.documentation');
        $this->assertSame(['Documentation', '0 pages', route('mailboxes.documentation', ['id' => $this->mailbox->getSlug()])], [$row['label'], $row['value'], $row['url']]);
        $this->assertSame(['documents' => [], 'githubTokens' => [], 'apiKey' => null], array_intersect_key($this->documentationPage(), array_flip(['documents', 'githubTokens', 'apiKey'])));
        $user = $this->createUser();
        $this->actingAs($user)->get($this->pageUrl())->assertStatus(403);
        $this->assertSame([], $this->mailboxApi($user, 'MailboxDocumentation/get', ['ids' => [(string) $this->mailbox->id]])['list']);
        $this->assertSame(['error' => 'forbidden'], $this->documentation($user, $this->mailbox, 'newApiKey'));
        $this->actingAs($this->admin)->get('/app-settings/ai')->assertDontSee($this->pageUrl())->assertDontSee('Manage Documentation');
    }

    public function testDocumentsOfAnotherMailboxCannotBeChanged()
    {
        $document = $this->addDocument();
        $other = $this->createMailbox();

        $this->assertSame(['error' => 'invalidArguments'], $this->documentation($this->admin, $other, 'delete', ['documentId' => (string) $document->id]));
        $this->assertNotNull($document->fresh());
        $this->assertSame([], $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.documentation', ['id' => $other->id])))['documentation']['list'][0]['documents']);
    }

    public function testAddedPageIsFetchedAndIndexed()
    {
        $document = $this->addDocument("---\ntitle: Android setup\n---\nOpen the app on Android.");

        $this->assertSame(Document::STATUS_INDEXED, $document->status);
        $this->assertSame('Android setup', $document->title);
        $this->assertSame('https://93.184.215.14/ja/android', $document->localizedUrl('ja'));
        $this->assertSame(1, $document->chunks()->count());
        $this->assertEquals([1, 0, 0.1], $document->chunks()->first()->embedding);

        $this->assertSame(
            ['id' => (string) $document->id, 'title' => 'Android setup', 'sourceUrl' => 'https://93.184.215.14/en/android', 'isLink' => true, 'apiIdentifier' => null, 'isEnabled' => true, 'isFolder' => false, 'inFolder' => false, 'status' => 'indexed', 'lastError' => null, 'chunks' => 1],
            array_diff_key($this->documentationPage()['documents'][0], ['lastIndexedAt' => true])
        );
    }

    public function testOnlyHttpUrlsCanBeAdded()
    {
        $this->assertSame(
            ['message' => null, 'error' => 'Not an http or https URL: javascript:alert(1), file:///etc/passwd'],
            $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => "javascript:alert(1)\nfile:///etc/passwd"])
        );
        $this->assertSame('Enter at least one URL.', $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => " \n"])['error']);

        $this->assertSame(0, Document::count());
    }

    public function testFailedFetchIsShown()
    {
        $this->fakePages([]);
        $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => 'https://93.184.215.14/en/missing']);

        $document = Document::first();
        $this->assertSame(Document::STATUS_FAILED, $document->status);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $document->last_error);
        $this->assertSame(['failed', $document->last_error], [$this->documentationPage()['documents'][0]['status'], $this->documentationPage()['documents'][0]['lastError']]);
    }

    public function testDisableIndexAndDelete()
    {
        $document = $this->addDocument();

        $this->documentation($this->admin, $this->mailbox, 'enable', ['documentId' => (string) $document->id, 'isEnabled' => false]);
        $this->assertFalse($document->fresh()->enabled);
        $this->documentation($this->admin, $this->mailbox, 'enable', ['documentId' => (string) $document->id, 'isEnabled' => true]);
        $this->assertTrue($document->fresh()->enabled);
        $this->assertSame(['error' => 'invalidArguments'], $this->documentation($this->admin, $this->mailbox, 'enable', ['documentId' => (string) $document->id]));

        // Changed page: indexed again.
        $this->fakePages(['https://93.184.215.14/en/android.md' => Http::response("# Android\n\nInvoices on Android.")]);
        $this->assertSame('Documentation is being fetched and indexed.', $this->documentation($this->admin, $this->mailbox, 'index')['message']);
        $this->assertEquals([1, 1, 0.1], $document->chunks()->first()->embedding);

        $this->assertSame('Documentation deleted.', $this->documentation($this->admin, $this->mailbox, 'delete', ['documentId' => (string) $document->id])['message']);
        $this->assertNull(Document::find($document->id));
        $this->assertSame(0, \App\Ai\DocumentChunk::count());
    }

    public function testSearchFindsTheMailboxesBestChunks()
    {
        $this->addDocument();
        $other = $this->createMailbox();
        $other_document = new Document();
        $other_document->forceFill(['mailbox_id' => $other->id, 'title' => 'Other', 'source_url' => 'api://other', 'source_type' => 'api', 'content' => 'Android elsewhere'])->save();
        Documents::index($other_document);

        $results = Documents::search($this->mailbox->id, 'My Android phone', 'ja');
        $this->assertCount(1, $results);
        $this->assertSame('https://93.184.215.14/ja/android', $results[0]['url']);

        // Not similar enough.
        $this->assertSame([], Documents::search($this->mailbox->id, 'An invoice question'));
    }

    // Documentation API.

    public function testApiKeys()
    {
        $answer = $this->documentation($this->admin, $this->mailbox, 'newApiKey');
        $token = $answer['key'];
        $this->assertSame('New API key for '.$this->mailbox->name.'. Copy it now: it is not shown again.', $answer['message']);
        $this->assertStringStartsWith('fsai_', $token);
        $this->assertSame($this->mailbox->id, DocumentApiKey::findByToken($token)->mailbox_id);
        $this->assertNotSame($token, DocumentApiKey::first()->key_hash);
        // Shown by its start and end only.
        $this->assertSame(['preview' => DocumentApiKey::first()->key_preview, 'lastUsedAt' => null], $this->documentationPage()['apiKey']);
        $this->assertStringNotContainsString($token, $this->actingAs($this->admin)->get($this->pageUrl())->getContent());

        $this->assertSame('API key revoked.', $this->documentation($this->admin, $this->mailbox, 'revokeApiKey')['message']);
        $this->assertNull(DocumentApiKey::findByToken($token));
    }

    public function testApiPushesAndIndexesDocuments()
    {
        $token = DocumentApiKey::issue($this->mailbox->id);

        $this->postJson('/ai-assistant/api/documents', [])->assertStatus(401);
        $this->api('fsai_wrong', ['identifier' => 'x', 'content' => 'y'])->assertStatus(401);
        $this->api($token, ['identifier' => '', 'public_url' => 'javascript:alert(1)'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['identifier', 'content', 'public_url'], 'errors');

        Bus::fake([AiIndexDocument::class]);
        $response = $this->api($token, [
            'identifier' => 'setup/android',
            'content'    => "# Android setup\n\nOpen the app on Android.",
            'public_url' => 'https://93.184.215.14/en/setup/android',
        ]);
        $response->assertStatus(202)->assertJson([
            'status'   => 'success',
            'document' => ['title' => 'Android setup', 'identifier' => 'setup/android', 'status' => 'pending', 'chunks_count' => 0],
            'indexing' => ['status' => 'queued'],
        ]);
        $document = Document::find($response->json('document.id'));
        $this->assertSame(route('ai.documents.api.show', ['id' => $document->id]), $response->json('status_url'));
        Bus::assertDispatchedTimes(AiIndexDocument::class, 1);
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson($response->json('status_url'))
            ->assertOk()->assertJsonPath('document.status', 'pending');
        Bus::dispatched(AiIndexDocument::class)->first()->handle();
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson($response->json('status_url'))
            ->assertOk()->assertJsonPath('document.status', 'indexed')->assertJsonPath('document.chunks_count', 1);

        // The same again: unchanged.
        $this->api($token, ['identifier' => 'setup/android', 'content' => "# Android setup\n\nOpen the app on Android.", 'public_url' => 'https://93.184.215.14/en/setup/android'])
            ->assertStatus(200)
            ->assertJson(['indexing' => ['status' => 'skipped']]);

        // Without a public URL: private.
        $this->api($token, ['identifier' => 'internal notes', 'content' => 'Invoices are sent monthly.'])
            ->assertStatus(202)
            ->assertJson(['document' => ['source_url' => null]]);
        $this->assertSame('', Document::where('title', 'internal notes')->first()->localizedUrl('en'));
    }

    public function testFailedApiIndexingKeepsOnlyAReferenceInTheResponseAndDocument()
    {
        $token = DocumentApiKey::issue($this->mailbox->id);
        $key = 'embedding-secret-key-123';
        Option::set('aiassistant.documentation.embedding_api_key', encrypt($key));
        Option::$cache = [];
        \Log::spy();
        Embeddings::fake(function () use ($key, $token) {
            throw new \RuntimeException('Provider failed: '.$key.' Authorization: Bearer '.$token);
        });

        Bus::fake([AiIndexDocument::class]);
        $response = $this->api($token, ['identifier' => 'setup/android', 'content' => 'Restart the Android app.']);
        $response->assertStatus(202)->assertJsonPath('indexing.status', 'queued');
        Bus::dispatched(AiIndexDocument::class)->first()->handle();

        $status = $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson($response->json('status_url'));
        $status->assertOk()->assertJsonPath('document.status', 'failed');
        $detail = $status->json('document.last_error');
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $detail);
        $this->assertSame($detail, Document::where('source_identifier', Document::apiSourceIdentifier('setup/android'))->value('last_error'));
        $this->assertStringNotContainsString($key, $response->getContent());
        $this->assertStringNotContainsString($token, $response->getContent());
        $this->assertStringNotContainsString($key, $status->getContent());
        $this->assertStringNotContainsString($token, $status->getContent());
        $reference = substr($detail, -13, 12);
        \Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, '['.$reference.']') && str_contains($message, 'Provider failed: [redacted] Authorization: Bearer [redacted]') && !str_contains($message, $key) && !str_contains($message, $token))->once();
    }

    public function testAnOlderIndexingJobCannotCommitAfterTheContentChanges()
    {
        $token = DocumentApiKey::issue($this->mailbox->id);
        Bus::fake([AiIndexDocument::class]);
        $response = $this->api($token, ['identifier' => 'guide', 'content' => 'Android guide.']);
        $document = Document::find($response->json('document.id'));
        $first_generation = $document->content_generation;
        $changed = false;

        Embeddings::fake(function ($prompt) use ($document, &$changed) {
            if (!$changed) {
                $changed = true;
                $current = $document->fresh();
                $current->setContent('Invoices guide.');
                $current->save();
                $current->setContent('Android guide.');
                $current->save();
                AiIndexDocument::dispatch($document->id);
            }

            return array_fill(0, count($prompt->inputs), [1.0, 0.0, 0.1]);
        });

        Bus::dispatched(AiIndexDocument::class)->first()->handle();
        $this->assertNotSame($first_generation, $document->fresh()->content_generation);
        $this->assertSame(Document::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(0, $document->chunks()->count());
        Bus::dispatched(AiIndexDocument::class)->last()->handle();
        $this->assertSame(Document::STATUS_INDEXED, $document->fresh()->status);
        $this->assertSame('Android guide.', $document->chunks()->first()->content);
    }

    public function testChangedEmbeddingConfigurationExcludesOldVectorsUntilReindexing()
    {
        $document = $this->addDocument();
        $old_fingerprint = $document->fresh()->embedding_fingerprint;
        $this->assertNotEmpty(Documents::search($this->mailbox->id, 'Android'));

        Option::set('aiassistant.documentation.embedding_base_url', 'https://embed.example.org/v1');
        Option::$cache = [];

        $this->assertNotSame($old_fingerprint, Documents::embeddingFingerprint());
        $this->assertTrue(Documents::needsIndexing($document->fresh()));
        $this->assertSame([], Documents::search($this->mailbox->id, 'Android'));

        Documents::index($document);
        $this->assertSame(Documents::embeddingFingerprint(), $document->fresh()->embedding_fingerprint);
        $this->assertNotEmpty(Documents::search($this->mailbox->id, 'Android'));
    }

    // GitHub.

    public function testGitHubLinks()
    {
        $this->assertSame(['owner' => 'acme', 'repo' => 'docs', 'type' => 'file', 'ref' => 'main', 'path' => 'guides/setup.md'], GitHub::parse('https://github.com/acme/docs/blob/main/guides/setup.md'));
        $this->assertSame(['owner' => 'acme', 'repo' => 'docs', 'type' => 'folder', 'ref' => 'main', 'path' => 'guides'], GitHub::parse('https://github.com/acme/docs/tree/main/guides/'));
        $this->assertSame(['owner' => 'acme', 'repo' => 'docs', 'type' => 'folder', 'ref' => null, 'path' => ''], GitHub::parse('https://github.com/acme/docs'));
        $this->assertSame(['owner' => 'acme', 'repo' => 'docs', 'type' => 'file', 'ref' => 'v2', 'path' => 'a b.md'], GitHub::parse('https://raw.githubusercontent.com/acme/docs/v2/a%20b.md'));
        $this->assertNull(GitHub::parse('https://github.com/acme/docs/blob/main'));
        $this->assertNull(GitHub::parse('https://docs.example.com/en/setup'));
        // The file is the link: .md is kept, no other languages are guessed.
        $this->assertSame('https://github.com/acme/docs/blob/main/en/setup.md', Document::normalizeSourceUrl('https://github.com/acme/docs/blob/main/en/setup.md'));
        $this->assertSame([], Document::localizedUrlsFor('https://github.com/acme/docs/blob/main/en/setup.md'));
    }

    /**
     * GitHub answers for a repository: its details, a tree and files (path => Markdown).
     */
    protected function fakeGitHub(array $files, $private = true)
    {
        $tree = array_map(fn ($path) => ['path' => $path, 'type' => 'blob'], array_keys($files));
        $tree[] = ['path' => 'guides', 'type' => 'tree'];
        $tree[] = ['path' => 'guides/logo.png', 'type' => 'blob'];
        $pages = ['https://api.github.com/repos/acme/docs/git/trees/main?recursive=1' => Http::response(['tree' => $tree, 'truncated' => false])];
        foreach ($files as $path => $markdown) {
            $pages['https://api.github.com/repos/acme/docs/contents/'.$path.'?ref=main'] = Http::response($markdown);
        }
        $pages['https://api.github.com/repos/acme/docs'] = Http::response(['default_branch' => 'main', 'private' => $private]);
        $this->fakePages($pages);
    }

    /**
     * A repository is read with its owner's token, else the one for other owners; no other is tried.
     */
    public function testPrivateGitHubFileIsReadWithItsOwnersToken()
    {
        $this->assertSame(['message' => 'Saved', 'error' => null, 'property' => null], $this->documentation($this->admin, $this->mailbox, 'addGithubToken', ['owner' => 'Acme', 'token' => 'github_pat_acme']));
        $this->documentation($this->admin, $this->mailbox, 'addGithubToken', ['owner' => '', 'token' => 'ghp_classic_others']);
        $this->assertSame('owner', $this->documentation($this->admin, $this->mailbox, 'addGithubToken', ['owner' => 'not/valid', 'token' => 'x'])['property']);
        $this->assertSame('token', $this->documentation($this->admin, $this->mailbox, 'addGithubToken', ['owner' => 'other', 'token' => ' '])['property']);
        $this->assertSame(['acme' => 'github_pat_acme', '' => 'ghp_classic_others'], GitHub::tokens($this->mailbox->id));
        $this->assertStringNotContainsString('github_pat_acme', json_encode(Option::get('aiassistant.github_token')));
        // Shown by owner, the token's kind and last characters only.
        $this->assertSame([['owner' => 'acme', 'preview' => 'github_pat_…acme'], ['owner' => '', 'preview' => 'ghp_…hers']], $this->documentationPage()['githubTokens']);
        $this->assertStringNotContainsString('github_pat_acme', $this->actingAs($this->admin)->get($this->pageUrl())->getContent());

        $this->fakeGitHub(['guides/setup.md' => "# Setup\n\nOpen the app on Android."]);
        $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => 'https://github.com/acme/docs/blob/main/guides/setup.md']);

        $document = Document::first();
        $this->assertSame(Document::STATUS_INDEXED, $document->status);
        $this->assertSame('Setup', $document->title);
        $this->assertSame(1, $document->chunks()->count());
        // Never linked for customers.
        $this->assertTrue($document->isPrivate());
        $this->assertSame('', $document->localizedUrl('en'));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer github_pat_acme'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghp_classic_others'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization') && !str_starts_with($request->url(), 'https://api.github.com/'));
        $this->assertSame('ghp_classic_others', GitHub::tokenFor('someone-else', $this->mailbox->id));

        // Removed one by one; the token saved before owners is for all of them.
        $this->documentation($this->admin, $this->mailbox, 'removeGithubToken', ['owner' => 'acme']);
        $this->assertSame(['' => 'ghp_classic_others'], GitHub::tokens($this->mailbox->id));
        Option::set('aiassistant.github_token', [$this->mailbox->id => encrypt('github_pat_old')]);
        $this->assertSame('github_pat_old', GitHub::tokenFor('acme', $this->mailbox->id));
        $this->assertSame('', GitHub::tokenFor('acme', $this->createMailbox()->id));
    }

    public function testGitHubFolderAddsItsMarkdownFilesAndKeepsThemInStep()
    {
        $this->fakeGitHub([
            'guides/android.md'       => "# Android\n\nOpen the app on Android.",
            'guides/billing/invoices.mdx' => "# Invoices\n\nInvoices are monthly.",
            'README.md'               => '# Not in the folder',
        ], false);
        $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => 'https://github.com/acme/docs/tree/main/guides']);

        $folder = Document::where('source_type', Document::SOURCE_TYPE_FOLDER)->first();
        $this->assertSame('docs/guides', $folder->title);
        $this->assertSame(Document::STATUS_INDEXED, $folder->status);
        $this->assertSame(['Android', 'Invoices'], $folder->files()->sortBy('title')->pluck('title')->values()->all());
        $this->assertSame([Document::STATUS_INDEXED], $folder->files()->pluck('status')->unique()->values()->all());
        $this->assertFalse($folder->files()->first()->isPrivate());
        $this->assertSame(0, $folder->chunks()->count());
        $documents = $this->documentationPage()['documents'];
        $this->assertSame([['docs/guides', true, false, 2], ['Android', false, true, 1], ['Invoices', false, true, 1]], array_map(fn ($document) => [$document['title'], $document['isFolder'], $document['inFolder'], $document['chunks']], $documents));
        $this->assertSame('2 pages', collect(\App\Misc\MailboxSettings::pages($this->mailbox, $this->admin))->firstWhere('id', 'mailboxes.documentation')['value']);

        // A file disabled stays so; one gone from the folder is deleted.
        $android = $folder->files()->firstWhere('title', 'Android');
        $this->documentation($this->admin, $this->mailbox, 'enable', ['documentId' => (string) $android->id, 'isEnabled' => false]);
        $this->fakeGitHub(['guides/android.md' => "# Android\n\nOpen the app on Android."], false);
        $this->artisan('tallport:ai-index-documents', ['--fetch' => true])->assertExitCode(0);
        $this->assertSame(['Android'], $folder->files()->pluck('title')->all());
        $this->assertFalse($android->fresh()->enabled);
        // Embedding changes don't queue the folder itself.
        Documents::queueStale();
        $this->assertSame(Document::STATUS_INDEXED, $folder->fresh()->status);

        // Deleted with its files.
        $this->documentation($this->admin, $this->mailbox, 'delete', ['documentId' => (string) $folder->id]);
        $this->assertSame(0, Document::count());
    }

    public function testFailedGitHubFolderIsShown()
    {
        $this->fakePages(['https://api.github.com/repos/acme/docs' => Http::response(['message' => 'Not Found'], 404)]);
        $this->documentation($this->admin, $this->mailbox, 'addPages', ['urls' => 'https://github.com/acme/docs']);

        $folder = Document::first();
        $this->assertSame(Document::STATUS_FAILED, $folder->status);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $folder->last_error);
    }

    // Command.

    public function testCommandFetchesChangedPagesAgain()
    {
        $document = $this->addDocument();

        $this->fakePages(['https://93.184.215.14/en/android.md' => Http::response("# Android\n\nInvoices on Android.")]);
        $this->artisan('tallport:ai-index-documents', ['--fetch' => true])
            ->expectsOutputToContain('#'.$document->id.' Android: 1 chunks')
            ->assertExitCode(0);
        $this->assertEquals([1, 1, 0.1], $document->chunks()->first()->embedding);

        // Unchanged: nothing to do.
        $this->artisan('tallport:ai-index-documents', ['--fetch' => true])->doesntExpectOutputToContain('chunks')->assertExitCode(0);

        $this->fakePages([]);
        $this->artisan('tallport:ai-index-documents', ['--fetch' => true, '--document' => $document->id])->assertExitCode(1);
        $this->assertSame(Document::STATUS_FAILED, $document->fresh()->status);

        Option::set('aiassistant.provider', 'anthropic');
        $this->artisan('tallport:ai-index-documents')->expectsOutputToContain('nothing to index')->assertExitCode(0);
    }

    // Fetching and indexing, when it doesn't work out.

    /**
     * Only public pages are fetched, also after a redirect; a page too large or
     * empty is refused; without a title the page's address names it.
     */
    public function testFetchingPages()
    {
        $error = function ($url) {
            try {
                Documents::fetch($url);
            } catch (\Exception $e) {
                return $e->getMessage();
            }

            return null;
        };

        $this->assertSame('Only public http and https URLs can be fetched.', $error('http://127.0.0.1/en/admin'));
        $this->fakePages(['https://93.184.215.14/en/moved.md' => Http::response('', 302, ['Location' => 'http://127.0.0.1/en/secret.md'])]);
        $this->assertSame('Only public http and https URLs can be fetched.', $error('https://93.184.215.14/en/moved'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));

        $this->fakePages([
            'https://93.184.215.14/en/huge.md'  => Http::response(str_repeat('x', Documents::MAX_DOCUMENT_BYTES + 1)),
            'https://93.184.215.14/en/empty.md' => Http::response(" \n"),
            'https://93.184.215.14/en/getting-started_guide.md' => Http::response('Just text.'),
        ]);
        $this->assertSame('Unable to fetch Markdown: larger than '.Documents::MAX_DOCUMENT_BYTES.' bytes', $error('https://93.184.215.14/en/huge'));
        $this->assertSame('Unable to fetch Markdown: empty response', $error('https://93.184.215.14/en/empty'));
        $this->assertSame('Getting Started Guide', Documents::fetch('https://93.184.215.14/en/getting-started_guide')['title']);
    }

    public function testDocumentRedirectsUseNewCheckedConnections()
    {
        config(['app.remote_host_white_list' => 'localhost,127.0.0.1,::1']);
        $requests = [];
        Http::fake(function ($request, $options) use (&$requests) {
            $requests[] = [$request->url(), $options['allow_redirects'], $options['proxy'], $options['curl'][CURLOPT_RESOLVE][0]];

            return str_contains($request->url(), 'moved.md')
                ? Http::response('', 302, ['Location' => '/target.md'])
                : Http::response('# Target');
        });

        $this->assertSame('# Target', Documents::fetch('http://localhost/moved')['content']);
        $this->assertCount(2, $requests);
        $this->assertSame(['http://localhost/moved.md', false, ''], array_slice($requests[0], 0, 3));
        $this->assertSame(['http://localhost/target.md', false, ''], array_slice($requests[1], 0, 3));
        $this->assertMatchesRegularExpression('/^localhost:80:(127\\.0\\.0\\.1|\\[::1\\])$/', $requests[0][3]);
        $this->assertSame($requests[0][3], $requests[1][3]);
    }

    public function testDocumentTransferStopsAtByteLimit()
    {
        Http::fake(function ($request, $options) {
            $this->assertSame('identity', $request->header('Accept-Encoding')[0]);
            $this->assertFalse(($options['progress'])(0, Documents::MAX_DOCUMENT_BYTES, 0, 0));
            $this->assertTrue(($options['progress'])(0, Documents::MAX_DOCUMENT_BYTES + 1, 0, 0));

            throw new \RuntimeException('Transfer aborted');
        });

        $this->expectExceptionMessage('Unable to fetch Markdown: larger than '.Documents::MAX_DOCUMENT_BYTES.' bytes');
        Documents::fetch('https://93.184.215.14/en/large');
    }

    public function testDocumentRejectsOversizedContentLengthBeforeBody()
    {
        Http::fake(function ($request, $options) {
            ($options['on_headers'])(new \GuzzleHttp\Psr7\Response(200, ['Content-Length' => (string) (Documents::MAX_DOCUMENT_BYTES + 1)]));

            $this->fail('The response should be rejected before receiving its body.');
        });

        $this->expectExceptionMessage('Unable to fetch Markdown: larger than '.Documents::MAX_DOCUMENT_BYTES.' bytes');
        Documents::fetch('https://93.184.215.14/en/large');
    }

    public function testIndexingFailuresAreKept()
    {
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Empty', 'source_url' => 'api://empty', 'source_type' => 'api', 'content' => "---\ntitle: Empty\n---\n"])->save();
        try {
            Documents::index($document);
            $this->fail('Indexed nothing.');
        } catch (\Exception $e) {
            $this->assertSame('Document has no indexable content', $e->getMessage());
        }
        $this->assertSame(Document::STATUS_FAILED, $document->fresh()->status);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $document->fresh()->last_error);

        // The provider answering with too few embeddings.
        Embeddings::fake(fn ($prompt) => [[1.0, 0.0, 0.1]]);
        $this->expectExceptionMessage('Embeddings count does not match chunk count');
        Documents::embed(['One', 'Two']);
    }

    public function testTerminalIndexingFailureDoesNotOverwriteAnIndexedDocument()
    {
        $document = new Document();
        $document->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Guide', 'source_url' => 'api://guide', 'source_type' => 'api', 'content' => 'Guide.'])->save();
        $job = new \App\Jobs\AiIndexDocument($document->id);

        $job->failed(new \RuntimeException('Worker timed out'));
        $this->assertSame(Document::STATUS_FAILED, $document->fresh()->status);
        $this->assertMatchesRegularExpression('/^Error occurred \(ID: [A-F0-9]{12}\)$/', $document->fresh()->last_error);

        $document->status = Document::STATUS_INDEXED;
        $document->last_error = null;
        $document->save();
        $job->failed(new \RuntimeException('A late failure'));
        $this->assertSame(Document::STATUS_INDEXED, $document->fresh()->status);
        $this->assertNull($document->fresh()->last_error);
    }

    public function testEmbeddingsNeedAProviderThatMakesThem()
    {
        Option::set('aiassistant.providers', [['id' => 'p1', 'provider' => 'anthropic', 'api_key' => encrypt('sk-ant'), 'base_url' => '']]);
        Option::set('aiassistant.embedding_provider', 'p1');
        Option::$cache = [];

        $this->assertFalse(Documents::available());
        $this->expectExceptionMessage('The embedding provider does not support embeddings');
        Documents::embed(['Android']);
    }

    /**
     * Paragraphs of only spaces are skipped; a long paragraph closes the chunk before it.
     */
    public function testChunksAroundLongParagraphs()
    {
        $chunks = Documents::chunks("Intro.\n\n   \n\n".str_repeat('y', 600)."\n\nOutro.", 500, 0);

        $this->assertSame(['Intro.', str_repeat('y', 500), str_repeat('y', 100), 'Outro.'], $chunks);
    }

    public function testSearchOrdersByScoreAndNeedsAQuestion()
    {
        $this->addDocument();
        $second = new Document();
        $second->forceFill(['mailbox_id' => $this->mailbox->id, 'title' => 'Android invoices', 'source_url' => 'api://invoices', 'source_type' => 'api', 'content' => 'Invoices in the Android app.'])->save();
        Documents::index($second);

        $this->assertSame(['Android invoices', 'Android setup'], array_column(Documents::search($this->mailbox->id, 'Android invoice'), 'title'));
        $this->assertSame(['Android invoices'], array_column(Documents::search($this->mailbox->id, 'Android invoice', 'en', 1), 'title'));
        $this->assertSame(['Android setup', 'Android invoices'], array_column(Documents::search($this->mailbox->id, 'Android'), 'title'));
        $this->assertSame(['Android setup'], array_column(Documents::search($this->mailbox->id, 'Android', 'en', 1), 'title'));
        $this->assertSame([], Documents::search($this->mailbox->id, '  '));
    }
}
