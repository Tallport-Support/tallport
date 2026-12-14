<?php

namespace Tests\Feature;

use App\Api\ApiKey;
use App\Conversation;
use App\Reports\ConversationsReport;
use App\Reports\ProductivityReport;
use App\Reports\Replies;
use App\Reports\Report;
use App\Thread;
use App\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Reports: conversations and productivity, with response times recorded
 * per reply.
 */
class ReportsTest extends FeatureTestCase
{
    use CallsJmap;

    protected $admin;
    protected $agent;
    protected $support;
    protected $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['timezone' => 'UTC']);
        $this->agent = $this->createUser(['first_name' => 'Robin', 'last_name' => 'Reply', 'timezone' => 'UTC']);
        $this->support = $this->createMailbox([$this->agent], ['name' => 'Support']);
        $this->sales = $this->createMailbox([], ['name' => 'Sales']);
    }

    /**
     * A conversation from Casey received at $at.
     */
    protected function conversation($mailbox, Carbon $at, $from = 'casey@customer.example.org')
    {
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => $from, 'to' => $mailbox->email, 'subject' => 'Question']));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->orderBy('id', 'desc')->first();
        Conversation::where('id', $conversation->id)->update(['created_at' => $at]);
        Thread::where('conversation_id', $conversation->id)->update(['created_at' => $at]);

        return $conversation->fresh();
    }

    /**
     * A customer message (no $user) or a user's reply at $at.
     */
    protected function thread(Conversation $conversation, Carbon $at, ?User $user = null)
    {
        $thread = Thread::where('conversation_id', $conversation->id)->where('type', Thread::TYPE_CUSTOMER)->first()->replicate();
        if ($user) {
            $thread->type = Thread::TYPE_MESSAGE;
            $thread->created_by_user_id = $user->id;
            $thread->created_by_customer_id = null;
        }
        $thread->message_id = null;
        $thread->created_at = $at;
        $thread->save();

        return $thread;
    }

    protected function close(Conversation $conversation, Carbon $at, User $user)
    {
        Conversation::where('id', $conversation->id)->update([
            'status' => Conversation::STATUS_CLOSED, 'closed_at' => $at, 'closed_by_user_id' => $user->id,
        ]);
    }

    public function testResponseTimes()
    {
        $start = Carbon::now('UTC')->subDays(2)->setTime(9, 0);
        $conversation = $this->conversation($this->support, $start);
        $this->thread($conversation, $start->copy()->addMinutes(10));
        $first = $this->thread($conversation, $start->copy()->addHour(), $this->agent);
        $this->thread($conversation, $start->copy()->addHours(2));
        $second = $this->thread($conversation, $start->copy()->addMinutes(150), $this->agent);
        $follow_up = $this->thread($conversation, $start->copy()->addHours(3), $this->agent);

        Replies::update([$conversation->id]);

        $rows = \DB::table(Replies::TABLE)->where('conversation_id', $conversation->id)->orderBy('replied_at')->get();
        $this->assertSame([$first->id, $second->id, $follow_up->id], $rows->pluck('thread_id')->map('intval')->all());
        $this->assertSame(3600, (int) $rows[0]->response_time, 'From the first message waiting.');
        $this->assertTrue((bool) $rows[0]->first);
        $this->assertSame(1800, (int) $rows[1]->response_time);
        $this->assertFalse((bool) $rows[1]->first);
        $this->assertNull($rows[2]->response_time, 'Nobody was waiting.');

        // Done again when it changes, and by the command (for what was missed).
        $second->delete();
        Replies::flush();
        $this->assertSame(2, \DB::table(Replies::TABLE)->where('conversation_id', $conversation->id)->count());
        \DB::table(Replies::TABLE)->delete();
        $this->artisan('tallport:report-replies', ['--rebuild' => true])->assertExitCode(0);
        $this->assertSame(2, \DB::table(Replies::TABLE)->where('conversation_id', $conversation->id)->count());
    }

    public function testConversationsReport()
    {
        $today = Carbon::now('UTC')->startOfDay();
        $this->conversation($this->support, $today->copy()->subDays(1)->setTime(10, 0));
        $this->conversation($this->support, $today->copy()->subDays(2)->setTime(10, 0));
        $this->conversation($this->sales, $today->copy()->subDays(2)->setTime(11, 0), 'sam@customer.example.org');
        // The previous 7 days.
        $this->conversation($this->sales, $today->copy()->subDays(10)->setTime(11, 0), 'sam@customer.example.org');

        $data = (new ConversationsReport($this->admin, ['period' => 'last_7']))->data();
        $this->assertSame(['value' => 3, 'change' => 200], $data['metrics']['new']);
        $this->assertSame(3, $data['metrics']['messages']['value']);
        $this->assertSame(2, $data['metrics']['customers']['value']);
        $this->assertSame('casey@customer.example.org', $data['table_customers'][0]['email']);
        $this->assertSame(2, $data['table_customers'][0]['messages']);
        $this->assertSame(['Sales', 'Support'], array_column($data['table_mailboxes'], 'name'));
        $this->assertSame([1, 2], array_column($data['table_mailboxes'], 'new'));
        $this->assertSame(3, array_sum($data['chart']['datasets'][0]['data']));
        $this->assertSame(1, array_sum($data['chart']['datasets'][1]['data']));

        // The browser's figures: camelCase, IDs as strings.
        $report = $this->result('Report/run', ['name' => 'conversations', 'filter' => ['period' => 'last_7']], $this->admin);
        $this->assertSame(['value' => 3, 'change' => 200], $report['metrics']['new']);
        $this->assertSame(['total', 'new', 'messages', 'customers', 'convDay', 'busyDay'], array_keys($report['metrics']));
        $this->assertSame(['customerId', 'name', 'email', 'messages'], array_keys($report['tables']['customers'][0]));
        $this->assertSame('casey@customer.example.org', $report['tables']['customers'][0]['email']);
        $this->assertSame([(string) $this->sales->id, (string) $this->support->id], array_column($report['tables']['mailboxes'], 'mailboxId'));
        $this->assertSame([3, 1], [array_sum($report['chart']['current']), array_sum($report['chart']['previous'])]);
        $this->assertSame(['new_conv', 'messages'], array_column($report['chart']['types'], 0));
        $this->assertSame(['Sales', 'Support'], array_column($report['choices']['mailboxes'], 1));
        $this->assertSame([], $report['choices']['users'], 'No user filter here.');

        $page = $this->actingAs($this->admin)->get(route('reports.conversations', ['period' => 'last_7']))->assertOk()
            ->assertSee('Conversations Report')->assertSee('data-app-routes="app"', false)
            ->assertSee(route('reports.productivity', ['period' => 'last_7']), false);
        $this->assertSame('last_7', $this->pageReport($page)['filter']['period']);
        // Both reports open in place of each other (js/app/reports.js).
        $urls = \App\Misc\BrowserApp::config($this->admin)['urls'];
        $this->assertSame([route('reports.conversations'), route('reports.productivity')], [$urls['report_conversations'], $urls['report_productivity']]);

        // Users need the permission, and see their mailboxes.
        $this->actingAs($this->agent)->get(route('reports.conversations'))->assertForbidden();
        $this->assertSame('forbidden', $this->failure('Report/run', ['name' => 'conversations'], $this->agent));
        // The account menu's (js/app/sidebar.js).
        $menu = fn () => array_column($this->accountData($this->actingAs($this->agent->fresh())->get('/?dashboard=1'))['app'], 'url');
        $this->assertNotContains(route('reports.conversations'), $menu());
        $this->agent->permissions = [User::PERM_ACCESS_REPORTS => true];
        $this->agent->save();
        $this->assertContains(route('reports.conversations'), $menu());
        $report = $this->pageReport($this->actingAs($this->agent->fresh())->get(route('reports.conversations', ['period' => 'last_7', 'mailbox' => $this->sales->id]))->assertOk());
        $this->assertNull($report['filter']['mailboxId'], 'Not a mailbox they can view.');
        $this->assertSame([], $report['choices']['mailboxes'], 'One mailbox: nothing to choose.');
        $data = (new ConversationsReport($this->agent->fresh(), ['period' => 'last_7', 'mailbox' => $this->sales->id]))->data();
        $this->assertSame(2, $data['metrics']['new']['value'], 'Not a mailbox they can view: their own.');
        $this->assertSame([], $data['table_mailboxes']);
    }

    public function testTypeFilterSeparatesEmailFromChannels()
    {
        $yesterday = Carbon::now('UTC')->subDays(1)->setTime(10, 0);
        $this->conversation($this->support, $yesterday);
        $telegram = $this->conversation($this->support, $yesterday->copy()->addHour(), 'sam@customer.example.org');
        $telegram->channel = \App\Telegram\Telegram::CHANNEL;
        $telegram->save();

        $this->assertArrayHasKey('channel-'.\App\Telegram\Telegram::CHANNEL, Report::types());
        $new = fn ($type) => (new ConversationsReport($this->admin, ['period' => 'last_7', 'type' => $type]))->data()['metrics']['new']['value'];
        $this->assertSame(2, $new(''));
        $this->assertSame(1, $new((string) Conversation::TYPE_EMAIL));
        $this->assertSame(1, $new('channel-'.\App\Telegram\Telegram::CHANNEL));
    }

    public function testReportFiguresLoadAfterThePage()
    {
        $this->conversation($this->sales, Carbon::now('UTC')->subDays(1)->setTime(10, 0));

        // The page has the filter as applied and what each can be, not the figures.
        $page = $this->actingAs($this->admin)->get(route('reports.conversations', ['period' => 'custom', 'from' => '2026-02-10', 'to' => '2026-02-01', 'chart' => 'messages']))->assertOk();
        $report = $this->pageReport($page);
        $this->assertSame(['period' => 'custom', 'from' => '2026-02-01', 'to' => '2026-02-10', 'mailboxId' => null, 'type' => null, 'userId' => null], $report['filter'], 'Dates in order.');
        $this->assertArrayNotHasKey('metrics', $report);
        $this->assertSame('last_30', $report['choices']['periods'][3][0]);
        $this->assertContains([(string) Conversation::TYPE_EMAIL, 'Email'], $report['choices']['types']);
        $this->assertStringContainsString('"chart":{"type":"messages"}', $page->getContent());

        // The figures follow, for the chart asked for.
        $report = $this->result('Report/run', ['name' => 'conversations', 'filter' => ['period' => 'last_7'], 'chart' => ['type' => 'messages', 'groupBy' => 'd']], $this->admin);
        $this->assertSame(['type' => 'messages', 'groupBy' => 'd', 'groupBys' => ['d']], array_intersect_key($report['chart'], array_flip(['type', 'groupBy', 'groupBys'])));
        $this->assertSame(7, count($report['chart']['labels']));

        $this->assertSame('invalidArguments', $this->failure('Report/run', ['name' => 'satisfaction'], $this->admin));
        $this->assertSame('invalidArguments', $this->failure('Report/run', ['name' => 'conversations', 'filter' => ['mailbox' => 1]], $this->admin));
        $this->assertSame('invalidArguments', $this->failure('Report/run', ['name' => 'conversations', 'filter' => ['period' => ['last_7']]], $this->admin));
    }

    public function testProductivityReport()
    {
        $colleague = $this->createUser(['first_name' => 'Casey', 'last_name' => 'Colleague']);
        $this->support->users()->attach($colleague->id);
        $day = Carbon::now('UTC')->subDays(3)->setTime(9, 0);
        $quick = $this->conversation($this->support, $day);
        $this->thread($quick, $day->copy()->addMinutes(10), $this->agent);
        $this->close($quick, $day->copy()->addMinutes(10), $this->agent);
        $slow = $this->conversation($this->support, $day->copy()->addHour(), 'sam@customer.example.org');
        $this->thread($slow, $day->copy()->addHours(4), $colleague);
        $this->thread($slow, $day->copy()->addHours(5));
        $this->thread($slow, $day->copy()->addHours(6), $this->agent);
        $this->close($slow, $day->copy()->addDays(2), $colleague);
        Replies::update([$quick->id, $slow->id]);

        $data = (new ProductivityReport($this->admin, ['period' => 'last_7']))->data();
        $this->assertSame(3, $data['metrics']['replies']['value']);
        $this->assertSame(2, $data['metrics']['customers_helped']['value']);
        $this->assertSame(2, $data['metrics']['closed']['value']);
        $this->assertSame(1, $data['metrics']['rfr']['value']);
        $this->assertSame(2, $data['table_first_response_time']['count']);
        $this->assertSame((600 + 3 * 3600) / 2, $data['table_first_response_time']['median']);
        $this->assertSame(3, $data['table_response_time']['count']);
        $this->assertSame(['< 15 min', '1-2 days'], array_column($data['table_resolution_time']['rows'], 'title'));
        $this->assertSame(1.5, $data['table_replies_to_resolve']['average']);
        $this->assertSame(['Robin Reply', 'Casey Colleague'], array_column($data['table_users'], 'name'));
        $this->assertSame([2, 1], array_column($data['table_users'], 'replies'));
        $this->assertSame([600, 10800], array_column($data['table_users'], 'first_response_time'));

        // One user.
        $data = (new ProductivityReport($this->admin, ['period' => 'last_7', 'user' => $colleague->id]))->data();
        $this->assertSame(1, $data['metrics']['replies']['value']);
        $this->assertSame(1, $data['metrics']['closed']['value']);
        $this->assertSame(0, $data['metrics']['rfr']['value']);

        $report = $this->result('Report/run', ['name' => 'productivity', 'filter' => ['period' => 'last_7'], 'chart' => ['type' => 'closed']], $this->admin);
        $this->assertSame('closed', $report['chart']['type']);
        $this->assertSame(['firstResponseTime', 'responseTime', 'resolutionTime', 'repliesToResolve', 'users'], array_keys($report['tables']));
        $this->assertSame((600 + 3 * 3600) / 2, $report['tables']['firstResponseTime']['median']);
        $this->assertSame(1.5, $report['tables']['repliesToResolve']['average']);
        $this->assertSame([(string) $this->agent->id, (string) $colleague->id], array_column($report['tables']['users'], 'userId'));
        $this->assertSame([600, 10800], array_column($report['tables']['users'], 'firstResponseTime'));
        $this->assertContains([(string) $colleague->id, 'Casey Colleague'], $report['choices']['users']);
        $report = $this->result('Report/run', ['name' => 'productivity', 'filter' => ['period' => 'last_7', 'userId' => (string) $colleague->id]], $this->admin);
        $this->assertSame((string) $colleague->id, $report['filter']['userId']);
        $this->assertSame(1, $report['metrics']['replies']['value']);
        $this->actingAs($this->admin)->get(route('reports.productivity', ['period' => 'last_7']))->assertOk()->assertSee('Productivity Report');
    }

    public function testPeriodsAndChart()
    {
        $today = CarbonImmutable::create(2026, 3, 18, 0, 0, 0, 'UTC');
        $this->assertSame(['2026-02-01', '2026-02-28'], array_map(fn ($day) => $day->format('Y-m-d'), Report::periodDates('last_month', $today)));
        $this->assertSame(['2026-03-12', '2026-03-18'], array_map(fn ($day) => $day->format('Y-m-d'), Report::periodDates('last_7', $today)));

        // In the viewer's timezone; the previous period just before, as long.
        $viewer = $this->createAdmin(['timezone' => 'Europe/Amsterdam']);
        $report = new ConversationsReport($viewer, ['period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-01-28']);
        $this->assertSame(['2025-12-31 23:00:00', '2026-01-28 22:59:59'], $report->range());
        $this->assertSame(['2025-12-03 23:00:00', '2025-12-31 22:59:59'], $report->range(true));
        $this->assertSame(['d', 'w'], $report->groupBys());

        // Weeks add up their days.
        $chart = $report->chart(['group_by' => 'w'], ['new_conv' => 'New'], [
            '2026-01-01 08:00:00', '2026-01-02 08:00:00', '2026-01-07 22:30:00', '2026-01-28 12:00:00',
        ], ['2025-12-04 12:00:00']);
        $this->assertSame([3, 0, 0, 1], $chart['datasets'][0]['data'], 'Jan 7 23:30 in Amsterdam: the first week.');
        $this->assertSame(4, count($chart['labels']));

        $chart = $report->chart(['group_by' => 'w'], ['new_conv' => 'New'], ['2026-01-07 23:30:00', '2026-01-28 12:00:00'], ['2025-12-04 12:00:00']);
        $this->assertSame([0, 1, 0, 1], $chart['datasets'][0]['data'], 'Jan 8 00:30 in Amsterdam: the second week.');
        $this->assertSame([1, 0, 0, 0], $chart['datasets'][1]['data']);

        $this->assertSame(null, Report::change(5, 0));
        $this->assertSame(-50, Report::change(5, 10));
    }

    public function testApi()
    {
        $this->conversation($this->support, Carbon::now('UTC')->subDay());

        $response = $this->json('GET', '/api/reports/conversations', [], ['X-FreeScout-API-Key' => ApiKey::globalKey()])->assertOk();
        $response->assertJsonPath('report', 'conversations')->assertJsonPath('metrics.new.value', 1)
            ->assertJsonPath('filters.to', date('Y-m-d'))->assertJsonStructure(['chart' => ['labels', 'datasets'], 'table_customers', 'table_mailboxes']);
        $this->json('GET', '/api/reports/productivity?filters[from]=2020-01-01&filters[to]=2020-01-31', [], ['X-FreeScout-API-Key' => ApiKey::globalKey()])
            ->assertOk()->assertJsonPath('metrics.replies.value', 0)->assertJsonPath('filters.from', '2020-01-01');
        $this->json('GET', '/api/reports/satisfaction', [], ['X-FreeScout-API-Key' => ApiKey::globalKey()])->assertStatus(400);
    }

    public function testEveryPeriod()
    {
        $today = CarbonImmutable::create(2026, 3, 18, 0, 0, 0, 'UTC');
        $dates = fn ($period) => array_map(fn ($day) => $day->format('Y-m-d'), Report::periodDates($period, $today));

        $this->assertSame(['2026-03-18', '2026-03-18'], $dates('today'));
        $this->assertSame(['2026-03-17', '2026-03-17'], $dates('yesterday'));
        $this->assertSame(['2026-03-01', '2026-03-18'], $dates('this_month'));
        $this->assertSame(['2026-01-01', '2026-03-18'], $dates('this_year'));
        $this->assertSame(['2025-01-01', '2025-12-31'], $dates('last_year'));
        $this->assertSame(['2026-02-17', '2026-03-18'], $dates('anything else'));

        // Custom: the other way round is put right; a date that isn't one, the default.
        $report = new ConversationsReport($this->admin, ['period' => 'custom', 'from' => '2026-02-10', 'to' => '2026-01-01']);
        $this->assertSame(['2026-01-01', '2026-02-10'], [$report->filters['from'], $report->filters['to']]);
        $this->assertNull(Report::parseDate('2026-1-1', 'UTC'));
        $this->assertNull(Report::parseDate('yesterday', 'UTC'));
    }

    /**
     * A long period is charted by month too; the chart can show messages instead of new
     * conversations; without conversations there's no busiest day.
     */
    public function testMonthsMessagesAndAQuietPeriod()
    {
        $report = new ConversationsReport($this->admin, ['period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-03-31']);
        $this->assertSame(['d', 'w', 'm'], $report->groupBys());
        $chart = $report->chart(['group_by' => 'm'], ['new_conv' => 'New'], ['2026-01-05 10:00:00', '2026-01-20 10:00:00', '2026-03-31 10:00:00'], []);
        $this->assertSame([2, 0, 1], $chart['datasets'][0]['data']);
        $this->assertSame(['Jan 2026', 'Feb 2026', 'Mar 2026'], $chart['labels']);

        $data = (new ConversationsReport($this->admin, ['period' => 'last_7']))->data(['type' => 'messages']);
        $this->assertSame('messages', $data['chart']['type']);
        $this->assertNull($data['metrics']['busy_day']['value']);
    }

    /**
     * Per mailbox: how long closed conversations took (the median).
     */
    public function testResolutionTimePerMailbox()
    {
        $start = Carbon::now('UTC')->subDays(2)->setTime(9, 0);
        $quick = $this->conversation($this->support, $start);
        $slow = $this->conversation($this->support, $start);
        $this->close($quick, $start->copy()->addHours(2), $this->admin);
        $this->close($slow, $start->copy()->addHours(4), $this->admin);
        $other = $this->conversation($this->sales, $start, 'sam@customer.example.org');
        $this->close($other, $start->copy()->addHour(), $this->admin);

        $table = collect((new ConversationsReport($this->admin, ['period' => 'last_7']))->data()['table_mailboxes'])->keyBy('name');

        $this->assertSame(3 * 3600, $table['Support']['resolution_time']);
        $this->assertSame(3600, $table['Sales']['resolution_time']);
        $this->assertSame(2, $table['Support']['closed']);
    }

    /**
     * Replies by the Workflow user aren't the team's: not counted.
     */
    public function testWorkflowRepliesAreNotCounted()
    {
        $start = Carbon::now('UTC')->subDays(2)->setTime(9, 0);
        $conversation = $this->conversation($this->support, $start);
        // Not one an earlier test made (rolled back).
        (new \ReflectionProperty(\App\Workflows\Runner::class, 'robot'))->setValue(null, null);
        $robot = \App\Workflows\Runner::robot();
        $this->thread($conversation, $start->copy()->addMinutes(5), $robot);
        $reply = $this->thread($conversation, $start->copy()->addHour(), $this->agent);

        Replies::update([$conversation->id]);
        Replies::update([]);

        $rows = \DB::table(Replies::TABLE)->where('conversation_id', $conversation->id)->get();
        $this->assertSame([$reply->id], $rows->pluck('thread_id')->map('intval')->all());
        $this->assertSame(3600, (int) $rows[0]->response_time);
    }
    /**
     * What a report's page draws at once (App\Misc\BrowserApp::reportData()): Report/run's answer
     * without figures.
     */
    protected function pageReport($response)
    {
        $this->assertTrue(
            (bool) preg_match('#<script type="application/json" class="app-report-data">(.*?)</script>#s', $response->getContent(), $match),
            'The page has a report.'
        );
        [$name, $result] = json_decode($match[1], true)['methodResponses'][0];
        $this->assertSame('Report/run', $name, json_encode($result));

        return $result;
    }
}
