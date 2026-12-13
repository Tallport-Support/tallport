<?php

namespace Tests\Feature;

use App\Mailbox;
use App\User;
use Illuminate\Http\UploadedFile;
use Tests\FeatureTestCase;

/**
 * UsersController: profile details (photo, admin-only fields),
 * the permissions and notifications pages of deleted users, invites that
 * can't be sent, and the ajax actions' error answers.
 */
class UsersControllerTest extends FeatureTestCase
{
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function profile(User $user, array $data = [])
    {
        return array_merge([
            'first_name'  => $user->first_name,
            'last_name'   => $user->last_name,
            'email'       => $user->email,
        ], $data);
    }

    /**
     * Sending any email fails, as when the mail server can't be reached.
     */
    protected function failMailSending()
    {
        $failing = new class extends \Symfony\Component\Mailer\Transport\AbstractTransport {
            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException('Connection to the mail server failed');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        };
        // Extenders are kept only while there's no instance.
        \App::forgetInstance('mail.manager');
        \App::forgetInstance('mailer');
        $this->app->extend('mail.manager', function ($manager) use ($failing) {
            return static::captureAllMailDrivers($manager, $failing);
        });
        \Mail::swap(app('mail.manager'));
    }

    // Profile.

    /**
     * An image uploaded (jmap.upload) and given as the photo.
     */
    protected function uploadPhoto(User $user, $contents, $type)
    {
        return $this->actingAs($user)->call('POST', route('jmap.upload', ['accountId' => \App\Jmap\Session::ACCOUNT_ID]), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $contents)
            ->assertCreated()->json('blobId');
    }

    public function testPhotoIsResizedAndSaved()
    {
        $agent = $this->createUser();
        $image = UploadedFile::fake()->image('me.jpg', 400, 300);
        $blob = $this->uploadPhoto($agent, file_get_contents($image->getRealPath()), 'image/jpeg');

        $this->assertNull($this->changeAccount($agent, $agent, ['photoBlobId' => $blob]));

        $photo = $agent->fresh()->photo_url;
        $this->assertStringEndsWith('.jpg', $photo);
        \Storage::disk('local')->assertExists(User::PHOTO_DIRECTORY.'/'.$photo);
        $size = config('app.user_photo_size');
        $this->assertSame([$size, $size], array_slice(getimagesizefromstring(\Storage::disk('local')->get(User::PHOTO_DIRECTORY.'/'.$photo)), 0, 2));
        $this->assertNull(\App\Jmap\Blobs::get($agent, $blob), 'The upload is used up.');
        $this->assertSame($agent->fresh()->getPhotoUrl(false), $this->accountApi($agent, 'UserAccount/get')['list'][0]['photoUrl']);

        // And removed again.
        $this->assertNull($this->changeAccount($agent, $agent, ['photoBlobId' => null]));
        $this->assertSame('', $agent->fresh()->photo_url);
        \Storage::disk('local')->assertMissing(User::PHOTO_DIRECTORY.'/'.$photo);
    }

    public function testBrokenImageIsRejected()
    {
        $agent = $this->createUser();

        $broken = $this->changeAccount($agent, $agent, ['photoBlobId' => $this->uploadPhoto($agent, 'GIF89a', 'image/gif')]);
        $this->assertSame(['invalidProperties', ['photoBlobId']], [$broken['type'], $broken['properties']]);
        $text = $this->changeAccount($agent, $agent, ['photoBlobId' => $this->uploadPhoto($agent, 'Not an image', 'image/png')]);
        $this->assertSame('The Photo must be a file of type: jpeg, png, jpg, gif.', $text['messages']['photoBlobId']);
        $this->assertSame(['photoBlobId'], $this->changeAccount($agent, $agent, ['photoBlobId' => 'unknown'])['properties']);

        $this->assertNull($agent->fresh()->photo_url);
    }

    /**
     * Each field is checked and saved on its own: one that fails shows why and isn't saved, and
     * leaves the rest as they were (U7).
     */
    public function testAnInvalidFieldIsNotSaved()
    {
        $agent = $this->createUser(['first_name' => 'Robin']);

        $refused = $this->changeAccount($agent, $agent, ['firstName' => '', 'jobTitle' => 'Support lead']);
        $this->assertSame(['firstName'], $refused['properties']);
        $this->assertSame('The first name field is required.', $refused['messages']['firstName']);
        $this->assertNull($agent->fresh()->job_title, 'A change is saved whole or not at all.');
        $this->assertNull($this->changeAccount($agent, $agent, ['jobTitle' => 'Support lead']));

        $agent->refresh();
        $this->assertSame('Robin', $agent->first_name);
        $this->assertSame('Support lead', $agent->job_title);
    }

    public function testEmailOfAMailboxIsRefused()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([], ['email' => 'support@example.org']);

        $this->assertSame(['email'], $this->changeAccount($this->admin, $agent, ['email' => $mailbox->email])['properties']);

        $this->assertNotSame('support@example.org', $agent->fresh()->email);
    }

    /**
     * Language, timezone and time format are the user's own preferences (users/preferences);
     * password and type aren't the profile's either: it has no such properties.
     */
    public function testOnlyTheProfilesFieldsCanBeSet()
    {
        $other = $this->createUser(['locale' => 'nl']);

        foreach (['locale' => 'de', 'timezone' => 'UTC', 'timeFormat' => User::TIME_FORMAT_12, 'password' => 'new-password', 'type' => 99] as $property => $value) {
            $refused = $this->changeAccount($this->admin, $other, [$property => $value]);
            $this->assertSame(['invalidProperties', [$property]], [$refused['type'], $refused['properties']], $property);
        }
        $this->assertSame('invalidProperties', $this->changeAccount($this->admin, $other, [])['type']);
        $this->assertSame('nl', $other->fresh()->locale);
    }

    public function testAdminRestrictsUserToAssignedConversations()
    {
        $agent = $this->createUser();

        $this->assertNull($this->changeAccount($this->admin, $agent, ['onlyAssigned' => true]));
        $this->assertTrue($agent->fresh()->canSeeOnlyAssignedConversations());

        // The user can't lift it.
        $this->assertSame('forbidden', $this->changeAccount($agent->fresh(), $agent->fresh(), ['onlyAssigned' => false])['type']);
        $this->assertTrue($agent->fresh()->canSeeOnlyAssignedConversations());

        $this->changeAccount($this->admin, $agent->fresh(), ['onlyAssigned' => false]);
        $this->assertFalse($agent->fresh()->canSeeOnlyAssignedConversations());
    }

    // Deleted users' pages.

    public function testDeletedUsersPagesAreGone()
    {
        $agent = $this->createUser();
        $this->assertNull($this->destroyAccount($this->admin, $agent));
        $this->assertTrue($agent->fresh()->isDeleted());

        $this->actingAs($this->admin)->get('/users/profile/'.$agent->id)->assertStatus(404);
        $this->actingAs($this->admin)->get('/users/permissions/'.$agent->id)->assertStatus(404);
        $this->actingAs($this->admin)->get('/users/notifications/'.$agent->id)->assertStatus(403);
        $this->assertNotContains((string) $agent->id, array_column($this->accountApi($this->admin, 'UserAccount/get')['list'], 'id'));
    }

    public function testPermissionsPage()
    {
        $agent = $this->createUser(['first_name' => 'Robin']);
        $billing = $this->createMailbox([$agent], ['name' => 'Billing']);
        $this->createMailbox([], ['name' => 'Sales']);

        $page = $this->usersPage($this->actingAs($this->admin)->get('/users/permissions/'.$agent->id));
        $this->assertSame(['Billing', 'Sales'], array_column($page['mailboxes']['list'], 'name'));
        $this->assertSame([(string) $billing->id], collect($page['accounts']['list'])->firstWhere('id', (string) $agent->id)['mailboxIds']);

        $this->assertSame('forbidden', $this->changeAccount($agent, $agent, ['mailboxIds' => []])['type']);
        $this->assertSame(['Billing'], $agent->mailboxes()->pluck('name')->all());
    }

    // Invites and password resets.

    public function testInviteThatCantBeSentIsReported()
    {
        $this->failMailSending();

        [$id, $answer] = $this->createAccount($this->admin, [
            'firstName'  => 'Invited',
            'email'      => 'invited@example.org',
            'role'       => 'user',
            'sendInvite' => true,
        ]);
        $this->assertSame('Connection to the mail server failed — Check mail settings in "Manage » Settings » Mail Settings"', $answer['created']['new']['inviteError']);

        // The user exists; the invite can be sent again later.
        $invited = User::where('email', 'invited@example.org')->first();
        $this->assertSame((string) $invited->id, $id);
        $answer = $this->accountApi($this->admin, 'UserAccount/sendInvite', ['id' => $id]);
        $this->assertFalse($answer['sent']);
        $this->assertSame('Connection to the mail server failed — Check mail settings in "Manage » Settings » Mail Settings"', $answer['message']);
    }

    public function testInviteAndResetErrors()
    {
        $agent = $this->createUser();

        foreach (['UserAccount/sendInvite', 'UserAccount/resetPassword'] as $method) {
            $this->assertSame(['error' => 'invalidArguments'], $this->accountApi($this->admin, $method), $method);
            $this->assertSame(['error' => 'invalidArguments'], $this->accountApi($this->admin, $method, ['id' => '999999']), $method);
            $this->assertSame(['error' => 'invalidArguments'], $this->accountApi($this->admin, $method, ['id' => $agent->id]), $method.': an id is a string.');
        }
        $this->assertSame(['error' => 'forbidden'], $this->accountApi($agent, 'UserAccount/resetPassword', ['id' => (string) $agent->id]));
        $this->assertCount(0, $this->sentEmailsTo($agent->email));
    }

    public function testResetLinkThatCantBeSentIsAnError()
    {
        $agent = $this->createUser();
        $this->failMailSending();

        $answer = $this->accountApi($this->admin, 'UserAccount/resetPassword', ['id' => (string) $agent->id]);

        $this->assertFalse($answer['sent']);
        $this->assertStringContainsString('Connection to the mail server failed', $answer['message']);
    }

    // Deleting.

    public function testDeleteOfUnknownUser()
    {
        $this->assertSame(['type' => 'notFound'], $this->accountApi($this->admin, 'UserAccount/set', ['destroy' => ['999999']])['notDestroyed']['999999']);
        $this->assertSame(['error' => 'invalidArguments'], $this->accountApi($this->admin, 'UserAccount/set', ['destroy' => ['1'], 'onDestroyAssign' => ['1' => 'anyone']]));
    }

    // Own pages.

    /**
     * Preferences are always one's own: there is no other person's to name.
     */
    public function testOnlyOwnPreferencesCanBeSaved()
    {
        $agent = $this->createUser();

        $this->actingAs($this->admin)->get('/users/preferences/'.$agent->id)->assertStatus(403);
        $answer = $this->preferencesApi($this->admin, 'Preferences/set', ['update' => [(string) $agent->id => ['stayInConversation' => true]]]);
        $this->assertSame('notFound', $answer['notUpdated'][(string) $agent->id]['type']);
        $this->assertFalse($agent->fresh()->stay_in_conversation);
    }

    public function testNewPasswordMustDiffer()
    {
        $agent = $this->createUser(['password' => \Hash::make('old-password')]);

        $answer = $this->accountApi($agent, 'UserAccount/changePassword', ['currentPassword' => 'old-password', 'password' => 'old-password', 'passwordConfirmation' => 'old-password']);
        $this->assertSame(['password' => 'The new password is the same as the old password.'], $answer['messages']);

        $this->assertCount(0, $this->sentEmailsTo($agent->email));
    }
}
