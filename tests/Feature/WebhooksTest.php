<?php

namespace Tests\Feature;

use App\Api\ApiKey;
use App\Api\Webhook;
use App\Api\WebhookLog;
use App\Conversation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\FeatureTestCase;

/**
 * Webhooks: events as the API's JSON, signed, tried again when they fail;
 * Settings » API & Webhooks; webhooks through the API; Workflows.
 */
class WebhooksTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;
    protected $mailbox;
    protected $env_dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent, $this->admin], ['name' => 'Support']);

        // Settings write to the environment file: a temporary one.
        $this->env_dir = sys_get_temp_dir().'/tallport-env-'.uniqid();
        mkdir($this->env_dir);
        file_put_contents($this->env_dir.'/.env.testing', "APP_TIMEZONE=UTC\n");
        $this->app->useEnvironmentPath($this->env_dir);
    }

    protected function tearDown(): void
    {
        try {
            @unlink($this->env_dir.'/.env.testing');
            @rmdir($this->env_dir);
        } finally {
            parent::tearDown();
        }
    }

    protected function webhook($events, $mailboxes = null)
    {
        $webhook = new Webhook();
        $webhook->url = 'https://hooks.example.org/in';
        $webhook->events = $events;
        $webhook->mailboxes = $mailboxes;
        $webhook->save();

        return $webhook;
    }

    protected function conversation()
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey Customer <casey@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Question',
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    /**
     * Events sent: [event => payload].
     */
    protected function sent()
    {
        return Http::recorded()->mapWithKeys(function ($pair) {
            return [$pair[0]->header('X-FreeScout-Event')[0] => json_decode($pair[0]->body(), true)];
        })->all();
    }

    public function testEventsAreSentSigned()
    {
        Http::fake(['hooks.example.org/*' => Http::response('ok')]);
        $this->webhook(['convo.created', 'customer.created', 'convo.status', 'convo.assigned', 'convo.note.created', 'convo.deleted_forever']);

        $conversation = $this->conversation();
        $conversation->changeUser($this->agent->id, $this->admin);
        $conversation->changeStatus(Conversation::STATUS_CLOSED, $this->admin);

        $sent = $this->sent();
        $this->assertEqualsCanonicalizing(['customer.created', 'convo.created', 'convo.assigned', 'convo.status'], array_keys($sent));
        $this->assertSame('Question', $sent['convo.created']['subject']);
        $this->assertSame('customer', $sent['convo.created']['_embedded']['threads'][0]['type']);
        $this->assertSame('active', $sent['convo.created']['status'], 'As it was at the event.');
        $this->assertSame('closed', $sent['convo.status']['status']);
        $this->assertContains('casey@customer.example.org', Http::recorded()->map(function ($pair) {
            return json_decode($pair[0]->body(), true)['_embedded']['emails'][0]['value'] ?? null;
        })->all());

        Http::assertSent(function (Request $request) {
            return $request->method() == 'POST'
                && $request->header('Content-Type')[0] == 'application/json'
                && $request->header('X-FreeScout-Signature')[0] === base64_encode(hash_hmac('sha1', $request->body(), md5(config('app.key').'webhook_key'), true))
                && $request->header('X-Tallport-Signature')[0] === $request->header('X-FreeScout-Signature')[0]
                && $request->header('X-Tallport-Event')[0] === $request->header('X-FreeScout-Event')[0];
        });
        $this->assertSame('', (string) Webhook::first()->last_run_error);

        $id = $conversation->id;
        $conversation->deleteForever();
        $this->assertSame($id, $this->sent()['convo.deleted_forever']['id'], 'Sent while the conversation still existed.');
    }

    public function testMailboxesAndEvents()
    {
        Http::fake();
        $other = $this->createMailbox([], ['name' => 'Other']);
        $this->webhook(['convo.created'], [$other->id]);

        $this->conversation();

        Http::assertNothingSent();
    }

    public function testFailedDeliveriesAreTriedAgain()
    {
        Http::fake(['hooks.example.org/*' => Http::sequence()->push('no', 500)->push('no', 503)->push('ok', 200)->whenEmpty(Http::response('down', 500))]);
        $webhook = $this->webhook(['customer.created']);

        \App\Customer::createWithoutEmail(['first_name' => 'Robin']);

        // Sync queue: the retries (2, 4 minutes later) run at once.
        $log = WebhookLog::first();
        $this->assertSame('customer.created', $log->event);
        $this->assertSame(2, $log->attempts, 'Two failures, then delivered.');
        $this->assertTrue($log->finished);
        $this->assertSame(200, $log->status_code);
        $this->assertSame('', (string) $webhook->fresh()->last_run_error);

        // Then the receiver is down.
        \App\Customer::createWithoutEmail(['first_name' => 'Sam']);
        $log = WebhookLog::orderBy('id', 'desc')->first();
        $this->assertSame(Webhook::MAX_ATTEMPTS, $log->attempts);
        $this->assertTrue($log->finished);
        $this->assertSame('Response status code: 500', $webhook->fresh()->last_run_error);

        // Kept for 3 days.
        $log->updated_at = now()->subDays(4);
        $log->save();
        $this->artisan('model:prune', ['--model' => [WebhookLog::class]]);
        $this->assertSame(1, WebhookLog::count());
    }

    public function testWebhooksThroughTheApi()
    {
        $key = ['X-FreeScout-API-Key' => ApiKey::globalKey()];

        $response = $this->json('POST', '/api/webhooks', ['url' => 'https://hooks.example.org/a', 'events' => 'convo.created,nonsense', 'mailboxes' => [$this->mailbox->id]], $key)->assertStatus(201);
        $response->assertJsonPath('events', ['convo.created'])->assertJsonPath('mailboxes', [$this->mailbox->id]);
        $id = $response->headers->get('Resource-ID');
        $this->json('POST', '/api/webhooks', ['url' => 'not a url', 'events' => ['convo.created']], $key)->assertStatus(400);
        $this->json('GET', '/api/webhooks', [], $key)->assertJsonPath('_embedded.webhooks.0.url', 'https://hooks.example.org/a');

        $user_key = ApiKey::generate($this->agent, 'Agent', ApiKey::ABILITY_WRITE)[1];
        $this->json('GET', '/api/webhooks', [], ['X-FreeScout-API-Key' => $user_key])->assertStatus(403);

        $this->json('DELETE', '/api/webhooks/'.$id, [], $key)->assertStatus(204);
        $this->assertSame(0, Webhook::count());
    }

    /**
     * Settings › API & Webhooks (ApiSettings, js/app/apisettings.js): the global key and another made
     * on request (an option, not .env), CORS hosts, users' keys to revoke; webhooks as rows, each a
     * level of its own (Webhook objects).
     */
    public function testSettings()
    {
        $key = ApiKey::generate($this->agent, 'Script', ApiKey::ABILITY_READ)[0];

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('settings', ['section' => 'api'])), 'app-settings-data');
        $settings = $data['settings'];
        $this->assertSame([ApiKey::globalKey(), Webhook::secret(), '', []], [$settings['apiKey'], $settings['webhookSecret'], $settings['corsHosts'], $settings['locked']]);
        $this->assertSame([[
            'id' => (string) $key->id, 'userName' => $this->agent->getFullName(), 'name' => 'Script', 'tokenPreview' => $key->token_preview,
            'access' => 'read', 'mailboxes' => null, 'lastUsedAt' => null,
        ]], $settings['userKeys']);
        $this->assertSame([], $data['webhooks']['list']);
        // Add Webhook opens a level of its own, beside API & Webhooks (drawn in the browser), with the events to choose.
        $level = $this->get(route('settings.api.webhook', ['id' => 'new']))->assertOk()
            ->assertSeeInOrder(['<title>Settings - API &amp; Webhooks', 'data-app-routes', 'app-settings-data', 'app-webhook-data'], false);
        $new = $this->mailboxesPage($level, 'app-webhook-data');
        $this->assertSame([], $new['webhook']['list']);
        $this->assertContains('convo.customer.reply.created', $new['webhook']['choices']['events']);
        $this->assertSame([['id' => (string) $this->mailbox->id, 'name' => $this->mailbox->name]], $new['webhook']['choices']['mailboxes']);

        $this->assertNull($this->apiSettings('set', ['update' => ['singleton' => ['corsHosts' => ' https://app.example.org ']]])['notUpdated']);
        \Option::$cache = [];
        $this->assertSame('https://app.example.org', \Option::get('api.cors_hosts'));
        $this->assertSame(['https://app.example.org'], config('cors.allowed_origins'));
        $this->assertSame(['corsHosts'], $this->apiSettings('set', ['update' => ['singleton' => ['corsHosts' => str_repeat('a', 1001)]]])['notUpdated']['singleton']['properties']);

        // Another global key; the old one stops working.
        $old = ApiKey::globalKey();
        $this->assertNotSame($old, $this->apiSettings('newKey')['apiKey']);
        \Option::$cache = [];
        $this->assertSame(10, strlen(\Option::get('api.key_salt')));
        $this->assertNotSame($old, ApiKey::globalKey());
        $this->assertSame("APP_TIMEZONE=UTC\n", file_get_contents($this->env_dir.'/.env.testing'), '.env is left alone.');
        $this->json('GET', '/api/webhooks', [], ['X-Tallport-API-Key' => $old])->assertStatus(401);
        $this->json('GET', '/api/webhooks', [], ['X-Tallport-API-Key' => ApiKey::globalKey()])->assertOk();

        $created = $this->webhookCall('set', ['create' => ['w' => ['url' => 'https://hooks.example.org/b', 'events' => ['convo.created'], 'mailboxIds' => [(string) $this->mailbox->id]]]]);
        $webhook = Webhook::first();
        $this->assertSame(['id' => (string) $webhook->id], $created['created']['w']);
        $this->assertSame([$this->mailbox->id], $webhook->mailboxes);
        // Its row on API & Webhooks, open beside it.
        $level = $this->get(route('settings.api.webhook', ['id' => $webhook->id]))->assertOk();
        $this->assertSame([['id' => (string) $webhook->id, 'url' => 'https://hooks.example.org/b', 'events' => ['convo.created']]], $this->mailboxesPage($level, 'app-settings-data')['webhooks']['list']);
        $this->assertSame([(string) $webhook->id], array_column($this->mailboxesPage($level, 'app-webhook-data')['webhook']['list'], 'id'));

        $this->assertNull($this->webhookCall('set', ['update' => [(string) $webhook->id => ['url' => 'https://hooks.example.org/c', 'events' => ['convo.status'], 'mailboxIds' => null]]])['notUpdated']);
        $refused = $this->webhookCall('set', ['update' => [(string) $webhook->id => ['url' => 'not a url']]])['notUpdated'][(string) $webhook->id];
        $this->assertSame(['url'], $refused['properties']);
        $this->assertSame(['url' => 'https://hooks.example.org/c', 'events' => ['convo.status'], 'mailboxes' => null], $webhook->fresh()->only('url', 'events', 'mailboxes'));
        $refused = $this->webhookCall('set', ['create' => ['x' => ['url' => 'https://hooks.example.org/d', 'events' => ['nonsense']]]])['notCreated']['x'];
        $this->assertSame(['events'], $refused['properties']);
        $this->assertSame(['url', 'events'], $this->webhookCall('set', ['create' => ['x' => []]])['notCreated']['x']['properties'], 'A new one has both.');

        $this->assertSame(['revoked' => true], $this->apiSettings('revokeKey', ['id' => (string) $key->id]));
        $this->assertNull(ApiKey::find($key->id));
        $this->assertSame([(string) $webhook->id], $this->webhookCall('set', ['destroy' => [(string) $webhook->id]])['destroyed']);
        $this->assertSame(0, Webhook::count());

        $this->actingAs($this->agent)->get(route('settings', ['section' => 'api']))->assertStatus(403);
        $this->actingAs($this->agent)->get(route('settings.api.webhook', ['id' => 'new']))->assertStatus(403);
        foreach (['ApiSettings/get', 'ApiSettings/newKey', 'Webhook/get', 'Webhook/set'] as $method) {
            $this->assertSame('forbidden', $this->actingAs($this->agent)->postJson(route('jmap.api'), [
                'using' => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT], 'methodCalls' => [[$method, ['accountId' => \App\Jmap\Session::ACCOUNT_ID], 'c']],
            ])->json('methodResponses.0.1.type'), $method);
        }
    }

    protected function apiSettings($method, array $arguments = [])
    {
        return $this->jmapCall('ApiSettings/'.$method, $arguments);
    }

    protected function webhookCall($method, array $arguments = [])
    {
        return $this->jmapCall('Webhook/'.$method, $arguments);
    }

    protected function jmapCall($name, array $arguments)
    {
        [$answer, $result] = $this->actingAs($this->admin)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [[$name, ['accountId' => \App\Jmap\Session::ACCOUNT_ID] + $arguments, 'c']],
        ])->assertOk()->json('methodResponses.0');
        $this->assertNotSame('error', $answer, json_encode($result));

        return $result;
    }

    public function testWorkflowsCanTriggerWebhooks()
    {
        Http::fake();
        $this->webhook(['custom.vip']);
        $conversation = $this->conversation();

        $this->assertSame('Trigger Webhook', \App\Workflows\Actions::item('webhook', $this->mailbox->id)['title']);

        $workflow = new \App\Workflow();
        $workflow->mailbox_id = $this->mailbox->id;
        $workflow->name = 'VIP';
        $workflow->type = \App\Workflow::TYPE_MANUAL;
        $workflow->active = true;
        $workflow->setActions([[['type' => 'webhook', 'value' => 'custom.vip']]]);
        $workflow->save();
        $this->assertContains('custom.vip', \App\Api\Webhook::allEvents());

        \App\Workflows\Runner::runManual($workflow, [$conversation], $this->agent);
        $this->assertSame($conversation->id, $this->sent()['custom.vip']['id']);
    }

    /**
     * A webhook's recent deliveries are listed under it: the status, green when delivered.
     */
    public function testRecentDeliveriesAreListed()
    {
        $webhook = $this->webhook(['convo.created']);
        foreach ([[200, true, 1, ''], [500, false, 3, 'Response status code: 500']] as [$status, $finished, $attempts, $error]) {
            $log = new WebhookLog();
            $log->forceFill(['webhook_id' => $webhook->id, 'event' => 'convo.created', 'status_code' => $status, 'finished' => $finished, 'attempts' => $attempts, 'error' => $error])->save();
        }

        $deliveries = $this->webhookCall('get', ['ids' => [(string) $webhook->id]])['list'][0]['failedDeliveries'];
        $this->assertSame([[500, false, 'Response status code: 500', 3, false], [200, true, '', 1, true]], array_map(fn ($delivery) => [
            $delivery['statusCode'], $delivery['delivered'], $delivery['error'], $delivery['attempts'], $delivery['finished'],
        ], $deliveries));
        $this->assertSame(Webhook::MAX_ATTEMPTS, $this->webhookCall('get', [])['choices']['maxAttempts']);
        $this->assertArrayNotHasKey('failedDeliveries', $this->webhookCall('get', ['properties' => ['id', 'url']])['list'][0], 'Only when asked for.');
        $this->assertSame($webhook->id, WebhookLog::first()->webhook->id);
    }
}
