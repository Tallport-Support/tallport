<?php

namespace Tests\Feature;

use App\Auth\TrustedDevices;
use App\User;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\FeatureTestCase;

/**
 * Two-factor authentication (Laravel Fortify, App\Providers\FortifyServiceProvider):
 * logging in with a code or recovery code, remembered devices, the
 * requirement, setting it up, the admin reset and importing existing
 * two-factor data.
 */
class TwoFactorTest extends FeatureTestCase
{
    const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function postForm($uri, array $data, $method = 'post')
    {
        \Session::start();

        return $this->$method($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function userWithTwoFactor(array $attributes = [], array $recovery_codes = ['AAAAA-11111', 'BBBBB-22222'])
    {
        $user = $this->createUser(array_merge(['email' => 'agent@example.org', 'password' => \Hash::make('secret-password')], $attributes));
        $user->forceFill([
            'two_factor_secret'         => encrypt(self::SECRET),
            'two_factor_recovery_codes' => encrypt(json_encode($recovery_codes)),
            'two_factor_confirmed_at'   => now(),
        ])->save();

        return $user;
    }

    protected function code($secret = self::SECRET)
    {
        return (new Google2FA())->getCurrentOtp($secret);
    }

    protected function logIn()
    {
        return $this->postForm('/login', ['email' => 'agent@example.org', 'password' => 'secret-password']);
    }

    // Logging in.

    public function testPasswordThenCode()
    {
        $user = $this->userWithTwoFactor();

        $this->logIn()->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $config = $this->appConfig($this->get('/two-factor-challenge')->assertStatus(200));
        $this->assertSame('two_factor', $config['page']);
        $this->assertSame(TrustedDevices::DAYS, $config['trusted_days']);

        $this->postForm('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * As the browser's sign-in page does it (js/app/guest.js), in place.
     */
    public function testPasswordThenCodeInPlace()
    {
        $user = $this->userWithTwoFactor();
        \Session::start();
        $this->get('/users/profile/'.$user->id)->assertRedirect(route('login'));

        $this->postJson('/login', ['_token' => csrf_token(), 'email' => 'agent@example.org', 'password' => 'secret-password'])
            ->assertOk()->assertExactJson(['two_factor' => true]);
        $this->assertGuest();
        $this->postJson('/two-factor-challenge', ['_token' => csrf_token(), 'code' => '000000'])->assertJsonValidationErrors('code');
        $this->postJson('/two-factor-challenge', ['_token' => csrf_token(), 'code' => $this->code()])
            ->assertOk()->assertExactJson(['redirect' => url('/users/profile/'.$user->id)]);

        $this->assertAuthenticatedAs($user);
    }

    public function testWrongCode()
    {
        $this->userWithTwoFactor();
        $this->logIn();

        $this->postForm('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function testRecoveryCodeWorksOnce()
    {
        $user = $this->userWithTwoFactor();
        $this->logIn();

        $this->postForm('/two-factor-challenge', ['recovery_code' => 'AAAAA-11111'])->assertRedirect('/home');

        $this->assertAuthenticatedAs($user);
        $this->assertNotContains('AAAAA-11111', $user->fresh()->recoveryCodes());
        $this->assertCount(2, $user->fresh()->recoveryCodes(), 'Replaced by a new one.');
    }

    public function testDisabledUserIsNotAskedForACode()
    {
        $this->userWithTwoFactor(['status' => User::STATUS_DISABLED]);

        $this->logIn()->assertSessionHasErrors('email');
        $this->assertNull(session('login.id'));
    }

    public function testRememberedDeviceSkipsTheCode()
    {
        $user = $this->userWithTwoFactor();
        $this->logIn();
        $response = $this->postForm('/two-factor-challenge', ['code' => $this->code(), 'remember_device' => '1']);
        $cookie = $response->getCookie(TrustedDevices::cookieName($user));
        $this->assertNotNull($cookie);
        $this->assertSame(1, TrustedDevices::count($user));

        $this->post('/logout', ['_token' => csrf_token()]);
        $this->flushSession();
        $this->assertGuest();

        $this->withCookie(TrustedDevices::cookieName($user), $cookie->getValue());
        $this->logIn()->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    public function testAtMostThreeRememberedDevices()
    {
        $user = $this->userWithTwoFactor();
        for ($i = 0; $i < 5; $i++) {
            TrustedDevices::remember($user, request());
        }

        $this->assertSame(TrustedDevices::MAX, TrustedDevices::count($user));
    }

    // Required.

    public function testRequiredSendsUsersToTurnItOn()
    {
        config(['app.two_factor_required' => true]);
        $user = $this->createUser(['email' => 'agent@example.org', 'password' => \Hash::make('secret-password')]);
        $this->logIn()->assertRedirect('/home');

        $this->actingAs($user)->get('/mailbox/1')->assertRedirect(route('own.security'));
        $this->actingAs($user)->get(route('own.security'))->assertStatus(200);
        $this->actingAs($user)->post(route('system.ajax'), ['_token' => csrf_token()], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(403)->assertJson(['msg' => __('Turn on two-factor authentication first.')]);
        // The page's API gives their own security only.
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->assertTrue($this->securityApi($user, 'Security/get')['list'][0]['mustTurnOn']);
        $this->assertSame(['error' => 'forbidden'], $this->securityApi($user, 'Mailbox/get'));
        $this->assertSame(['error' => 'forbidden'], $this->securityApi($user, 'ApiKey/get'));

        $with_two_factor = $this->userWithTwoFactor(['email' => 'other@example.org']);
        $this->actingAs($with_two_factor)->get(route('own.profile'))->assertStatus(200);
        $this->assertFalse($this->securityApi($with_two_factor, 'Security/get')['list'][0]['mustTurnOn']);
        $this->assertArrayNotHasKey('error', $this->securityApi($with_two_factor, 'Mailbox/get'));
    }

    // Setting it up.

    public function testTurningItOn()
    {
        $user = $this->createUser();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->securityApi($user, 'Security/turnOnTwoFactor');
        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication(), 'Not before a code confirms it.');
        $security = $this->securityApi($user, 'Security/get')['list'][0];
        $secret = decrypt($user->two_factor_secret);
        $this->assertSame('setup', $security['twoFactor']);
        $this->assertStringContainsString('<svg', $security['setup']['qrCode']);
        $this->assertSame($secret, str_replace(' ', '', $security['setup']['key']));

        $wrong = $this->securityApi($user, 'Security/confirmTwoFactor', ['code' => '000000']);
        $this->assertSame([false, __('The provided two factor authentication code was invalid.')], [$wrong['confirmed'], $wrong['messages']['code']]);
        $confirmed = $this->securityApi($user, 'Security/confirmTwoFactor', ['code' => $this->code($secret)]);
        $this->assertTrue($confirmed['confirmed']);
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertNull($this->securityApi($user, 'Security/get')['list'][0]['setup']);

        // The recovery codes come at once, and when asked for.
        $codes = $user->fresh()->recoveryCodes();
        $this->assertSame($codes, $confirmed['recoveryCodes']);
        $this->assertSame($codes, $this->securityApi($user, 'Security/recoveryCodes')['recoveryCodes']);
        $renewed = $this->securityApi($user, 'Security/recoveryCodes', ['renew' => true])['recoveryCodes'];
        $this->assertNotSame($codes, $renewed);
        $this->assertSame($renewed, $user->fresh()->recoveryCodes());

        TrustedDevices::remember($user, request());
        $this->assertSame(1, $this->securityApi($user, 'Security/get')['list'][0]['trustedDevices']);
        $this->securityApi($user, 'Security/forgetDevices');
        $this->assertSame(0, TrustedDevices::count($user));

        // Required, it stays on.
        config(['app.two_factor_required' => true]);
        $this->assertSame(['error' => 'forbidden'], $this->securityApi($user, 'Security/turnOffTwoFactor'));
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
        config(['app.two_factor_required' => false]);
        $this->securityApi($user, 'Security/turnOffTwoFactor');
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertSame(['error' => 'forbidden'], $this->securityApi($user, 'Security/recoveryCodes'));
    }

    public function testPasswordIsConfirmedFirst()
    {
        $user = $this->createUser(['password' => \Hash::make('secret-password')]);

        // The page opens and asks for the password in place: the API gives nothing before.
        $page = $this->securityPage($this->actingAs($user)->get(route('own.security')));
        $this->assertSame(['error' => 'passwordRequired'], $page['security']);
        $this->assertSame(__('Confirm Your Password'), $this->words('security')['confirm_title']);
        $page = $this->securityPage($this->get(route('own.api_keys')));
        $this->assertSame(['error' => 'passwordRequired'], $page['keys']);
        foreach (['Security/turnOnTwoFactor', 'Security/passkeyOptions', 'Security/forgetDevices', 'ApiKey/get'] as $method) {
            $this->assertSame(['error' => 'passwordRequired'], $this->securityApi($user, $method), $method);
        }
        $this->assertSame(['error' => 'passwordRequired'], $this->securityApi($user, 'ApiKey/set', ['create' => ['key' => ['name' => 'Zapier', 'access' => 'read']]]));
        $this->assertFalse((bool) $user->fresh()->two_factor_secret);
        $this->assertSame(0, \App\Api\ApiKey::where('user_id', $user->id)->count());

        $wrong = $this->securityApi($user, 'UserAccount/confirmPassword', ['password' => 'wrong']);
        $this->assertSame([false, __('The provided password was incorrect.')], [$wrong['confirmed'], $wrong['messages']['password']]);
        $this->assertFalse(\App\Auth\PasswordConfirmation::isRecent());
        $this->assertTrue($this->securityApi($user, 'UserAccount/confirmPassword', ['password' => 'secret-password'])['confirmed']);
        $this->assertTrue(\App\Auth\PasswordConfirmation::isRecent());

        $page = $this->securityPage($this->get(route('own.security')));
        $this->assertSame(['off', null, 0, []], array_values(array_intersect_key($page['security']['list'][0], array_flip(['twoFactor', 'setup', 'trustedDevices', 'passkeys']))));
    }

    public function testAdminResetsAUser()
    {
        $admin = $this->createAdmin();
        $user = $this->userWithTwoFactor();
        TrustedDevices::remember($user, request());
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->assertSame(['error' => 'forbidden'], $this->securityApi($user, 'Security/reset', ['userId' => (string) $user->id]));
        $this->actingAs($user)->get(route('users.security', ['id' => $admin->id]))->assertStatus(403);
        $this->assertSame([(string) $admin->id], $this->securityApi($user, 'Security/get', ['ids' => [(string) $admin->id]])['notFound']);
        $this->assertFalse($this->securityApi($user, 'Security/get')['list'][0]['mayReset']);

        $page = $this->securityPage($this->actingAs($admin)->get(route('users.security', ['id' => $user->id])));
        $this->assertSame(__('Reset Two-Factor Authentication and Passkeys'), $this->words('security')['reset']);
        $security = $page['security']['list'][0];
        $this->assertSame(['on', true, false], [$security['twoFactor'], $security['mayReset'], $security['mustTurnOn']]);
        $this->assertArrayNotHasKey('error', $this->securityApi($admin, 'Security/reset', ['userId' => (string) $user->id]));

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, TrustedDevices::count($user));
        $this->assertSame(['error' => 'invalidArguments'], $this->securityApi($admin, 'Security/reset', ['userId' => 'x']));
    }

    // Passkeys.

    public function testPasskeys()
    {
        $this->getJson(route('passkey.login-options'))->assertStatus(200)->assertJsonStructure(['options' => ['challenge']]);
        $this->postJson(route('passkey.login'), ['credential' => []], ['X-CSRF-TOKEN' => csrf_token()])->assertStatus(422);

        $user = $this->createUser();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $options = $this->securityApi($user, 'Security/passkeyOptions')['options'];
        $this->assertArrayHasKey('challenge', $options);
        $this->assertArrayHasKey('user', $options);
        $this->assertNotNull(session('passkey.registration_options'));
        // A credential that isn't one isn't added; a name is needed.
        $this->assertSame(['added' => false, 'id' => null], array_intersect_key($this->securityApi($user, 'Security/addPasskey', ['name' => 'Laptop', 'credential' => ['id' => 'x']]), array_flip(['added', 'id'])));
        $this->assertSame(['error' => 'invalidArguments'], $this->securityApi($user, 'Security/addPasskey', ['name' => ' ', 'credential' => []]));
        $this->assertSame(0, $user->passkeys()->count());

        $passkey = $user->passkeys()->create(['name' => 'Phone', 'credential_id' => 'abc', 'credential' => []]);
        $theirs = $this->createUser()->passkeys()->create(['name' => 'Theirs', 'credential_id' => 'def', 'credential' => []]);
        $listed = $this->securityApi($user, 'Security/get')['list'][0]['passkeys'];
        $this->assertSame([[(string) $passkey->id, 'Phone', null]], array_map(fn ($key) => [$key['id'], $key['name'], $key['lastUsedAt']], $listed));
        $this->assertSame(['error' => 'notFound'], $this->securityApi($user, 'Security/removePasskey', ['passkeyId' => (string) $theirs->id]));
        $this->securityApi($user, 'Security/removePasskey', ['passkeyId' => (string) $passkey->id]);
        $this->assertSame(0, $user->passkeys()->count());
        $this->assertNotNull($theirs->fresh());
    }

    public function testOnlyActiveUsersSignInWithAPasskey()
    {
        $user = $this->createUser(['status' => User::STATUS_DISABLED]);
        $passkey = $user->passkeys()->create(['name' => 'Phone', 'credential_id' => 'abc', 'credential' => []]);

        $this->assertFalse(\Laravel\Passkeys\Passkeys::allowsLogin(request(), $passkey));

        $user->status = User::STATUS_ACTIVE;
        $user->save();
        $this->assertTrue(\Laravel\Passkeys\Passkeys::allowsLogin(request(), $passkey->fresh()));
    }

    // Importing existing two-factor data.

    /**
     * The migration's steps run directly: creating its source table in a
     * test would commit the test's transaction (MariaDB DDL).
     */
    public function testExistingTwoFactorDataIsImported()
    {
        if (!class_exists('ImportExistingTwoFactorData')) {
            require base_path('database/migrations/2026_10_02_010104_import_existing_two_factor_data.php');
        }
        $user = $this->createUser(['email' => 'agent@example.org', 'password' => \Hash::make('secret-password')]);
        $binary = random_bytes(20);

        // A row of the two_factor_authentications table.
        \ImportExistingTwoFactorData::importUser((object) [
            'user_id'        => $user->id,
            // The module stored it base64 encoded on PostgreSQL.
            'shared_secret'  => \DB::getDriverName() == 'pgsql' ? base64_encode($binary) : $binary,
            'enabled_at'     => '2025-01-02 03:04:05',
            'recovery_codes' => json_encode([['code' => 'USED01', 'used_at' => '2025-02-01 00:00:00'], ['code' => 'FRESH1', 'used_at' => null]]),
        ]);

        $user->refresh();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());
        $this->assertSame('2025-01-02 03:04:05', $user->two_factor_confirmed_at->format('Y-m-d H:i:s'));
        $this->assertSame(['FRESH1'], $user->recoveryCodes());

        // Not moved twice (Tallport's is kept).
        $secret = $user->two_factor_secret;
        \ImportExistingTwoFactorData::importUser((object) ['user_id' => $user->id, 'shared_secret' => random_bytes(20), 'enabled_at' => now(), 'recovery_codes' => null]);
        $this->assertSame($secret, $user->fresh()->two_factor_secret);

        // The authenticator app's code still works.
        $this->logIn()->assertRedirect(route('two-factor.login'));
        $this->postForm('/two-factor-challenge', ['code' => $this->code(\ParagonIE\ConstantTime\Base32::encodeUpperUnpadded($binary))])->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    public function testOldModuleIsTurnedOff()
    {
        if (!class_exists('ImportExistingTwoFactorData')) {
            require base_path('database/migrations/2026_10_02_010104_import_existing_two_factor_data.php');
        }
        DB::table('modules')->insert(['alias' => 'twofactorauth', 'active' => true]);

        (new \ImportExistingTwoFactorData())->up();

        $this->assertFalse((bool) DB::table('modules')->where('alias', 'twofactorauth')->value('active'));
    }

    /**
     * Guessing the password asked for again is limited: after five wrong tries, even the right
     * one waits.
     */
    public function testThePasswordGateLimitsAttempts()
    {
        $user = $this->createUser(['password' => \Hash::make('secret-password')]);
        \Illuminate\Support\Facades\RateLimiter::clear('password-gate:'.$user->id);
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->securityApi($user, 'UserAccount/confirmPassword', ['password' => 'wrong'])['confirmed']);
        }

        $answer = $this->securityApi($user, 'UserAccount/confirmPassword', ['password' => 'secret-password']);
        $this->assertFalse($answer['confirmed']);
        $this->assertStringStartsWith('Too many attempts.', $answer['messages']['password']);
        $this->assertFalse(\App\Auth\PasswordConfirmation::isRecent());
        \Illuminate\Support\Facades\RateLimiter::clear('password-gate:'.$user->id);
    }

    /**
     * A remembered-device cookie that isn't one (made up, or another user's) still asks for the code.
     */
    public function testUnknownDeviceCookieAsksForTheCode()
    {
        $user = $this->userWithTwoFactor();

        $this->withCookie(TrustedDevices::cookieName($user), 'made-up-token');
        $this->logIn()->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }
}
