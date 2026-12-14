<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use Tests\FeatureTestCase;

/**
 * Pages and endpoints not covered elsewhere: settings pages that only
 * render, the web installer (must be closed once installed), the realtime
 * (polycast) endpoints, logs, and the translation manager's access check.
 */
class PagesAndEndpointsTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    public function testPagesRender()
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Listed']));
        $customer_id = Conversation::where('mailbox_id', $this->mailbox->id)->value('customer_id');
        $closed = Folder::where('mailbox_id', $this->mailbox->id)->where('type', Folder::TYPE_UNASSIGNED)->first();

        $pages = [
            '/mailboxes',
            '/mailbox/'.$this->mailbox->id.'/'.$closed->id,
            '/mailbox/'.$this->mailbox->id.'/settings/auto-reply',
            '/mailbox/'.$this->mailbox->id.'/settings/greeting',
            '/users/wizard',
            '/notifications',
            '/profile',
            '/profile/password',
            '/preferences',
            '/system/status',
            '/app-logs/out_emails',
            '/customers/'.$customer_id.'/merge',
            '/app-logs/app',
        ];
        foreach ($pages as $page) {
            $this->actingAs($this->admin)->get($page)->assertStatus(200);
        }
        $this->actingAs($this->admin)->get('/mailbox/'.$this->mailbox->id.'/'.$closed->id)->assertSee('Listed');
        // Status and Modules: each a level beside the settings sidebar.
        $this->actingAs($this->admin)->get('/system/status')->assertSee('data-app-routes', false)->assertSee('<title>Status', false);
        $this->actingAs($this->admin)->get('/modules/list')->assertSee('data-app-routes', false)->assertSee('<title>Modules', false);
    }

    /**
     * What modules add inline (the javascript hook) is in a script with the page's nonce; without
     * any, there's no empty one for wire:navigate to run again without its nonce.
     */
    public function testInlineJavascriptOnlyWhenAdded()
    {
        $page = '/mailbox/'.$this->mailbox->id.'/settings/auto-reply';
        $this->assertDoesNotMatchRegularExpression('#<script type="text/javascript"\s+nonce="[^"]+">\s*</script>#', $this->actingAs($this->admin)->get($page)->assertOk()->getContent());

        \Eventy::addAction('javascript', function () {
            echo 'window.moduleReady = true;';
        });
        $html = $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<script type="text/javascript"\s+nonce="[^"]+">\s*window\.moduleReady = true;\s*</script>#', $html);
    }

    /**
     * A page shown with wire:navigate adds no second Content-Security-Policy (the page keeps the
     * one it was loaded with, whose nonce Livewire finds on its style and gives the new scripts).
     */
    public function testNavigatedPagesKeepTheFirstPagesPolicy()
    {
        $page = '/mailbox/'.$this->mailbox->id.'/settings/auto-reply';
        $html = $this->actingAs($this->admin)->get($page)->assertOk()->assertSee('http-equiv="Content-Security-Policy"', false)->getContent();
        $this->assertSame(1, preg_match("#'nonce-([^']+)'#", $html, $policy));
        $this->assertMatchesRegularExpression('#<style nonce="'.$policy[1].'" data-livewire-style>#', $html);

        $this->actingAs($this->admin)->get($page, ['X-Livewire-Navigate' => '1'])->assertOk()
            ->assertDontSee('http-equiv="Content-Security-Policy"', false);
    }

    public function testGuestPages()
    {
        $this->get('/password/reset')->assertStatus(200);
        $this->get('/home')->assertRedirect();
    }

    public function testAgentsCannotOpenAdminPages()
    {
        foreach (['/users/wizard', '/system/tools', '/app-logs/app'] as $page) {
            $this->assertContains($this->actingAs($this->agent)->get($page)->status(), [403, 302], $page);
        }
        $this->actingAs($this->agent)->get('/users/notifications/'.$this->admin->id)->assertStatus(403);
    }

    /**
     * The translation manager was removed: translations ship complete with
     * every release (TranslationsTest).
     */
    public function testTranslationManagerIsGone()
    {
        $this->actingAs($this->admin)->get('/translations')->assertStatus(404);
    }

    public function testClearLog()
    {
        activity()->useLog(\App\ActivityLog::NAME_EMAILS_FETCHING)->log('fetch failed');

        $this->assertTrue($this->logAnswer($this->actingAs($this->admin)->get('/app-logs/fetch_errors'))['clearable']);
        $this->logApi($this->admin, 'Log/clear', ['name' => \App\ActivityLog::NAME_EMAILS_FETCHING]);

        $this->assertSame(0, \DB::table('activity_logs')->where('log_name', \App\ActivityLog::NAME_EMAILS_FETCHING)->count());
    }

    public function testOutgoingEmailsLogInPlainWords()
    {
        $customer = $this->createCustomer('casey@customer.example.org', ['first_name' => 'Casey', 'last_name' => 'Customer']);
        \App\SendLog::log(null, null, 'casey@customer.example.org', \App\SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER, \App\SendLog::STATUS_SEND_ERROR, $customer->id, null, 'Not sent: no job is sending this reply (found by tallport:check-outgoing).');

        // The recipient once, by name with the address as its title; the technical part in Details.
        $log = $this->logAnswer($this->actingAs($this->admin)->get('/app-logs/out_emails'));
        $this->assertSame(['Date', 'Type', 'Recipient', 'Status'], array_column($log['columns'], 'title'));
        $entry = $log['entries'][0];
        $this->assertSame([['text' => 'Casey Customer', 'url' => $customer->url(), 'title' => 'casey@customer.example.org']], $entry['cells']['recipient']);
        $this->assertSame('Not sent: the reply was never queued.', $entry['cells']['status']);
        $this->assertSame('status', $log['long']);
        $this->assertContains('Technical Details', array_column($entry['details'], 0));
    }

    public function testLogPagesArePaginated()
    {
        for ($i = 0; $i < 21; $i++) {
            activity()->useLog(\App\ActivityLog::NAME_EMAILS_FETCHING)->log('fetch failed '.$i);
        }

        $first = $this->logAnswer($this->actingAs($this->admin)->get('/app-logs/fetch_errors'));
        $this->assertSame([0, 20, 21, 20], [$first['position'], $first['limit'], $first['total'], count($first['entries'])]);
        $second = $this->logAnswer($this->get('/app-logs/fetch_errors?page=2'));
        $this->assertSame([20, 1, 'fetch failed 0'], [$second['position'], count($second['entries']), $second['entries'][0]['cells']['event']]);
        $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/query', ['name' => 'fetch_errors', 'position' => -1]));
    }

    // Web installer.

    public function testInstallerIsClosedOnceInstalled()
    {
        $marker = storage_path('.installed');
        $created = false;
        if (!file_exists($marker)) {
            file_put_contents($marker, 'installed for tests');
            $created = true;
        }
        $env_before = file_exists(base_path('.env')) ? md5_file(base_path('.env')) : null;

        try {
            foreach (['install', 'install/requirements', 'install/permissions', 'install/environment', 'install/environment/wizard', 'install/environment/classic', 'install/database', 'install/final'] as $page) {
                $this->get('/'.$page)->assertRedirect(route('dashboard'));
            }
            \Session::start();
            foreach (['install/environment/saveWizard', 'install/environment/saveClassic'] as $action) {
                $this->post('/'.$action, ['_token' => csrf_token(), 'envConfig' => "APP_KEY=hijacked\n"])->assertRedirect(route('dashboard'));
            }
        } finally {
            if ($created) {
                unlink($marker);
            }
        }

        $this->assertSame($env_before, file_exists(base_path('.env')) ? md5_file(base_path('.env')) : null, '.env must not change.');
    }

    // Realtime.

    public function testPolycastConnectNeedsLogin()
    {
        \Session::start();
        $this->post('/polycast/connect', ['_token' => csrf_token()])->assertStatus(403);

        $response = $this->actingAs($this->agent)->post('/polycast/connect', ['_token' => csrf_token()]);
        $response->assertStatus(200);
        $this->assertSame('success', $response->json()['status']);
    }

    public function testPolycastReceiveOnlyOwnPrivateChannel()
    {
        \Session::start();
        $receive = function ($channels) {
            return $this->actingAs($this->agent)->post('/polycast/receive', [
                '_token'   => csrf_token(),
                'channels' => $channels,
                'time'     => now()->subMinute()->toDateTimeString(),
            ]);
        };

        $receive([])->assertStatus(403);
        $receive(['private-App.User.'.$this->agent->id => ['App\\Events\\RealtimeBroadcastNotificationCreated']])->assertStatus(200);
        $receive(['private-App.User.'.$this->admin->id => ['App\\Events\\RealtimeBroadcastNotificationCreated']])->assertStatus(403);
    }
}
