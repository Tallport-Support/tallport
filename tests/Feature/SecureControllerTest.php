<?php

namespace Tests\Feature;

use App\ActivityLog;
use App\Conversation;
use App\SendLog;
use Tests\FeatureTestCase;

/**
 * SecureController: the Logs pages (activity logs with who did it and their
 * details, outgoing emails of one message) and uploads without a file.
 */
class SecureControllerTest extends FeatureTestCase
{
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['first_name' => 'Ada', 'last_name' => 'Admin']);
    }

    public function testActivityLogShowsWhoAndDetails()
    {
        $customer = $this->createCustomer('casey@customer.example.org', ['first_name' => 'Casey', 'last_name' => 'Buyer']);
        activity()->causedBy($this->admin)->withProperties(['ip' => '192.0.2.10'])
            ->useLog(ActivityLog::NAME_USER)->log(ActivityLog::DESCRIPTION_USER_LOGIN);
        activity()->causedBy($customer)->withProperties(['ip' => '192.0.2.20', 'context' => ['attempts' => 3]])
            ->useLog(ActivityLog::NAME_USER)->log('Custom event');

        $response = $this->actingAs($this->admin)->get('/app-logs/'.ActivityLog::NAME_USER);

        $this->logPage($response)
            ->assertSee('Logged in')
            ->assertSee('Custom event')
            ->assertSee('Ada Admin')
            ->assertSee('Casey Buyer')
            ->assertSee('192.0.2.10')
            ->assertSee('192.0.2.20');
        // Columns that have something on the page; the customer's entry with its properties.
        $log = $this->logAnswer($response);
        $this->assertSame(['date', 'customer', 'event', 'ip', 'context', 'user'], array_column($log['columns'], 'id'));
        $this->assertSame('event', $log['long']);
        $this->assertSame('{"attempts":3}', $log['entries'][0]['cells']['context']);
        $this->assertSame([['text' => 'Casey Buyer', 'url' => $customer->url(), 'title' => null]], $log['entries'][0]['cells']['customer']);
        $this->assertTrue($log['clearable']);
    }

    public function testOutgoingEmailsOfOneMessage()
    {
        $mailbox = $this->createMailbox([$this->admin]);
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => 'First']));
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'sam@customer.example.org', 'to' => $mailbox->email, 'subject' => 'Second']));
        $first = Conversation::where('subject', 'First')->first();
        $second = Conversation::where('subject', 'Second')->first();
        SendLog::log($first->threads()->first()->id, 'm1@example.org', 'first-recipient@example.org', SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER, SendLog::STATUS_ACCEPTED);
        SendLog::log($second->threads()->first()->id, 'm2@example.org', 'second-recipient@example.org', SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER, SendLog::STATUS_ACCEPTED);

        $all = $this->logPage($this->actingAs($this->admin)->get('/app-logs/out_emails'));
        $all->assertSee('first-recipient@example.org')->assertSee('second-recipient@example.org');
        $all->assertSee('"text":"#'.$first->number.'"', false);

        $this->logPage($this->actingAs($this->admin)->get('/app-logs/out_emails?thread_id='.$first->threads()->first()->id))
            ->assertSee('first-recipient@example.org')
            ->assertDontSee('second-recipient@example.org');
    }

    public function testOutgoingEmailsAreTheDefaultLog()
    {
        SendLog::log(null, 'm1@example.org', 'recipient@example.org', SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER, SendLog::STATUS_ACCEPTED);
        activity()->causedBy($this->admin)->useLog(ActivityLog::NAME_USER)->log(ActivityLog::DESCRIPTION_USER_LOGIN);

        $this->logPage($this->actingAs($this->admin)->get('/app-logs'))
            ->assertSee('recipient@example.org')
            ->assertDontSee('Logged in');

        // Outgoing emails can't be cleared.
        $this->assertFalse($this->logAnswer($this->get('/app-logs'))['clearable']);
        $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/clear', ['name' => ActivityLog::NAME_OUT_EMAILS]));
        // Administrators' only; filters it knows.
        $this->assertSame(['error' => 'forbidden'], $this->logApi($this->createUser(), 'Log/query', ['name' => ActivityLog::NAME_OUT_EMAILS]));
        $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/query', ['name' => ActivityLog::NAME_OUT_EMAILS, 'filter' => ['color' => 'red']]));
        $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/query', ['name' => '../etc']));
        $this->assertSame(1, SendLog::count());
        $this->assertSame(1, ActivityLog::where('log_name', ActivityLog::NAME_USER)->count());
    }

    /**
     * Log/get: the logs in Manage › Logs, in its order, each with its title and entries on a page;
     * administrators' only. A log's page brings them, drawn in the browser (js/app/logs.js).
     */
    public function testTheLogs()
    {
        activity()->causedBy($this->admin)->useLog(ActivityLog::NAME_USER)->log(ActivityLog::DESCRIPTION_USER_LOGIN);

        $logs = $this->logApi($this->admin, 'Log/get', []);
        $this->assertSame(['out_emails', 'out_telegram', 'out_nostr', 'out_matrix', 'users', 'app', 'ai'], array_column($logs['list'], 'id'));
        $this->assertSame(['id' => 'users', 'title' => 'Users', 'limit' => 20], $logs['list'][4]);
        $this->assertSame(['id' => 'app', 'title' => 'App Logs', 'limit' => 50], $logs['list'][5]);
        $some = $this->logApi($this->admin, 'Log/get', ['ids' => ['users', 'nothing']]);
        $this->assertSame([['users'], ['nothing']], [array_column($some['list'], 'id'), $some['notFound']]);
        $this->assertSame(['error' => 'forbidden'], $this->logApi($this->createUser(), 'Log/get', []));

        $response = $this->actingAs($this->admin)->get('/app-logs/users')->assertOk()->assertSee('<title>Logs - Users', false)->assertSee('data-app-routes', false);
        $this->assertSame('users', $this->logAnswer($response)['name']);
    }

    public function testClearALog()
    {
        activity()->causedBy($this->admin)->useLog(ActivityLog::NAME_USER)->log(ActivityLog::DESCRIPTION_USER_LOGIN);
        activity()->useLog(ActivityLog::NAME_SYSTEM)->log(ActivityLog::DESCRIPTION_SYSTEM_ERROR);

        $this->assertSame(['error' => 'forbidden'], $this->logApi($this->createUser(), 'Log/clear', ['name' => ActivityLog::NAME_USER]));
        $this->assertSame('Log successfully cleared', $this->logApi($this->admin, 'Log/clear', ['name' => ActivityLog::NAME_USER])['message']);

        $this->assertSame(0, ActivityLog::where('log_name', ActivityLog::NAME_USER)->count());
        $this->assertSame(1, ActivityLog::where('log_name', ActivityLog::NAME_SYSTEM)->count());
    }

    public function testUploadWithoutAFile()
    {
        $this->assertSame(['error' => 'blobNotFound'], $this->mailboxApi($this->admin, 'EditorImage/upload', ['blobId' => 'Bnothing', 'name' => 'photo.png']));
        $this->assertSame(['error' => 'invalidArguments'], $this->mailboxApi($this->admin, 'EditorImage/upload', ['name' => 'photo.png']));
    }
}
