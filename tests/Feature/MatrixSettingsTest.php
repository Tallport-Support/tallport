<?php

namespace Tests\Feature;

use App\Matrix\Crypto\Account;
use App\Matrix\CryptoRecord;
use App\Matrix\MatrixEvent;
use App\Matrix\MatrixMailbox;
use Illuminate\Support\Facades\Http;
use Tests\FeatureTestCase;

/**
 * A mailbox's Matrix settings (MailboxMatrix/*, drawn by js/app/mailboxchannels.js).
 */
class MatrixSettingsTest extends FeatureTestCase
{
    /**
     * One of MailboxMatrix's methods for the mailbox, as the user: its answer.
     */
    protected function matrix($user, $mailbox, $method, array $arguments = [])
    {
        return $this->mailboxApi($user, 'MailboxMatrix/'.$method, ['mailboxId' => (string) $mailbox->id] + $arguments);
    }

    protected function matrixSettings($user, $mailbox)
    {
        return $this->mailboxApi($user, 'MailboxMatrix/get', ['ids' => [(string) $mailbox->id]])['list'][0] ?? null;
    }

    public function testTransportDiagnosticsDoNotLogRequestSecrets()
    {
        \Log::spy();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: private-password private-token'));
        $answer = $this->matrix($this->createAdmin(), $this->createMailbox(), 'checkHomeserver', ['homeserver' => 'matrix.example.org']);
        $this->assertSame(['homeserver' => null, 'error' => 'Could not reach the Matrix homeserver. Check the connection and try again.'], $answer);
        $entry = \App\ActivityLog::where('log_name', 'matrix')->firstOrFail();
        $this->assertSame('connection', $entry->properties['type']);
        $this->assertStringNotContainsString('private-password', $entry->toJson());
        $this->assertStringNotContainsString('private-token', $entry->toJson());
        \Log::shouldHaveReceived('error')->with('Matrix transport failed.', ['method' => 'GET', 'path' => '/_matrix/client/versions',
            'exception' => \Illuminate\Http\Client\ConnectionException::class, 'curl_error' => 28])->once();
        \Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Matrix settings failed.' && $context['reason'] === 'Matrix request failed.')->once();
    }

    public function testBlockedDnsAddressIsExplainedAndAnExplicitExceptionAllowsTheHomeserverCheck()
    {
        \Helper::$resolver = fn ($host) => ['198.19.94.180'];
        config(['app.remote_host_white_list' => '']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'https://matrix.example.org/_matrix/client/versions' => Http::response(['versions' => ['v1.11']]),
            'https://matrix.example.org/_matrix/client/v3/login' => Http::response(['flows' => [['type' => 'm.login.password']]]),
        ]);
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        $check = fn () => $this->matrix($admin, $mailbox, 'checkHomeserver', ['homeserver' => 'matrix.example.org']);
        $this->assertStringStartsWith('Domain or IP address is not allowed: 198.19.94.180.', $check()['error']);
        Http::assertNothingSent();
        config(['app.remote_host_white_list' => '198.19.94.180']);
        $this->assertSame(['homeserver' => 'https://matrix.example.org', 'error' => null], $check());
        Http::assertSentCount(2);
        \Helper::$resolver = fn ($host) => ['198.19.94.181'];
        $this->assertStringStartsWith('Domain or IP address is not allowed: 198.19.94.181.', $check()['error']);
        Http::assertSentCount(2);
    }

    /** @dataProvider unsupportedHomeservers */
    public function testCredentialsAreNotSentUntilTheHomeserverSupportsLogin($versions, $flows, $status)
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'https://matrix.example.org/_matrix/client/versions' => Http::response(['versions' => $versions], $status),
            'https://matrix.example.org/_matrix/client/v3/login' => Http::response(['flows' => $flows]),
        ]);
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        $error = $status === 503 ? 'The Matrix homeserver could not complete the request. Try again later. (HTTP 503)' : 'Check the homeserver address. Password login and Matrix v1.11 or newer are required.';
        $this->assertSame(['homeserver' => null, 'error' => $error], $this->matrix($admin, $mailbox, 'checkHomeserver', ['homeserver' => 'matrix.example.org']));
        $this->assertSame(['connected' => false, 'error' => $error],
            $this->matrix($admin, $mailbox, 'connect', ['homeserver' => 'matrix.example.org', 'user' => 'support', 'password' => 'private-password']));
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/versions'));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public static function unsupportedHomeservers()
    {
        return [
            'SSO only' => [['v1.11'], [['type' => 'm.login.sso']], 200],
            'older server' => [['v1.10'], [['type' => 'm.login.password']], 200],
            'unreachable server' => [[], [], 503],
        ];
    }

    public function testCredentialsGoOnlyToAHomeserverThatPassesTheCheck()
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'https://matrix.example.org/_matrix/client/versions' => Http::response(['versions' => ['v1.11']]),
            'https://matrix.example.org/_matrix/client/v3/login' => Http::response(['flows' => [['type' => 'm.login.password']]]),
            'https://other.example.org/_matrix/client/versions' => Http::response(['versions' => ['v1.10']]),
            'https://other.example.org/_matrix/client/v3/login' => Http::response(['flows' => [['type' => 'm.login.password']]]),
        ]);
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        $this->assertSame('https://matrix.example.org', $this->matrix($admin, $mailbox, 'checkHomeserver', ['homeserver' => 'matrix.example.org'])['homeserver']);
        // Checked again when connecting: another homeserver than the one checked gets nothing.
        $answer = $this->matrix($admin, $mailbox, 'connect', ['homeserver' => 'other.example.org', 'user' => 'support', 'password' => 'secret']);
        $this->assertSame(['connected' => false, 'error' => 'Check the homeserver address. Password login and Matrix v1.11 or newer are required.'], $answer);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSame(0, MatrixMailbox::count());
        $this->assertSame('invalidArguments', $this->matrix($admin, $mailbox, 'connect', ['homeserver' => 'matrix.example.org', 'user' => 'support'])['error']);
    }

    public function testSettingsRequireMailboxPermissionAndLinkFromChat()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $mailbox = $this->createMailbox();
        $url = '/mailbox/'.$mailbox->id.'/settings/matrix';
        $this->get($url)->assertRedirect();
        $this->actingAs($user)->get($url)->assertForbidden();
        $data = $this->mailboxesPage($this->actingAs($admin)->get($url)->assertSee('data-app-routes="mailbox:'.$mailbox->id.' ', false));
        $this->assertSame(['id' => (string) $mailbox->id, 'account' => null, 'problem' => null, 'homeserver' => '', 'matrixUser' => '', 'verification' => null,
            'reviews' => [], 'automaticMessages' => null], $data['channel']['list'][0]);
        $this->assertSame('Homeserver URL', $this->words('mailboxes')['homeserver_url']);
        $pages = \App\Misc\MailboxSettings::pages($mailbox, $admin);
        $matrix = collect($pages)->firstWhere('label', 'Matrix');
        $this->assertSame('channels', $matrix['group']);
        $this->assertSame(route('mailboxes.matrix', ['id' => $mailbox->getSlug()]), $matrix['url']);
        $this->assertNull($this->matrixSettings($user, $mailbox));
        $this->assertSame('forbidden', $this->matrix($user, $mailbox, 'checkHomeserver', ['homeserver' => 'matrix.example.org'])['error']);
        $this->assertSame('forbidden', $this->matrix($user, $mailbox, 'resetDevice')['error']);
    }

    public function testPasswordIsNeverStoredAndErrorsCannotEchoServerSecrets()
    {
        \Log::spy();
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/versions')) {
                return Http::response(['versions' => ['v1.11']]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['flows' => [['type' => 'm.login.password']]]);
            }
            return Http::response(['errcode' => 'M_FORBIDDEN', 'error' => 'private-password'], 403);
        });
        $answer = $this->matrix($admin, $mailbox, 'connect', ['homeserver' => 'https://matrix.example.org', 'user' => '@support:example.org', 'password' => 'private-password']);
        $this->assertSame(['connected' => false, 'error' => 'The homeserver rejected the login. Check the Matrix account and password. (HTTP 403, M_FORBIDDEN)'], $answer);
        $this->assertSame(0, MatrixMailbox::count());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/login') && $request->method() === 'POST' && $request['password'] === 'private-password');
        \Log::shouldHaveReceived('error')->with('Matrix request failed.', ['method' => 'POST', 'path' => '/_matrix/client/v3/login', 'status' => 403, 'code' => 'M_FORBIDDEN'])->once();
        \Log::shouldHaveReceived('error')->with('Matrix settings failed.', ['mailbox_id' => $mailbox->id, 'exception' => \App\Matrix\MatrixException::class, 'code' => 403,
            'reason' => 'Matrix M_FORBIDDEN.'])->once();
    }

    /** @dataProvider homeserverErrors */
    public function testHomeserverErrorsExplainTheFailureWithoutEchoingResponseSecrets($status, $code, $message, $path = 'login')
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($status, $code, $path) {
            if (str_ends_with($request->url(), '/versions')) {
                return Http::response(['versions' => ['v1.11']]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['flows' => [['type' => 'm.login.password']]]);
            }
            if ($path !== 'login' && str_ends_with($request->url(), '/login')) {
                return Http::response(['user_id' => '@support:example.org', 'device_id' => $request['device_id'], 'access_token' => 'private-token']);
            }
            return Http::response(['errcode' => $code, 'error' => '<script>private-password private-token</script>'], $status);
        });
        $answer = $this->matrix($this->createAdmin(), $this->createMailbox(), 'connect', ['homeserver' => 'matrix.example.org', 'user' => 'support', 'password' => 'private-password']);
        $this->assertSame(['connected' => false, 'error' => $message], $answer);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/'.$path));
        $entry = \App\ActivityLog::where('log_name', 'matrix')->firstOrFail();
        $this->assertStringNotContainsString('private-password', $entry->toJson());
        $this->assertStringNotContainsString('private-token', $entry->toJson());
    }

    public static function homeserverErrors()
    {
        return [
            'deactivated account' => [403, 'M_USER_DEACTIVATED', 'The Matrix account has been deactivated. Contact the homeserver administrator. (HTTP 403, M_USER_DEACTIVATED)'],
            'rate limited' => [429, 'M_LIMIT_EXCEEDED', 'The homeserver is rate limiting requests. Wait a moment and try again. (HTTP 429, M_LIMIT_EXCEEDED)'],
            'server error' => [500, 'M_UNKNOWN', 'The Matrix homeserver could not complete the request. Try again later. (HTTP 500, M_UNKNOWN)'],
            'expired session' => [401, 'M_UNKNOWN_TOKEN', 'The Matrix session is no longer valid. Sign in again. (HTTP 401, M_UNKNOWN_TOKEN)'],
            'unknown code' => [400, 'M_CUSTOM_ERROR', 'The Matrix homeserver rejected the request. (HTTP 400, M_CUSTOM_ERROR)'],
            'unsafe code' => [400, '<script>private-token</script>', 'The Matrix homeserver rejected the request. (HTTP 400)'],
            'proxy error' => [502, null, 'The Matrix homeserver could not complete the request. Try again later. (HTTP 502)'],
            'keys rejected after successful login' => [403, 'M_FORBIDDEN', 'The Matrix homeserver rejected the request. (HTTP 403, M_FORBIDDEN)', 'keys/upload'],
            'additional authentication is not an expired session' => [401, null, 'The Matrix homeserver rejected the request. (HTTP 401)', 'keys/upload'],
        ];
    }

    public function testExpiredSessionFromBackgroundSyncIsExplainedWhenOpeningSettings()
    {
        $mailbox = $this->createMailbox();
        $identity = MatrixMailbox::create(['mailbox_id' => $mailbox->id, 'active_mailbox_id' => $mailbox->id,
            'homeserver' => 'https://matrix.example.org', 'user_id' => '@support:example.org', 'user_hash' => hash('sha256', '@support:example.org'),
            'device_id' => 'DEVICE', 'status' => 'ready', 'credentials' => ['access_token' => 'private-token', 'refresh_token' => 'private-refresh', 'expires_at' => 1]]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://matrix.example.org/_matrix/client/v3/refresh' => Http::response(['errcode' => 'M_UNKNOWN_TOKEN', 'error' => 'private-refresh'], 401)]);
        (new \App\Jobs\SyncMatrixMailbox($identity->id))->handle();
        $this->assertSame('login', $identity->fresh()->status);
        $page = $this->actingAs($this->createAdmin())->get('/mailbox/'.$mailbox->id.'/settings/matrix')->assertDontSee('private-refresh')->assertDontSee('private-token');
        $matrix = $this->mailboxesPage($page)['channel']['list'][0];
        $this->assertNull($matrix['account']);
        $this->assertSame('The Matrix session is no longer valid. Sign in again. (HTTP 401, M_UNKNOWN_TOKEN)', $matrix['problem']);
        $this->assertSame(['https://matrix.example.org', '@support:example.org'], [$matrix['homeserver'], $matrix['matrixUser']]);
        Http::assertSentCount(1);
    }

    public function testResetUsesANewSendingDeviceAndKeepsReceivedKeys()
    {
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        $identity = MatrixMailbox::create(['mailbox_id' => $mailbox->id, 'active_mailbox_id' => $mailbox->id,
            'homeserver' => 'https://matrix.example.org', 'user_id' => '@support:example.org', 'user_hash' => hash('sha256', '@support:example.org'),
            'device_id' => 'OLD', 'status' => 'ready', 'credentials' => ['access_token' => 'private-access-token']]);
        $status = $this->systemStatusText($admin);
        $this->assertStringContainsString($identity->user_id, $status);
        $this->assertStringContainsString('Last successful sync', $status);
        $this->assertStringNotContainsString('private-access-token', $status);
        $account = Account::create($identity->user_id, 'OLD');
        CryptoRecord::write($identity->id, 'account', 'device', $account->export());
        CryptoRecord::write($identity->id, 'inbound', 'received', ['session_key' => 'kept']);
        CryptoRecord::write($identity->id, 'outbound', 'sending', ['session_key' => 'discarded']);
        $pending = MatrixEvent::outgoing($identity->id, 'pending', 'outgoing', ['ciphertext' => 'old']);
        $matrix = $this->matrixSettings($admin, $mailbox);
        $this->assertSame(['@support:example.org', 'ready', 'OLD', $account->signingKey()],
            [$matrix['account']['userId'], $matrix['account']['status'], $matrix['account']['deviceId'], $matrix['account']['fingerprint']]);
        $this->assertStringNotContainsString('private-access-token', json_encode($matrix));
        $turn = fn ($enabled) => $this->mailboxApi($admin, 'MailboxMatrix/set', ['update' => [(string) $mailbox->id => ['isEnabled' => $enabled]]]);
        $this->assertSame([(string) $mailbox->id => null], $turn(false)['updated']);
        $this->assertSame('disabled', $this->matrixSettings($admin, $mailbox)['account']['status']);
        $turn(true);
        $this->assertSame('ready', $this->matrixSettings($admin, $mailbox)['account']['status']);
        $this->assertSame(['isEnabled'], $this->mailboxApi($admin, 'MailboxMatrix/set', ['update' => [(string) $mailbox->id => ['isEnabled' => 'yes']]])['notUpdated'][$mailbox->id]['properties']);
        $this->assertSame(['error' => null], $this->matrix($admin, $mailbox, 'resetDevice'));
        $this->assertNull($this->matrixSettings($admin, $mailbox)['account']);
        $identity->refresh();
        $this->assertNotSame('OLD', $identity->device_id);
        $this->assertSame('login', $identity->status);
        $this->assertSame([], $identity->credentials);
        $this->assertSame(['session_key' => 'kept'], CryptoRecord::read($identity->id, 'inbound', 'received'));
        $this->assertNull(CryptoRecord::read($identity->id, 'outbound', 'sending'));
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertNotSame($account->curveKey(), Account::restore(CryptoRecord::read($identity->id, 'account', 'device'))->curveKey());
        Http::fake(['*' => Http::response([])]);
        $this->assertSame(['error' => null], $this->matrix($admin, $mailbox, 'disconnect'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/logout'));
        $this->assertNull(MatrixMailbox::forMailbox($mailbox->id));
    }

    public function testPollingSyncsSoonAndVerificationIsAnsweredOnlyForTheTransactionShown()
    {
        \Queue::fake();
        $admin = $this->createAdmin();
        $mailbox = $this->createMailbox();
        $this->assertSame(['error' => null], $this->matrix($admin, $mailbox, 'poll'));
        $identity = MatrixMailbox::create(['mailbox_id' => $mailbox->id, 'active_mailbox_id' => $mailbox->id,
            'homeserver' => 'https://matrix.example.org', 'user_id' => '@support:example.org', 'user_hash' => hash('sha256', '@support:example.org'),
            'device_id' => 'DEVICE', 'status' => 'ready', 'credentials' => ['access_token' => 'private-token']]);
        CryptoRecord::write($identity->id, 'account', 'device', Account::create($identity->user_id, 'DEVICE')->export());
        // A ready account syncs in the background, at most every few seconds however often the page asks.
        $this->matrix($admin, $mailbox, 'poll');
        $this->matrix($admin, $mailbox, 'poll');
        \Queue::assertPushed(\App\Jobs\SyncMatrixMailbox::class, 1);

        $identity->update(['status' => 'verification']);
        $this->assertNull($this->matrixSettings($admin, $mailbox)['verification']);
        $this->assertSame('invalidArguments', $this->matrix($admin, $mailbox, 'verify', ['action' => 'ignore', 'transaction' => 'abc'])['error']);
        $this->assertSame(['error' => 'Check the Matrix connection and device verification.'], $this->matrix($admin, $mailbox, 'verify', ['action' => 'accept', 'transaction' => 'abc']));
        $this->assertSame([], MatrixEvent::where('matrix_mailbox_id', $identity->id)->get()->all());
    }
}
