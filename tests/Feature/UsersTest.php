<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\SendLog;
use App\Subscription;
use App\Thread;
use App\User;
use Tests\FeatureTestCase;

/**
 * Managing users: the list, creating users and inviting them, profiles,
 * roles, mailbox access and permissions, notification settings, passwords
 * and deleting users.
 */
class UsersTest extends FeatureTestCase
{
    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox([], ['name' => 'Support']);
    }

    /**
     * POST a regular (non-ajax) form.
     */
    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    // Listing and creating.

    public function testOnlyAdminsAndUserManagersSeeTheUserList()
    {
        $agent = $this->createUser(['first_name' => 'Listed']);

        $page = $this->usersPage($this->actingAs($this->admin)->get('/users'));
        $this->assertContains('Listed', array_column($page['accounts']['list'], 'firstName'));
        $this->actingAs($agent)->get('/users')->assertStatus(403);

        // A user manager sees the users, not the admins; others only themselves.
        $manager = $this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]);
        $names = array_column($this->usersPage($this->actingAs($manager)->get('/users'))['accounts']['list'], 'id');
        $this->assertContains((string) $agent->id, $names);
        $this->assertNotContains((string) $this->admin->id, $names);
        $this->assertSame([(string) $agent->id], array_column($this->accountApi($agent, 'UserAccount/get')['list'], 'id'));
    }

    public function testAdminCreatesUserWithMailboxAccess()
    {
        [$id] = $this->createAccount($this->admin, [
            'firstName'  => 'New',
            'lastName'   => 'Agent',
            'email'      => 'New.Agent@Example.org',
            'role'       => 'user',
            'password'   => 'initial-password',
            'mailboxIds' => [(string) $this->mailbox->id],
        ]);

        $user = User::where('email', 'new.agent@example.org')->first();
        $this->assertNotNull($user, 'The user was not created (or the email not lowercased).');
        $this->assertSame((string) $user->id, $id);
        $this->assertEquals(User::ROLE_USER, $user->role);
        $this->assertEquals(User::STATUS_ACTIVE, $user->status);
        $this->assertTrue(\Hash::check('initial-password', $user->password));
        $this->assertEquals([$this->mailbox->id], $user->mailboxes()->pluck('mailboxes.id')->all());
        $this->assertSame(2, Folder::where('user_id', $user->id)->where('mailbox_id', $this->mailbox->id)->count(), 'Mine and Starred folders.');
        $this->assertSame(8, Subscription::where('user_id', $user->id)->count(), 'Default notification subscriptions.');
    }

    public function testCreateUserValidation()
    {
        $existing = $this->createUser();
        $refused = fn (array $properties) => $this->createAccount($this->admin, $properties + ['password' => 'long-enough'])[1]['notCreated']['new'];

        $this->assertSame(['email'], $refused(['firstName' => 'Dup', 'email' => $existing->email])['properties']);
        $clash = $refused(['firstName' => 'Clash', 'email' => $this->mailbox->email]);
        $this->assertSame('There is a mailbox with such email. Users and mailboxes can not have the same email addresses.', $clash['messages']['email']);
        $this->assertSame(['firstName'], $refused(['email' => 'nameless@example.org'])['properties']);
        $this->assertSame('invalidProperties', $refused(['firstName' => 'Odd', 'email' => 'odd@example.org', 'timezone' => 'UTC'])['type']);

        $this->assertNull(User::where('email', 'nameless@example.org')->first());
        $this->assertSame('forbidden', $this->createAccount($this->createUser(), ['firstName' => 'No', 'email' => 'no@example.org'])[1]['notCreated']['new']['type']);
    }

    public function testUserManagerCanOnlyCreatePlainUsers()
    {
        $manager = $this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]);

        $this->createAccount($manager, [
            'firstName' => 'Would-be',
            'email'     => 'would-be-admin@example.org',
            'role'      => 'admin',
            'password'  => 'initial-password',
        ]);

        $this->assertEquals(User::ROLE_USER, User::where('email', 'would-be-admin@example.org')->value('role'));
    }

    public function testInviteNewUser()
    {
        [, $answer] = $this->createAccount($this->admin, [
            'firstName'  => 'Invited',
            'email'      => 'invited@example.org',
            'role'       => 'user',
            'sendInvite' => true,
        ]);

        $user = User::where('email', 'invited@example.org')->first();
        $this->assertNull($answer['created']['new']['inviteError']);
        $this->assertEquals(User::INVITE_STATE_SENT, $user->invite_state);
        $this->assertSame(60, strlen($user->invite_hash));

        $emails = $this->sentEmailsTo('invited@example.org');
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('/user-setup/'.$user->invite_hash.'/', $emails[0]->getBody());

        $log = SendLog::where('user_id', $user->id)->first();
        $this->assertEquals(SendLog::MAIL_TYPE_INVITE, $log->mail_type);
        $this->assertEquals(SendLog::STATUS_ACCEPTED, $log->status);
        $this->assertSame('sent', $this->accountApi($this->admin, 'UserAccount/get', ['ids' => [(string) $user->id]])['list'][0]['invite']);
    }

    public function testInvitedUserSetsUpAccount()
    {
        $user = $this->createUser(['email' => 'invited@example.org']);
        $user->invite_state = User::INVITE_STATE_SENT;
        $user->invite_hash = \Str::random(60);
        $user->save();
        $setup_url = $user->urlSetup();

        $this->get($setup_url)->assertStatus(200)->assertSee('invited@example.org');

        \Session::start();
        $response = $this->post($setup_url, [
            '_token'                => csrf_token(),
            'email'                 => 'invited@example.org',
            'password'              => 'chosen-password',
            'password_confirmation' => 'chosen-password',
            'timezone'              => 'Europe/Amsterdam',
            'time_format'           => User::TIME_FORMAT_24,
        ]);

        $response->assertRedirect(route('dashboard'));
        $user->refresh();
        $this->assertTrue(\Hash::check('chosen-password', $user->password));
        $this->assertEquals(User::INVITE_STATE_ACTIVATED, $user->invite_state);
        $this->assertSame('', (string)$user->invite_hash);
        $this->assertSame('Europe/Amsterdam', $user->timezone);
        $this->assertAuthenticatedAs($user);
    }

    /**
     * The email is normalised and can't be a mailbox address, as when an
     * admin edits the profile (U10).
     */
    public function testInviteSetupNormalisesAndChecksEmail()
    {
        $user = $this->createUser(['email' => 'invited@example.org']);
        $user->invite_state = User::INVITE_STATE_SENT;
        $user->invite_hash = \Str::random(60);
        $user->save();
        $setup_url = $user->urlSetup();
        $fields = ['password' => 'chosen-password', 'password_confirmation' => 'chosen-password', 'timezone' => 'UTC', 'time_format' => User::TIME_FORMAT_24];

        \Session::start();
        $this->post($setup_url, $fields + ['_token' => csrf_token(), 'email' => $this->mailbox->email])->assertSessionHasErrors('email');
        $this->assertSame('invited@example.org', $user->fresh()->email);

        $this->post($setup_url, $fields + ['_token' => csrf_token(), 'email' => 'Invited.Person@Example.org']);
        $this->assertSame('invited.person@example.org', $user->fresh()->email);
    }

    public function testExpiredOrInvalidInviteLinkIsRefused()
    {
        $user = $this->createUser();
        $user->invite_state = User::INVITE_STATE_SENT;
        $user->invite_hash = \Str::random(60);
        $user->save();
        $expired = route('user_setup', [
            'hash'           => $user->invite_hash,
            'invite_sent_at' => \Helper::encrypt((string)(time() - 8 * 86400), $user->password),
        ]);
        $fields = ['email' => $user->email, 'password' => 'chosen-password', 'password_confirmation' => 'chosen-password', 'timezone' => 'UTC', 'time_format' => User::TIME_FORMAT_24];

        \Session::start();
        $this->post($expired, $fields + ['_token' => csrf_token()])->assertStatus(403);
        $this->post('/user-setup/'.str_repeat('x', 60).'/whatever', $fields + ['_token' => csrf_token()])->assertStatus(404);
        $this->assertFalse(\Hash::check('chosen-password', $user->fresh()->password));
    }

    public function testNewUserPasswordNeedsEightCharacters()
    {
        [, $answer] = $this->createAccount($this->admin, [
            'firstName' => 'Short', 'email' => 'short-password@example.org', 'role' => 'user', 'password' => 'seven77',
        ]);

        $this->assertSame(['password'], $answer['notCreated']['new']['properties']);
        $this->assertNull(User::where('email', 'short-password@example.org')->first(), 'Minimum password length is 8 everywhere (U5).');
    }

    /**
     * A user manager only grants their own mailboxes; the new user's
     * personal folders must match (U6).
     */
    public function testUserManagerCreatesFoldersOnlyForGrantedMailboxes()
    {
        $manager = $this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]);
        $this->mailbox->users()->attach($manager->id);
        $other_mailbox = $this->createMailbox([], ['name' => 'Not the manager\'s']);

        $this->createAccount($manager, [
            'firstName' => 'Managed', 'email' => 'managed@example.org', 'password' => 'initial-password',
            'mailboxIds' => [(string) $this->mailbox->id, (string) $other_mailbox->id],
        ]);

        $user = User::where('email', 'managed@example.org')->first();
        $this->assertEquals([$this->mailbox->id], $user->mailboxes()->pluck('mailboxes.id')->all());
        $this->assertSame(0, Folder::where('user_id', $user->id)->where('mailbox_id', $other_mailbox->id)->count());
    }

    public function testNoInvitesOrResetLinksForDisabledUsers()
    {
        $disabled = $this->createUser(['status' => User::STATUS_DISABLED]);
        $disabled->invite_state = User::INVITE_STATE_SENT;
        $disabled->save();

        $this->assertSame(['error' => 'forbidden'], $this->accountApi($this->admin, 'UserAccount/sendInvite', ['id' => (string) $disabled->id]));
        $this->assertSame(['error' => 'forbidden'], $this->accountApi($this->admin, 'UserAccount/resetPassword', ['id' => (string) $disabled->id]));
        $this->assertCount(0, $this->sentEmailsTo($disabled->email), 'Disabled users get no invites or reset links (U8).');
    }

    public function testDeletedUsersPermissionsCannotBeSaved()
    {
        $agent = $this->createUser();
        $this->assertNull($this->destroyAccount($this->admin, $agent));

        $this->assertSame('notFound', $this->changeAccount($this->admin, $agent, ['mailboxIds' => [(string) $this->mailbox->id]])['type']);
        $this->assertSame('notFound', $this->changeAccount($this->admin, $agent, ['firstName' => 'Back'])['type']);
        $this->assertSame([(string) $agent->id], $this->accountApi($this->admin, 'UserAccount/get', ['ids' => [(string) $agent->id]])['notFound']);
        $this->actingAs($this->admin)->get('/users/permissions/'.$agent->id)->assertNotFound();
        $this->assertSame(0, $agent->fresh()->mailboxes()->count(), 'Like the permissions page, which is 404 for deleted users (U9).');
    }

    // Profiles and roles.

    public function testUserEditsOwnProfileButNotRoleOrEmail()
    {
        $agent = $this->createUser(['email' => 'agent@example.org']);

        $this->assertNull($this->changeAccount($agent, $agent, ['firstName' => 'Renamed', 'jobTitle' => 'Support lead']));
        // One's own Profile has no email or role to change.
        foreach (['email' => 'changed@example.org', 'role' => 'admin', 'onlyAssigned' => false, 'mailboxIds' => []] as $property => $value) {
            $refused = $this->changeAccount($agent, $agent, [$property => $value]);
            $this->assertSame(['forbidden', [$property]], [$refused['type'], $refused['properties']], $property);
        }
        $own = $this->usersPage($this->actingAs($agent)->get(route('own.profile')))['accounts']['list'][0];
        $this->assertSame([true, false, false], [$own['myRights']['mayChange'], $own['myRights']['mayManage'], $own['myRights']['mayChangeAccount']]);
        $this->assertNull($own['mailboxIds']);

        $agent->refresh();
        $this->assertSame('Renamed', $agent->first_name);
        $this->assertSame('Support lead', $agent->job_title);
        $this->assertSame('agent@example.org', $agent->email, 'Users cannot change their own email.');
        $this->assertEquals(User::ROLE_USER, $agent->role, 'Users cannot make themselves admin.');
    }

    /**
     * One's own settings are the same for everyone, at addresses without a user id; managing
     * someone (oneself too) is in Settings › Users. Old addresses of one's own pages lead there.
     */
    public function testOwnSettingsAndManagingUsersAreApart()
    {
        $agent = $this->createUser();

        $this->actingAs($this->admin)->get(route('own.preferences'))->assertOk()
            ->assertSee('>Preferences</h2>', false)->assertSee(route('own.security'), false)->assertDontSee('New User');
        $own = $this->usersPage($this->actingAs($this->admin)->get(route('own.profile'))->assertSee('>Profile</h2>', false)->assertDontSee('>Users</h2>', false));
        $this->assertSame([true, (string) $this->admin->id, [(string) $this->admin->id]], [$own['own'], $own['userId'], array_column($own['accounts']['list'], 'id')]);
        $this->assertSame(route('own.password'), $own['urls']['ownPassword']);
        foreach (['users.profile' => 'own.profile', 'users.preferences' => 'own.preferences', 'users.notifications' => 'own.notifications', 'users.password' => 'own.password'] as $old => $own_route) {
            $this->actingAs($agent)->get(route($old, ['id' => $agent->id]))->assertRedirect(route($own_route));
        }

        // Someone else: Users, then the person, managed; no notifications of theirs to set.
        $page = $this->usersPage($this->actingAs($this->admin)->get(route('users.profile', ['id' => $agent->id]))
            ->assertSeeInOrder(['>Users</h2>', '>'.e($agent->getFullName()).'</h2>'], false));
        $this->assertSame([false, (string) $agent->id, null], [$page['own'], $page['userId'], $page['section']]);
        $this->assertSame(route('users.permissions', ['id' => ':id']), $page['urls']['permissions']);
        $person = collect($page['accounts']['list'])->firstWhere('id', (string) $agent->id);
        $this->assertSame([false, 'user', true], [$person['isYou'], $person['role'], $person['myRights']['mayChangeAccount']]);
        $this->actingAs($this->admin)->get(route('users.notifications', ['id' => $agent->id]))->assertForbidden();

        // Oneself in Users: like anyone, marked, with what would lock one out turned off.
        $me = collect($this->usersPage($this->actingAs($this->admin)->get(route('users')))['accounts']['list'])->firstWhere('id', (string) $this->admin->id);
        $this->assertTrue($me['isYou']);
        $current = fn ($href, $value) => '#<a (?=[^>]*href="'.preg_quote($href, '#').'")[^>]*aria-current="'.$value.'"#';
        $this->assertMatchesRegularExpression($current(route('users'), 'true'), $this->actingAs($this->admin)->get(route('users.profile', ['id' => $this->admin->id]))->getContent());
        // Profile › Change Your Password: Profile leads there.
        $this->assertMatchesRegularExpression($current(route('own.profile'), 'true'), $this->actingAs($this->admin)->get(route('own.password'))->getContent());
        $this->assertMatchesRegularExpression($current(route('own.profile'), 'page'), $this->actingAs($this->admin)->get(route('own.profile'))->getContent());
        $labels = $this->usersPage($this->actingAs($this->admin)->get(route('users.profile', ['id' => $this->admin->id])))['labels'];
        $this->assertSame(["You can't change your own role.", "You can't turn off your own sign-in.", "You can't remove yourself."], [$labels['own_role'], $labels['own_sign_in'], $labels['not_yourself']]);
    }

    public function testUserCannotEditSomeoneElse()
    {
        $agent = $this->createUser();
        $other = $this->createUser();

        $this->actingAs($agent)->get('/users/profile/'.$other->id)->assertStatus(403);
        $this->assertSame('notFound', $this->changeAccount($agent, $other, ['firstName' => 'Hacked'])['type']);
        $this->assertSame([(string) $other->id], $this->accountApi($agent, 'UserAccount/get', ['ids' => [(string) $other->id]])['notFound']);
        $this->assertNotSame('Hacked', $other->fresh()->first_name);
    }

    public function testAdminPromotesAndDisablesUser()
    {
        $agent = $this->createUser();

        // Disabled first: once an admin, they're the admin's equal.
        $this->assertNull($this->changeAccount($this->admin, $agent, ['disabled' => true]));
        $this->assertEquals(User::STATUS_DISABLED, $agent->fresh()->status);

        $this->assertNull($this->changeAccount($this->admin, $agent, ['role' => 'admin']));
        $this->assertEquals(User::ROLE_ADMIN, $agent->fresh()->role);

        // Only true and false, admin and user.
        $this->assertSame(['disabled'], $this->changeAccount($this->admin, $agent, ['disabled' => 'yes'])['properties']);
        $this->assertSame(['role'], $this->changeAccount($this->admin, $agent, ['role' => 'owner'])['properties']);

        // A disabled user is logged out on their next request.
        $this->actingAs($agent->fresh())->get('/')->assertRedirect(route('login'));
    }

    /**
     * Nobody demotes, disables or deletes themselves, so an active admin always remains (U2).
     */
    public function testAdminCannotLockThemselvesOut()
    {
        $this->createAdmin(['status' => User::STATUS_DISABLED]);

        $role = $this->changeAccount($this->admin, $this->admin, ['role' => 'user']);
        $this->assertSame(['forbidden', ['role' => "You can't change your own role."]], [$role['type'], $role['messages']]);
        $this->assertSame("You can't turn off your own sign-in.", $this->changeAccount($this->admin, $this->admin, ['disabled' => true])['messages']['disabled']);
        $this->assertSame('forbidden', $this->destroyAccount($this->admin, $this->admin)['type']);
        $this->assertFalse($this->admin->can('delete', $this->admin));

        $admin = $this->admin->fresh();
        $this->assertEquals(User::ROLE_ADMIN, $admin->role);
        $this->assertEquals(User::STATUS_ACTIVE, $admin->status);
    }

    public function testAdminCanBeDisabledWhileAnotherIsActive()
    {
        $other = $this->createAdmin();
        $operator = $this->createAdmin(['email' => 'operator@example.org']);
        $operator->operator = true;
        $operator->save();

        $this->assertNull($this->changeAccount($operator, $other, ['disabled' => true]));

        $this->assertEquals(User::STATUS_DISABLED, $other->fresh()->status);
    }

    /**
     * An admin sees another admin's account as it is but can't change, reset or delete it:
     * that would hand their account over, or remove them.
     */
    public function testAdminsDontChangeEachOther()
    {
        $other = $this->createAdmin(['first_name' => 'Robin', 'email' => 'robin@example.org']);

        $page = $this->usersPage($this->actingAs($this->admin)->get(route('users.profile', ['id' => $other->id])));
        $this->assertSame("You can't change another administrator's account.", $page['labels']['other_admin']);
        $robin = collect($page['accounts']['list'])->firstWhere('id', (string) $other->id);
        $this->assertSame(['mayChange' => false, 'mayManage' => true, 'mayChangeAccount' => false], $robin['myRights']);
        foreach (['email' => 'taken@example.org', 'firstName' => 'Mallory', 'role' => 'user', 'disabled' => true, 'photoBlobId' => null] as $property => $value) {
            $this->assertSame('forbidden', $this->changeAccount($this->admin, $other, [$property => $value])['type'], $property);
        }
        // Their mailboxes and permissions are the admin's to set, as for anyone.
        $this->assertNull($this->changeAccount($this->admin, $other, ['mailboxIds' => [(string) $this->mailbox->id]]));

        foreach (['UserAccount/resetPassword', 'UserAccount/sendInvite'] as $method) {
            $this->assertSame(['error' => 'forbidden'], $this->accountApi($this->admin, $method, ['id' => (string) $other->id]), $method);
        }
        $this->assertSame('forbidden', $this->destroyAccount($this->admin, $other)['type']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postForm($this->admin, route('users.security.reset', ['id' => $other->id]), [])->assertStatus(403);

        $other = $other->fresh();
        $this->assertSame(['robin@example.org', 'Robin', User::ROLE_ADMIN, User::STATUS_ACTIVE], [$other->email, $other->first_name, (int) $other->role, (int) $other->status]);
        $this->assertCount(0, $this->sentEmailsTo('robin@example.org'));

        // Users are theirs to manage, as before.
        $agent = $this->createUser();
        $this->assertTrue($this->admin->can('update', $agent));
        $this->assertTrue($this->admin->can('delete', $agent));
    }

    /**
     * The operator (tallport:operator) outranks admins; admins can't change the operator, and
     * operators don't change each other.
     */
    public function testTheOperatorOutranksAdmins()
    {
        $this->artisan('tallport:operator', ['email' => 'host@example.org'])->assertExitCode(0);
        $operator = User::where('email', 'host@example.org')->first();

        $this->assertTrue($operator->outranks($this->admin));
        $this->assertFalse($this->admin->outranks($operator));
        $this->assertFalse($this->admin->can('update', $operator));

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postForm($operator, route('users.security.reset', ['id' => $this->admin->id]), [])->assertRedirect(route('users.security', ['id' => $this->admin->id]));
        $this->assertTrue($this->accountApi($operator, 'UserAccount/resetPassword', ['id' => (string) $this->admin->id])['sent']);
        $this->assertNull($this->changeAccount($operator, $this->admin, ['role' => 'user']));
        $this->assertFalse($this->admin->fresh()->isAdmin());
        $this->assertNull($this->destroyAccount($operator, $this->admin));

        $this->artisan('tallport:operator', ['email' => 'second-host@example.org'])->assertExitCode(0);
        $this->assertFalse($operator->outranks(User::where('email', 'second-host@example.org')->first()));
    }

    /**
     * The command line makes, recovers and removes the operator.
     */
    public function testOperatorCommand()
    {
        $this->artisan('tallport:operator', ['email' => 'host@example.org', '--first-name' => 'Hosting'])
            ->expectsOutput('host@example.org is the operator.')->expectsOutputToContain('Password: ')->assertExitCode(0);
        $operator = User::where('email', 'host@example.org')->first();
        $this->assertTrue($operator->isOperator());
        $this->assertSame('Hosting', $operator->first_name);
        $this->assertEquals(User::INVITE_STATE_ACTIVATED, $operator->invite_state);

        // Recovered: a new password, and two-factor authentication off.
        $operator->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now(), 'status' => User::STATUS_DISABLED])->save();
        $password = $operator->password;
        $this->artisan('tallport:operator', ['email' => 'host@example.org', '--reset' => true])->expectsOutputToContain('Password: ')->assertExitCode(0);
        $operator = $operator->fresh();
        $this->assertNotSame($password, $operator->password);
        $this->assertFalse($operator->hasEnabledTwoFactorAuthentication());
        $this->assertEquals(User::STATUS_ACTIVE, $operator->status);

        // An existing admin is made the operator; the flag isn't set through a form.
        $this->artisan('tallport:operator', ['email' => $this->admin->email])->doesntExpectOutputToContain('Password: ')->assertExitCode(0);
        $this->assertTrue($this->admin->fresh()->isOperator());
        $agent = $this->createUser(['operator' => true]);
        $this->assertFalse((bool) $agent->fresh()->operator);

        $this->artisan('tallport:operator', ['email' => 'host@example.org', '--remove' => true])->assertExitCode(0);
        $this->assertFalse($operator->fresh()->isOperator());
        $this->assertTrue($operator->fresh()->isAdmin());
        $this->artisan('tallport:operator', ['email' => 'nobody@example.org', '--remove' => true])->assertExitCode(1);
    }

    /**
     * Modules see a saved profile as the form used to send it (user.save_profile).
     */
    public function testModulesSeeTheSavedProfile()
    {
        $agent = $this->createUser();
        $seen = null;
        \Eventy::addFilter('user.save_profile', function ($user, $request) use (&$seen) {
            $seen = [$request->first_name, $request->job_title];
            $user->job_title = 'From a module';

            return $user;
        }, 20, 2);

        $this->changeAccount($this->admin, $agent, ['firstName' => 'Robin']);

        $this->assertSame(['Robin', ''], $seen);
        $this->assertSame('From a module', $agent->fresh()->job_title);

        // Not for mailboxes and permissions, which aren't the profile.
        $seen = null;
        $this->changeAccount($this->admin, $agent, ['mailboxIds' => []]);
        $this->assertNull($seen);
    }

    // Access and settings.

    /**
     * Settings › Users › the person › Permissions: each change saved as it's made.
     */
    public function testAdminSetsMailboxAccessAndPermissions()
    {
        $agent = $this->createUser();
        $sales = $this->createMailbox([], ['name' => 'Sales']);

        $this->assertNull($this->changeAccount($this->admin, $agent, [
            'mailboxIds' => [(string) $this->mailbox->id], 'permissions' => [(string) User::PERM_DELETE_CONVERSATIONS => true],
        ]));

        $agent->refresh();
        $this->assertEquals([$this->mailbox->id], $agent->mailboxes()->pluck('mailboxes.id')->all());
        $this->assertTrue(Folder::where('user_id', $agent->id)->where('mailbox_id', $this->mailbox->id)->exists(), 'Its personal folders.');
        $this->assertTrue($agent->hasPermission(User::PERM_DELETE_CONVERSATIONS));
        $this->assertFalse($agent->hasPermission(User::PERM_EDIT_USERS));

        // A mailbox added keeps the other's settings for the user; All and None.
        $agent->mailboxes()->updateExistingPivot($this->mailbox->id, ['hide' => true]);
        $this->changeAccount($this->admin, $agent, ['mailboxIds' => [(string) $this->mailbox->id, (string) $sales->id]]);
        $this->assertTrue((bool) $agent->mailboxesWithSettings()->where('mailboxes.id', $this->mailbox->id)->first()->settings->hide);
        $this->changeAccount($this->admin, $agent, ['mailboxIds' => []]);
        $this->assertSame(0, $agent->mailboxes()->count());
        $all = \App\Mailbox::orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->changeAccount($this->admin, $agent, ['mailboxIds' => $all]);
        $this->assertSame($all, $this->accountApi($this->admin, 'UserAccount/get', ['ids' => [(string) $agent->id]])['list'][0]['mailboxIds']);

        // Only known permissions and values.
        $this->assertSame(['permissions'], $this->changeAccount($this->admin, $agent, ['permissions' => [(string) User::PERM_EDIT_USERS => 'yes']])['properties']);
        $this->assertSame(['permissions'], $this->changeAccount($this->admin, $agent, ['permissions' => ['999' => true]])['properties']);
        $this->assertFalse($agent->fresh()->hasPermission(User::PERM_EDIT_USERS));

        $this->assertSame('forbidden', $this->changeAccount($agent, $agent, ['permissions' => [(string) User::PERM_EDIT_USERS => true]])['type']);
        $this->actingAs($agent)->get('/users/permissions/'.$agent->id)->assertStatus(403);
    }

    /**
     * The page: Users, the person and Permissions as levels, the open rows current; no Save.
     */
    public function testPermissionsLevels()
    {
        $agent = $this->createUser(['first_name' => 'Robin', 'last_name' => 'Ray']);
        $current = fn ($href, $value) => '#<a (?=[^>]*href="'.preg_quote($href, '#').'")[^>]*aria-current="'.$value.'"#';

        $response = $this->actingAs($this->admin)->get('/users/permissions/'.$agent->id)->assertOk()
            ->assertSee('f-drilldown', false)->assertSeeInOrder(['>Users</h2>', '>Robin Ray</h2>', '>Permissions</h2>'], false)
            ->assertSee('data-app-user-permissions', false)->assertDontSee('Save Permissions');
        $this->assertMatchesRegularExpression($current(route('users'), 'true'), $response->getContent());
        $page = $this->usersPage($response);
        $this->assertSame([(string) $agent->id, 'permissions'], [$page['userId'], $page['section']]);
        $this->assertSame([], collect($page['accounts']['list'])->firstWhere('id', (string) $agent->id)['mailboxIds']);
        $this->assertSame([(string) $this->mailbox->id], array_column($page['mailboxes']['list'], 'id'));
    }

    /**
     * Allowed and Not Allowed stay the user's own, whatever the default (Settings » General)
     * was or becomes; Default follows it.
     */
    public function testOwnPermissionsOutlastTheDefault()
    {
        $agent = $this->createUser();
        $defaults = fn (...$permissions) => config(['app.user_permissions' => base64_encode(json_encode($permissions))]);
        $defaults(User::PERM_EDIT_KB, User::PERM_DELETE_CONVERSATIONS);

        $list = $this->usersPage($this->actingAs($this->admin)->get('/users/permissions/'.$agent->id))['accounts']['permissionList'];
        $this->assertTrue(collect($list)->firstWhere('id', (string) User::PERM_EDIT_KB)['defaultAllowed']);
        $this->assertFalse(collect($list)->firstWhere('id', (string) User::PERM_EDIT_SAVED_REPLIES)['defaultAllowed']);
        $this->assertNull($this->accountApi($agent, 'UserAccount/get')['permissionList'], 'Only admins see them.');

        // Allowed though it's the default too; Not Allowed against it; Default.
        $this->changeAccount($this->admin, $agent, ['permissions' => [
            (string) User::PERM_EDIT_KB => true, (string) User::PERM_DELETE_CONVERSATIONS => false, (string) User::PERM_EDIT_SAVED_REPLIES => null,
        ]]);
        $permissions = $agent->fresh()->permissions;
        ksort($permissions);
        $this->assertSame([User::PERM_DELETE_CONVERSATIONS => 0, User::PERM_EDIT_KB => 1], $permissions);
        $agent->refresh();

        $defaults(User::PERM_EDIT_SAVED_REPLIES);
        $this->assertTrue($agent->hasPermission(User::PERM_EDIT_KB));
        $this->assertFalse($agent->hasPermission(User::PERM_DELETE_CONVERSATIONS));
        $this->assertTrue($agent->hasPermission(User::PERM_EDIT_SAVED_REPLIES));

        // Shown as chosen.
        $shown = $this->accountApi($this->admin, 'UserAccount/get', ['ids' => [(string) $agent->id]])['list'][0]['permissions'];
        $this->assertSame([true, false, null], [$shown[User::PERM_EDIT_KB], $shown[User::PERM_DELETE_CONVERSATIONS], $shown[User::PERM_EDIT_SAVED_REPLIES]]);

        // Back to Default.
        $this->changeAccount($this->admin, $agent, ['permissions' => [(string) User::PERM_EDIT_KB => null]]);
        $this->assertFalse($agent->fresh()->hasPermission(User::PERM_EDIT_KB));
    }

    /**
     * "Only assigned tickets" is set on the profile page; changing permissions
     * must not clear it (U3).
     */
    public function testSavingPermissionsKeepsOnlyAssignedRestriction()
    {
        $agent = $this->createUser(['permissions' => [User::PERM_ONLY_ASSIGNED_TICKETS => 1]]);
        $this->mailbox->users()->attach($agent->id);
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email]));
        $unassigned = \App\Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->actingAs($agent)->get('/conversation/'.$unassigned->id.'?folder_id='.$unassigned->folder_id)->assertStatus(403);

        $this->changeAccount($this->admin, $agent, ['permissions' => [(string) User::PERM_DELETE_CONVERSATIONS => true]]);

        $agent = $agent->fresh();
        $this->assertTrue($agent->hasPermission(User::PERM_DELETE_CONVERSATIONS));
        $this->assertTrue($agent->hasPermission(User::PERM_ONLY_ASSIGNED_TICKETS), 'The restriction was lost.');
        \Cache::flush();
        $this->actingAs($agent)->get('/conversation/'.$unassigned->id.'?folder_id='.$unassigned->folder_id)->assertStatus(403);
    }

    public function testNotificationSettingsReplaceSubscriptions()
    {
        $agent = $this->createUser();
        // A module's own medium stays as it is.
        Subscription::insert(['user_id' => $agent->id, 'medium' => Subscription::MEDIUM_MENU, 'event' => Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertNull($this->changePreferences($agent, ['notifications' => [
            'email' => [Subscription::EVENT_NEW_CONVERSATION], 'browser' => [],
        ]]));
        $subscriptions = fn () => Subscription::where('user_id', $agent->id)->orderBy('medium')->get()->map(fn ($s) => [$s->medium, $s->event])->all();
        $this->assertEquals([
            [Subscription::MEDIUM_EMAIL, Subscription::EVENT_NEW_CONVERSATION], [Subscription::MEDIUM_MENU, Subscription::EVENT_NEW_CONVERSATION],
        ], $subscriptions());
        // Saved as it changes: a medium given replaces what it had, the others stay.
        $this->assertNull($this->changePreferences($agent, ['notifications' => ['browser' => [Subscription::EVENT_NEW_CONVERSATION, Subscription::EVENT_USER_REPLIED_TO_MY]]]));
        $this->assertSame(['email' => [Subscription::EVENT_NEW_CONVERSATION], 'browser' => [Subscription::EVENT_NEW_CONVERSATION, Subscription::EVENT_USER_REPLIED_TO_MY]], $this->preferences($agent)['notifications']);
        $this->assertCount(4, $subscriptions());
        // Only the table's events and mediums.
        foreach ([['email' => [99]], ['menu' => []], ['email' => ['1']], ['email' => 1]] as $refused) {
            $this->assertSame(['notifications'], $this->changePreferences($agent, ['notifications' => $refused])['properties'], json_encode($refused));
        }
        $this->assertCount(4, $subscriptions());

        // The page: the table's rows in their groups, its words; no Users level.
        $page = $this->preferencesPage($this->actingAs($agent)->get(route('own.notifications'))->assertDontSee('>Users</h2>', false));
        $this->assertSame([Subscription::EVENT_NEW_CONVERSATION, Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_CONVERSATION_ASSIGNED, Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED], $page['preferences']['choices']['events']['general']);
        $this->assertSame('There is a new conversation', $page['labels']['event_'.Subscription::EVENT_NEW_CONVERSATION]);
        $this->assertSame('Notify me when another '.config('app.name').' user replies or adds a note…', $page['labels']['notify_user']);
        $this->assertSame(asset('img/enable-push.png'), $page['urls']['enablePush']);

        // Nobody sets another person's.
        $this->actingAs($this->admin)->get('/users/notifications/'.$agent->id)->assertForbidden();
    }

    public function testChangeOwnPassword()
    {
        $agent = $this->createUser(['password' => \Hash::make('old-password')]);
        $change = fn ($current, $password, $confirmation = null) => $this->accountApi($agent, 'UserAccount/changePassword', [
            'currentPassword' => $current, 'password' => $password, 'passwordConfirmation' => $confirmation ?? $password,
        ]);

        $this->assertSame(['accountId' => 'helpdesk', 'changed' => false, 'messages' => ['currentPassword' => 'This password is incorrect.']], $change('wrong-password', 'new-password'));
        $this->assertSame(['password'], array_keys($change('old-password', 'new-password', 'other-password')['messages']));
        $this->assertSame(['password'], array_keys($change('old-password', 'short')['messages']));
        $this->assertSame(['currentPassword'], array_keys($change(null, 'new-password')['messages']));
        $this->assertTrue(\Hash::check('old-password', $agent->fresh()->password));
        $this->assertCount(0, $this->sentEmailsTo($agent->email));

        $this->assertSame(['accountId' => 'helpdesk', 'changed' => true, 'messages' => []], $change('old-password', 'new-password'));
        $this->assertTrue(\Hash::check('new-password', $agent->fresh()->password));

        $emails = $this->sentEmailsTo($agent->email);
        $this->assertCount(1, $emails);
        $this->assertSame('Password Changed', $emails[0]->getSubject());

        // The page: Profile beside it.
        $html = $this->actingAs($agent)->get(route('own.password'))->assertOk()->assertSee('data-app-password', false)->getContent();
        $this->assertSame('password', $this->preferencesPage($this->actingAs($agent)->get(route('own.password')))['page']);
        $this->assertStringContainsString('data-app-profile', $html);
    }

    /**
     * These used to declare global functions, so a second call in the same
     * process (e.g. a queue worker) failed with "Cannot redeclare" (U11).
     */
    public function testUserEmailsAndLogsPageWorkRepeatedly()
    {
        $first = $this->createUser();
        $second = $this->createUser();
        foreach ([$first, $second] as $user) {
            // Invites go only to users who haven't set up their account.
            $user->invite_state = User::INVITE_STATE_NOT_INVITED;
            $user->save();
        }

        $first->sendInvite();
        $second->sendInvite();
        $first->sendPasswordChanged();
        $second->sendPasswordChanged();

        $this->assertEquals(
            [\App\SendLog::MAIL_TYPE_INVITE, \App\SendLog::MAIL_TYPE_PASSWORD_CHANGED],
            \App\SendLog::where('email', $first->email)->orderBy('id')->pluck('mail_type')->all()
        );
        $this->actingAs($this->admin)->get('/app-logs/out_emails')->assertStatus(200);
        $this->actingAs($this->admin)->get('/app-logs/out_emails')->assertStatus(200);
    }

    /**
     * The password changed is always one's own: another's current password changes nothing.
     */
    public function testNobodyChangesAnotherUsersPassword()
    {
        $agent = $this->createUser(['password' => \Hash::make('agents-password')]);

        $answer = $this->accountApi($this->admin, 'UserAccount/changePassword', [
            'currentPassword' => 'agents-password', 'password' => 'new-password', 'passwordConfirmation' => 'new-password', 'id' => (string) $agent->id,
        ]);
        $this->assertFalse($answer['changed']);
        $this->assertTrue(\Hash::check('agents-password', $agent->fresh()->password));
        $this->actingAs($this->admin)->get('/users/password/'.$agent->id)->assertForbidden();
    }

    public function testAdminSendsPasswordResetLink()
    {
        $agent = $this->createUser();

        $answer = $this->accountApi($this->admin, 'UserAccount/resetPassword', ['id' => (string) $agent->id]);

        $this->assertSame(['accountId' => 'helpdesk', 'sent' => true, 'message' => 'Password reset email has been sent'], $answer);
        $this->assertTrue(\DB::table('password_resets')->where('email', $agent->email)->exists());
        $emails = $this->sentEmailsTo($agent->email);
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('/password/reset/', $emails[0]->getBody());
    }

    // Deleting.

    public function testDeleteUserUnassignsTheirConversations()
    {
        $agent = $this->createUser(['first_name' => 'Leaving']);
        $this->mailbox->users()->attach($agent->id);
        $this->mailbox->syncPersonalFolders([$agent->id]);
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email]));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        \App\Misc\ConversationActions::changeUser($conversation, $agent->id, $agent, request());
        $email = $agent->email;

        $this->assertNull($this->destroyAccount($this->admin, $agent));

        $agent->refresh();
        $this->assertEquals(User::STATUS_DELETED, $agent->status);
        $this->assertStringStartsWith($email.'_deleted', $agent->email, 'The address is freed for reuse.');
        $this->assertSame(0, $agent->mailboxes()->count());
        $conversation->refresh();
        $this->assertNull($conversation->user_id);
        $this->assertEquals(Folder::TYPE_UNASSIGNED, Folder::find($conversation->folder_id)->type);
        $this->assertEquals(Thread::ACTION_TYPE_USER_CHANGED, $conversation->threads()->orderBy('id', 'desc')->first()->action_type);
    }

    /**
     * Conversations of a deleted user go to the chosen colleague, but only
     * if that colleague can access the mailbox; otherwise they're unassigned (U4).
     */
    public function testDeleteUserReassignsOnlyToUsersWithAccess()
    {
        $leaving = $this->createUser();
        $colleague = $this->createUser();
        $outsider = $this->createUser();
        $this->mailbox->users()->attach([$leaving->id, $colleague->id]);
        $this->mailbox->syncPersonalFolders([$leaving->id, $colleague->id]);
        $conversations = [];
        foreach (['first', 'second'] as $n) {
            $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => $n.'@customer.example.org', 'to' => $this->mailbox->email, 'subject' => $n]));
            $conversation = \App\Conversation::where('mailbox_id', $this->mailbox->id)->where('subject', $n)->first();
            \App\Misc\ConversationActions::changeUser($conversation, $leaving->id, $leaving, request());
            $conversations[] = $conversation;
        }

        $this->destroyAccount($this->admin, $leaving, [(string) $this->mailbox->id => (string) $outsider->id]);
        $this->assertNull($conversations[0]->fresh()->user_id, 'Someone without access to the mailbox must not get its conversations.');
        $this->assertNull($conversations[1]->fresh()->user_id);

        $staying = $this->createUser();
        $this->mailbox->users()->attach($staying->id);
        \App\Misc\ConversationActions::changeUser($conversations[0]->fresh(), $staying->id, $staying, request());
        $this->destroyAccount($this->admin, $staying, [(string) $this->mailbox->id => (string) $colleague->id]);
        $this->assertEquals($colleague->id, $conversations[0]->fresh()->user_id);
    }

    public function testCannotDeleteYourselfAndOnlyAdminsDelete()
    {
        $agent = $this->createUser();
        $manager = $this->createUser(['permissions' => [User::PERM_EDIT_USERS => true]]);

        $this->assertSame('forbidden', $this->destroyAccount($this->admin, $this->admin)['type']);
        $this->assertSame('notFound', $this->destroyAccount($agent, $this->admin)['type'], 'Users don\'t see the admins.');
        $this->assertSame('forbidden', $this->destroyAccount($manager, $agent)['type'], 'Managing users is no deleting them.');
        $this->assertSame(['error' => 'invalidArguments'], $this->accountApi($this->admin, 'UserAccount/set', ['destroy' => [$agent->id]]));

        $this->assertEquals(User::STATUS_ACTIVE, $this->admin->fresh()->status);
        $this->assertEquals(User::STATUS_ACTIVE, $agent->fresh()->status);
    }
}
