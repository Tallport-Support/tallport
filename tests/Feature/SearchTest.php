<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Search\ConversationSearch;
use App\Search\Indexer;
use App\Thread;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Conversation search on the full-text index, on the suite's database
 * (SearchMariaDBTest: on MariaDB too). MariaDB's and MySQL's full-text
 * indexes only see committed rows, so there these tests don't run in a
 * transaction: they empty the tables afterwards.
 */
class SearchTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support', 'email' => 'support@search.example']);
    }

    /**
     * No transaction: committed rows, removed when the test is done (with
     * DELETE: TRUNCATE recreates the full-text index, with stopwords).
     */
    public function beginDatabaseTransaction()
    {
        if (Indexer::driver() != 'mysql') {
            // PostgreSQL's and SQLite's indexes see the transaction's rows.
            parent::beginDatabaseTransaction();

            return;
        }
        $this->beforeApplicationDestroyed(function () {
            \DB::statement('SET FOREIGN_KEY_CHECKS = 0');
            foreach (\DB::select('SHOW TABLES') as $table) {
                $name = array_values((array) $table)[0];
                if ($name != 'migrations') {
                    \DB::table($name)->delete();
                }
            }
            \DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            \Option::$cache = [];
        });
    }

    protected function conversation($subject, $body, $from = 'Casey Customer <casey@customer.example.org>', $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => $from, 'to' => $mailbox->email, 'subject' => $subject, 'body' => $body]));

        return Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function reply(Conversation $conversation, $body)
    {
        $this->sendReply($this->agent, [
            'mailbox_id' => $conversation->mailbox_id, 'conversation_id' => $conversation->id, 'body' => '<p>'.$body.'</p>',
        ]);
    }

    /**
     * IDs of the conversations found, in order.
     */
    protected function search($q, $filters = [], $user = null)
    {
        $user = $user ?: $this->agent;
        request()->merge(['sorting' => ['sort_by' => 'relevance', 'order' => 'desc']]);

        return collect(ConversationSearch::paginate($q, $filters, $user)->items())->pluck('id')->all();
    }

    /**
     * IDs of the conversations the API finds (Conversation/query with text), in order.
     */
    protected function found($text, array $more = [], $user = null)
    {
        return $this->result('Conversation/query', array_merge(['filter' => ['text' => $text]], $more), $user)['ids'];
    }

    protected function ready()
    {
        $this->artisan('tallport:search-index')->assertExitCode(0);
        $this->assertTrue(ConversationSearch::available());
    }

    public function testWordsAnywhereInTheConversation()
    {
        $jacket = $this->conversation('Broken zipper', 'The zipper of my winter jacket broke.');
        $this->reply($jacket, 'We will send a replacement right away.');
        $other = $this->conversation('Invoice', 'Please send the invoice again.');
        $this->ready();

        $this->assertSame([$jacket->id], $this->search('jacket replacement'), 'Words from different messages.');
        $this->assertSame([$jacket->id], $this->search('JACKET Replace'), 'Any case; the start of a word.');
        $this->assertSame([], $this->search('jacket invoice'), 'Every word must be there.');
        $this->assertSame([$jacket->id], $this->search('"winter jacket"'));
        $this->assertSame([], $this->search('"jacket winter"'), 'A phrase in that order.');
        $this->assertEqualsCanonicalizing([$jacket->id, $other->id], $this->search('send'));
        $this->assertSame([$other->id], $this->search('send -jacket'));
    }

    public function testStopwordsAndShortWordsAndChinese()
    {
        $about = $this->conversation('Question', 'What about my order? It is a QR code.');
        $chinese = $this->conversation('VPN', 'VPN服务费用是多少？');
        $this->ready();

        $this->assertSame([$about->id], $this->search('about'));
        $this->assertSame([$about->id], $this->search('qr code'), 'Words shorter than the index keeps.');
        $this->assertSame([], $this->search('od'), 'Short words from the start of a word.');
        $this->assertSame([$chinese->id], $this->search('服务'), 'Text without spaces between words.');
        $this->assertSame([$chinese->id], $this->search('vpn 费用'));
    }

    public function testAccentsDontMatter()
    {
        $dessert = $this->conversation('Crème brûlée', 'Un café, s\'il vous plaît.');
        $this->ready();

        $this->assertSame([$dessert->id], $this->search('creme cafe'));
        $this->assertSame([$dessert->id], $this->search('BRÛLÉE'));
    }

    /**
     * PostgreSQL and SQLite after the update that brought their index:
     * existing rows are indexed again, and searches wait for that.
     */
    public function testIndexAddedToExistingRows()
    {
        $conversation = $this->conversation('Broken zipper', 'My jacket broke.');
        $this->ready();

        if (!class_exists(\SearchIndexOnPostgresqlAndSqlite::class)) {
            require database_path('migrations/2026_11_10_010101_search_index_on_postgresql_and_sqlite.php');
        }
        $migration = new \SearchIndexOnPostgresqlAndSqlite();
        $migration->down();
        $migration->up();
        \Option::$cache = [];

        $this->assertSame(Indexer::driver() == 'mysql', ConversationSearch::available());
        $this->ready();
        $this->assertSame([$conversation->id], $this->search('jacket'));
    }

    public function testBestMatchesFirst()
    {
        $body_only = $this->conversation('Hello', 'Something about a refund.');
        $subject = $this->conversation('Refund request', 'Please help.');
        $body_only->last_reply_at = now()->addHour();
        $body_only->save();
        $this->ready();

        $this->assertSame([$subject->id, $body_only->id], $this->search('refund'), 'The subject counts more than the date.');

        request()->merge(['sorting' => ['sort_by' => 'date', 'order' => 'desc']]);
        $this->assertSame([$body_only->id, $subject->id], collect(ConversationSearch::paginate('refund', [], $this->agent)->items())->pluck('id')->all(), 'Sorted by date when asked.');
    }

    /**
     * Search results sorted in the list by date sent or last activity, with
     * and without the full-text index.
     */
    public function testSortedByDateSentOrLastActivity()
    {
        $sent_early = $this->conversation('Refund one', 'A refund please.');
        $sent_late = $this->conversation('Refund two', 'A refund please.');
        \DB::table('conversations')->where('id', $sent_early->id)->update(['last_sent_at' => now()->subDays(3), 'last_activity_at' => now()->subDays(2)]);
        \DB::table('conversations')->where('id', $sent_late->id)->update(['last_sent_at' => now()->subHour(), 'last_activity_at' => now()]);
        $sorted = fn ($property, $ascending) => $this->found('refund', ['sort' => [['property' => $property, 'isAscending' => $ascending]]]);
        $late_first = [(string) $sent_late->id, (string) $sent_early->id];

        foreach ([false, true] as $indexed) {
            if ($indexed) {
                $this->ready();
            }
            $this->assertSame($late_first, $sorted('lastSentAt', false));
            $this->assertSame(array_reverse($late_first), $sorted('lastSentAt', true));
            $this->assertSame($late_first, $sorted('lastActivityAt', false));
        }
    }

    public function testNumberFirst()
    {
        $first = $this->conversation('First', 'Nothing here.');
        $second = $this->conversation('Second', 'Order '.$first->number.' arrived late.');
        $this->ready();

        $this->assertSame($first->id, $this->search((string) $first->number)[0]);
    }

    public function testOperators()
    {
        $other_mailbox = $this->createMailbox([$this->agent], ['name' => 'Sales', 'email' => 'sales@search.example']);
        $casey = $this->conversation('Order help', 'Where is my order?');
        $robin = $this->conversation('Order status', 'My order is late.', 'Robin Buyer <robin@buyer.example.org>');
        $sales = $this->conversation('Order quote', 'A quote for an order please.', 'Robin Buyer <robin@buyer.example.org>', $other_mailbox);
        $robin->setStatus(Conversation::STATUS_CLOSED);
        $robin->has_attachments = true;
        $robin->save();
        $casey->created_at = now()->subDays(10);
        $casey->save();
        $this->ready();

        $this->assertEqualsCanonicalizing([$robin->id, $sales->id], $this->search('order from:robin'));
        $this->assertEqualsCanonicalizing([$robin->id, $sales->id], $this->search('from:robin@buyer.example.org'));
        $this->assertSame([$casey->id], $this->search('order -from:robin'));
        $this->assertSame([$sales->id], $this->search('to:sales@search.example'));
        $this->assertSame([$robin->id], $this->search('subject:status'));
        $this->assertSame([$sales->id], $this->search('order mailbox:sales'));
        $this->assertSame([], $this->search('order mailbox:nothing'));
        $this->assertSame([$robin->id], $this->search('order is:closed'));
        $this->assertEqualsCanonicalizing([$casey->id, $sales->id], $this->search('order is:open'));
        $this->assertSame([$robin->id], $this->search('has:attachment'));
        $this->assertSame([$casey->id], $this->search('order before:'.now()->subDays(5)->format('Y-m-d')));
        $this->assertEqualsCanonicalizing([$robin->id, $sales->id], $this->search('order after:'.now()->subDay()->format('Y-m-d')));
        $this->assertSame([$robin->id], $this->search('order', ['status' => [Conversation::STATUS_CLOSED]]), 'The filter form still works.');
    }

    public function testOnlyMailboxesTheUserCanSee()
    {
        $hidden = $this->createMailbox([], ['name' => 'Hidden', 'email' => 'hidden@search.example']);
        $this->conversation('Secret', 'A secret plan.', 'Casey Customer <casey@customer.example.org>', $hidden);
        $this->ready();

        $this->assertSame([], $this->search('secret'));
        $this->assertCount(1, $this->search('secret', [], $this->createAdmin()));
    }

    public function testExcerpts()
    {
        $conversation = $this->conversation('Broken zipper', 'Long ago I bought a coat. The zipper of my winter jacket broke yesterday & now it is cold.');
        $this->ready();

        $ids = $this->found('jacket broke');
        $this->assertSame([(string) $conversation->id], $ids);
        $snippets = $this->result('SearchSnippet/get', ['filter' => ['text' => 'jacket broke'], 'conversationIds' => array_merge($ids, ['999999'])]);
        $this->assertStringContainsString('winter <mark>jacket</mark> <mark>broke</mark> yesterday &amp; now', $snippets['list'][0]['preview']);
        $this->assertSame(['999999'], $snippets['notFound']);
        $this->assertNull($this->result('SearchSnippet/get', ['filter' => ['text' => 'from:casey'], 'conversationIds' => $ids])['list'][0]['preview'], 'No words to show.');
        $this->assertSame('invalidArguments', $this->failure('SearchSnippet/get', ['filter' => [], 'conversationIds' => $ids]));
        $this->assertSame('invalidArguments', $this->failure('SearchSnippet/get', ['filter' => ['text' => 'jacket'], 'conversationIds' => 'all']));
        $this->assertSame([], $this->result('SearchSnippet/get', ['filter' => ['text' => 'jacket'], 'conversationIds' => $ids], $this->createUser())['list'], 'Only theirs.');

        // A conversation's number: that conversation.
        $this->assertSame([(string) $conversation->id], $this->found('#'.$conversation->number));
    }

    /**
     * Deleted conversations are among the results (the list says so before their subject).
     */
    public function testDeletedConversationsAreFound()
    {
        $conversation = $this->conversation('Broken zipper', 'The zipper of my winter jacket broke.');
        $conversation->state = \App\Conversation::STATE_DELETED;
        $conversation->save();
        $this->ready();

        $this->assertSame([(string) $conversation->id], $this->found('zipper'));
        $this->assertSame([], $this->found('zipper', ['filter' => ['text' => 'zipper', 'states' => [Conversation::STATE_PUBLISHED]]]));
    }

    public function testNextPagesKeepTheOrder()
    {
        $body_only = $this->conversation('Hello', 'Something about a refund.');
        $subject = $this->conversation('Refund request', 'Please help with a refund.');
        $body_only->last_reply_at = now()->addHour();
        $body_only->save();
        $this->ready();

        $page = $this->result('Conversation/query', ['filter' => ['text' => 'refund'], 'position' => 1, 'limit' => 1, 'calculateTotal' => true]);
        $this->assertSame([(string) $body_only->id], $page['ids']);
        $this->assertSame(2, $page['total']);
        $this->assertSame([(string) $subject->id], $this->found('refund', ['limit' => 1]));
    }

    public function testIndexFollowsChanges()
    {
        $conversation = $this->conversation('Broken zipper', 'My jacket broke.');
        $this->ready();

        $conversation->subject = 'Torn sleeve';
        $conversation->save();
        $this->assertSame([$conversation->id], $this->search('sleeve'));

        $customer = $conversation->customer;
        $customer->first_name = 'Quinnella';
        $customer->save();
        $this->assertSame([], $this->search('quinnella'), 'Customers\' conversations are indexed in the background.');
        $this->artisan('tallport:search-index');
        $this->assertSame([$conversation->id], $this->search('quinnella'));

        $this->reply($conversation, 'A new sleeve is on its way.');
        $this->assertSame([$conversation->id], $this->search('"on its way"'));

        $conversation->deleteForever();
        $this->assertSame(0, \DB::table(Indexer::TABLE)->count());
    }

    public function testIndexingInTheBackground()
    {
        $conversation = $this->conversation('Broken zipper', 'My jacket broke.');
        $this->assertFalse(ConversationSearch::available(), 'Not until every conversation is indexed.');

        // Before: the search without the index (and no Search Tips: the app's search.indexed).
        $this->assertSame([(string) $conversation->id], $this->found('jacket'));
        $this->assertFalse(\App\Misc\BrowserApp::config($this->agent)['search']['indexed']);

        \DB::table(Indexer::TABLE)->delete();
        $this->artisan('tallport:search-index')->expectsOutputToContain('in the index: 1 of 1')->assertExitCode(0);
        $this->assertSame([$conversation->id], $this->search('jacket'));

        $this->artisan('tallport:search-index', ['--rebuild' => true])->assertExitCode(0);
        $this->assertNotNull(\DB::table(Indexer::TABLE)->value('indexed_at'));

        \DB::table('conversations')->delete();
        $this->artisan('tallport:search-index', ['--prune' => true, '--seconds' => 0])->expectsOutputToContain('Removed: 1');

        $admin = $this->createAdmin();
        $status = $this->systemStatusText($admin);
        $this->assertStringContainsString('Search Index', $status);
        $this->assertMatchesRegularExpression('#(MariaDB|MySQL|PostgreSQL|SQLite) \d+\.\d+#', $status, 'The database and its version.');
    }

    /**
     * A change in a transaction leaves the index rows alone until it is saved: on MariaDB (snapshot
     * isolation) a row another request indexed meanwhile ends the transaction, and the rest of the
     * change was saved without it (a merged customer deleted, their conversation not moved).
     */
    public function testAMergeWhileAnotherRequestIndexesTheConversationMovesAllOfIt()
    {
        if (Indexer::driver() != 'mysql') {
            $this->markTestSkipped('Two connections to one database: MariaDB and MySQL only.');
        }
        $conversation = $this->conversation('Order', 'Where is my order?', 'Robin <robin@customer.example.org>');
        $robin = $conversation->customer;
        // Without a name: the merge gives them Robin's.
        $known = $this->createCustomer('known@customer.example.org', ['first_name' => '', 'last_name' => '']);

        config(['database.connections.other_request' => config('database.connections.'.\DB::getDefaultConnection())]);
        $indexed = false;
        Customer::saving(function () use ($conversation, &$indexed) {
            if (!$indexed) {
                $indexed = true;
                \DB::connection('other_request')->table(Indexer::TABLE)->where('conversation_id', $conversation->id)->update(['indexed_at' => now()->subMinute()]);
            }
        });

        \DB::transaction(fn () => $known->mergeWith($robin), 3);

        $this->assertTrue($indexed);
        $this->assertNull(Customer::find($robin->id));
        $this->assertSame($known->id, $conversation->fresh()->customer_id);
        $this->assertSame([$known->id], $conversation->threads()->whereNotNull('customer_id')->distinct()->pluck('customer_id')->all());
        $this->assertSame([$conversation->id], $this->search('robin'));
    }

    public function testCustomerSearchMatchesEveryWord()
    {
        $casey = $this->conversation('Hello', 'Hi.', 'Casey Customer <casey@customer.example.org>');
        $this->conversation('Hello', 'Hi.', 'Casey Other <other@elsewhere.example.org>');

        $data = $this->asks($this->actingAs($this->agent)->get('/search?mode=customers&q=casey+customer'), [
            ['Customer/query', ['filter' => ['text' => 'casey customer'], 'limit' => 50, 'calculateTotal' => true], 'query'],
            ['Customer/get', ['#ids' => ['resultOf' => 'query', 'name' => 'Customer/query', 'path' => '/ids'], 'properties' => ['id', 'name', 'emails']], 'customers'],
        ]);
        $this->assertSame([(string) $casey->customer_id], $data['query']['ids']);
        $this->assertSame('casey@customer.example.org', $data['customers']['list'][0]['emails'][0]['email']);
    }

    /**
     * The page: drawn by the browser (js/app/search.js), what it asks for a search; it opens the
     * conversation whose number is searched for, the one found.
     */
    public function testSearchPage()
    {
        $casey = $this->conversation('Broken zipper', 'My jacket broke.');
        $robin = $this->conversation('Jacket', 'Another jacket.', 'Robin Buyer <robin@buyer.example.org>');
        $robin->setStatus(Conversation::STATUS_CLOSED);
        $robin->save();
        $this->ready();

        $filter = ['text' => 'jacket', 'statuses' => [3], 'assigneeId' => null, 'mailboxId' => (string) $this->mailbox->id, 'hasAttachment' => false, 'after' => '2020-01-31'];
        $ids = ['resultOf' => 'query', 'name' => 'Conversation/query', 'path' => '/ids'];
        $data = $this->asks($this->actingAs($this->agent)->get('/search?q=jacket'), [
            ['Conversation/query', ['filter' => $filter, 'limit' => 50, 'calculateTotal' => true], 'query'],
            ['SearchSnippet/get', ['filter' => $filter, '#conversationIds' => $ids], 'snippets'],
        ]);
        $this->assertSame([(string) $robin->id], $data['query']['ids']);
        $this->assertStringContainsString('<mark>jacket</mark>', $data['snippets']['list'][0]['preview']);
        $this->assertSame([50, true], [\App\Misc\BrowserApp::config($this->agent)['search']['page'], \App\Misc\BrowserApp::config($this->agent)['search']['indexed']]);
        $this->assertSame(route('conversations.search'), \App\Misc\BrowserApp::config($this->agent)['urls']['search']);

        // A number: that conversation. Only those of their mailboxes.
        $this->assertSame([(string) $casey->id], $this->found('#'.$casey->number));
        $outsider = $this->createUser();
        $this->assertSame([[], []], [$this->found('jacket', [], $outsider), $this->found('#'.$casey->number, [], $outsider)]);
    }

    /**
     * Conversation/query with text: the search page's conditions, and those refused.
     */
    public function testSearchConditions()
    {
        $casey = $this->conversation('Order help', 'Where is my order?');
        $robin = $this->conversation('Order status', 'My order is late.', 'Robin Buyer <robin@buyer.example.org>');
        $robin->user_id = $this->agent->id;
        $robin->has_attachments = true;
        $robin->save();
        $follower = new \App\Follower();
        $follower->conversation_id = $casey->id;
        $follower->user_id = $this->agent->id;
        $follower->save();
        $both = [(string) $robin->id, (string) $casey->id];

        foreach ([false, true] as $indexed) {
            if ($indexed) {
                $this->ready();
            }
            $found = fn ($conditions) => $this->found('order', ['filter' => ['text' => 'order'] + $conditions, 'sort' => [['property' => 'createdAt', 'isAscending' => false]]]);
            $this->assertSame($both, $found([]));
            $this->assertSame([(string) $robin->id], $found(['assigneeId' => (string) $this->agent->id]));
            $this->assertSame([(string) $casey->id], $found(['assigneeId' => null]));
            $this->assertSame([(string) $robin->id], $found(['customerId' => (string) $robin->customer_id]));
            $this->assertSame([(string) $robin->id], $found(['hasAttachment' => true]));
            $this->assertSame([(string) $casey->id], $found(['isFollowing' => true]));
            $this->assertSame([(string) $casey->id], $found(['subject' => 'help']));
            $this->assertSame([(string) $robin->id], $found(['number' => $robin->number]));
            $this->assertSame([(string) $casey->id], $found(['id' => (string) $casey->id]));
            $this->assertSame($both, $found(['statuses' => [Conversation::STATUS_ACTIVE], 'mailboxId' => (string) $this->mailbox->id]));
            $this->assertSame([], $found(['mailboxId' => (string) $this->createMailbox()->id]), 'Not theirs: none.');
            $this->assertSame([], $found(['before' => '2000-01-01']));
        }
        $this->assertSame('unsupportedFilter', $this->failure('Conversation/query', ['filter' => ['text' => 'order', 'nonsense' => 1]]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['text' => 'order', 'statuses' => [99]]]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['text' => 'order', 'after' => 'never']]));
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['text' => 7]]));
    }
}
