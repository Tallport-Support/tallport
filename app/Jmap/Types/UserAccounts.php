<?php

namespace App\Jmap\Types;

use App\Auth\PasswordConfirmation;
use App\Jmap\Blobs;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * Accounts as Settings › Users and one's own Profile show them (js/app/accounts.js): who the person
 * is, the account (role, sign-in, invite, limits), for admins the mailboxes they open and their own
 * permissions, and what the signed-in user may do with it (myRights). Everyone gets their own;
 * those who manage users get the others (admins everyone, the Edit Users permission users only).
 * UserAccount/set creates, changes and deletes them; sendInvite and resetPassword email the person.
 */
class UserAccounts extends Type
{
    const PROPERTIES = [
        'id', 'firstName', 'lastName', 'name', 'initials', 'email', 'emails', 'jobTitle', 'phone', 'photoUrl', 'isYou',
        'role', 'disabled', 'invite', 'onlyAssigned', 'aiDraftsPerDay', 'mailboxIds', 'permissions', 'myRights',
    ];

    /**
     * What a patch changes, and the column it's checked as (the old form's names, for the same messages).
     */
    const PATCH = [
        'firstName' => 'first_name', 'lastName' => 'last_name', 'email' => 'email', 'emails' => 'emails', 'jobTitle' => 'job_title',
        'phone' => 'phone', 'photoBlobId' => 'photo', 'role' => 'role', 'disabled' => 'disabled', 'onlyAssigned' => 'only_assigned',
        'aiDraftsPerDay' => 'ai_drafts_per_day', 'mailboxIds' => 'mailboxes', 'permissions' => 'permissions',
    ];

    /**
     * What each person sets for themselves only (their own Profile).
     */
    const OWN_ONLY = ['emails', 'jobTitle', 'phone', 'photoBlobId'];

    /**
     * What only admins change.
     */
    const ADMIN_ONLY = ['email', 'role', 'disabled', 'onlyAssigned', 'aiDraftsPerDay', 'mailboxIds', 'permissions'];

    /**
     * What an admin changes on any account, another admin's too.
     */
    const ANY_ACCOUNT = ['mailboxIds', 'permissions'];

    const CREATE = ['firstName', 'lastName', 'email', 'role', 'mailboxIds', 'password', 'sendInvite'];

    const INVITE = [User::INVITE_STATE_ACTIVATED => 'activated', User::INVITE_STATE_SENT => 'sent', User::INVITE_STATE_NOT_INVITED => 'notInvited'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $query = User::nonDeleted();
        if ($ids !== null) {
            $query->whereIn('id', array_filter($ids, 'ctype_digit') ?: [0]);
        }
        $objects = [];
        foreach (User::sortUsers($query->get()) as $user) {
            if ($this->visible($user)) {
                $objects[$user->id] = $this->object($user);
            }
        }
        $response = $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
        // What the permissions are and allow by default (Settings › General), for admins.
        $response['permissionList'] = $this->user->isAdmin() ? array_map(fn ($id) => [
            'id' => (string) $id, 'name' => User::getUserPermissionName($id), 'defaultAllowed' => in_array($id, User::getGlobalUserPermissions()),
        ], User::getUserPermissionsList()) : null;
        // The limit of AI drafts for those without their own (the AI settings).
        $response['aiDraftsPerDay'] = \App\Ai\Settings::draftsPerDay(null);

        return $response;
    }

    public function set(array $arguments)
    {
        foreach (['create', 'update', 'onDestroyAssign'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || ($arguments[$name] && array_is_list($arguments[$name])))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        // Whom the deleted users' conversations go to, by mailbox (null or none: nobody).
        $assign = $arguments['onDestroyAssign'] ?? [];
        if (array_filter($assign, fn ($id) => $id !== null && !(is_string($id) && ctype_digit($id)))) {
            throw new MethodError('invalidArguments', 'onDestroyAssign is {mailboxId: userId or null}.');
        }

        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];
        foreach ($arguments['create'] ?? [] as $creation_id => $properties) {
            try {
                $response['created'][$creation_id] = $this->create(is_array($properties) ? $properties : []);
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach ($arguments['update'] ?? [] as $id => $patch) {
            $id = (string) $id;
            try {
                $this->update($this->find($id), is_array($patch) ? $patch : []);
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }
        foreach ($destroy as $id) {
            try {
                $user = $this->find($id);
                if ($user->id == $this->user->id || !$this->user->can('delete', $user)) {
                    throw new SetError('forbidden', __('Not enough permissions'));
                }
                $user->deleteUser($this->user, array_map(fn ($user_id) => $user_id === null ? -1 : (int) $user_id, $assign));
                $response['destroyed'][] = $id;
            } catch (SetError $e) {
                $response['notDestroyed'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Emails the person an invite to set up their account (again).
     */
    public function sendInvite(array $arguments)
    {
        $user = $this->emailed($arguments);
        if ($user->invite_state == User::INVITE_STATE_ACTIVATED) {
            return $this->sent(false, __('User already accepted invitation'));
        }
        try {
            $user->sendInvite(true);
        } catch (\Exception $e) {
            // Admins see what went wrong.
            return $this->sent(false, $e->getMessage().' — '.__('Check mail settings in "Manage » Settings » Mail Settings"'));
        }

        return $this->sent(true, '');
    }

    /**
     * Emails the person a link to set a new password.
     */
    public function resetPassword(array $arguments)
    {
        $user = $this->emailed($arguments);
        try {
            $sent = Password::broker()->sendResetLink(['id' => $user->id]) == Password::RESET_LINK_SENT;
        } catch (\Exception $e) {
            return $this->sent(false, $e->getMessage().' — '.__('Check mail settings in "Manage » Settings » Mail Settings"'));
        }

        return $this->sent($sent, $sent ? __('Password reset email has been sent') : __('Error occurred. Please try again later.'));
    }

    /**
     * Changes the signed-in user's own password: the current one goes with the new one, typed
     * twice. Answers whether it changed, and otherwise why ({argument: message}).
     */
    /**
     * The user's password, asked for again before security settings and API keys
     * (App\Auth\PasswordConfirmation): {confirmed, messages}; five tries a minute.
     */
    public function confirmPassword(array $arguments)
    {
        $key = 'password-gate:'.$this->user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return ['accountId' => Session::ACCOUNT_ID, 'confirmed' => false, 'messages' => [
                'password' => __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
            ]];
        }
        if (!is_string($arguments['password'] ?? null) || !Hash::check($arguments['password'], $this->user->password)) {
            RateLimiter::hit($key, 60);

            return ['accountId' => Session::ACCOUNT_ID, 'confirmed' => false, 'messages' => ['password' => __('The provided password was incorrect.')]];
        }
        RateLimiter::clear($key);
        PasswordConfirmation::mark();

        return ['accountId' => Session::ACCOUNT_ID, 'confirmed' => true, 'messages' => []];
    }

    public function changePassword(array $arguments)
    {
        $user = $this->user;
        $given = [
            'currentPassword'       => $arguments['currentPassword'] ?? null,
            'password'              => $arguments['password'] ?? null,
            'password_confirmation' => $arguments['passwordConfirmation'] ?? null,
        ];
        $validator = Validator::make($given, [
            'currentPassword' => 'required|string',
            'password'        => 'required|string|min:8|confirmed',
        ], [], ['currentPassword' => __('Current Password'), 'password' => __('New Password')]);
        $validator->after(function ($validator) use ($user, $given) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if (!Hash::check($given['currentPassword'], $user->password)) {
                $validator->errors()->add('currentPassword', __('This password is incorrect.'));
            } elseif (Hash::check($given['password'], $user->password)) {
                $validator->errors()->add('password', __('The new password is the same as the old password.'));
            }
        });
        if ($validator->fails()) {
            return ['accountId' => Session::ACCOUNT_ID, 'changed' => false, 'messages' => array_map(fn ($errors) => $errors[0], $validator->errors()->toArray())];
        }

        $user->password = bcrypt($given['password']);
        $user->save();
        $user->sendPasswordChanged();

        return ['accountId' => Session::ACCOUNT_ID, 'changed' => true, 'messages' => []];
    }

    /**
     * Whether the signed-in user sees the account: their own, or one they manage.
     */
    protected function visible(User $user)
    {
        return $user->id == $this->user->id || $this->user->isAdmin() || ($this->user->can('create', User::class) && !$user->isAdmin());
    }

    protected function find($id)
    {
        $user = ctype_digit((string) $id) ? User::find((int) $id) : null;
        if (!$user || $user->isDeleted() || !$this->visible($user)) {
            throw new SetError('notFound');
        }

        return $user;
    }

    protected function object(User $user)
    {
        $admin = $this->user->isAdmin();
        $may_change = $this->user->can('update', $user);

        return [
            'id'             => (string) $user->id,
            'firstName'      => (string) $user->first_name,
            'lastName'       => (string) $user->last_name,
            'name'           => (string) $user->getFullName(),
            'initials'       => (string) $user->getInitials(),
            'email'          => (string) $user->email,
            'emails'         => (string) $user->emails,
            'jobTitle'       => (string) $user->job_title,
            'phone'          => (string) $user->phone,
            'photoUrl'       => $user->getPhotoUrl(false) ?: null,
            'isYou'          => $user->id == $this->user->id,
            'role'           => $user->isAdmin() ? 'admin' : 'user',
            'disabled'       => $user->status == User::STATUS_DISABLED,
            'invite'         => self::INVITE[$user->invite_state] ?? 'activated',
            'onlyAssigned'   => $user->hasPermission(User::PERM_ONLY_ASSIGNED_TICKETS),
            'aiDraftsPerDay' => $user->ai_drafts_per_day === null ? null : (int) $user->ai_drafts_per_day,
            // For admins: the mailboxes they open, and their own permissions (null: the default).
            'mailboxIds'     => $admin ? $user->mailboxes()->pluck('mailboxes.id')->map(fn ($id) => (string) $id)->values()->all() : null,
            'permissions'    => $admin ? $this->permissions($user) : null,
            'myRights'       => [
                // The name; an admin's account is changed by those who outrank its admin (User::outranks()).
                'mayChange'        => $may_change,
                // Seeing the account's settings, mailboxes and permissions.
                'mayManage'        => $admin,
                // The email, role, sign-in and limits, the invite and the password reset, deleting.
                'mayChangeAccount' => $admin && $may_change,
            ],
        ];
    }

    protected function permissions(User $user)
    {
        $permissions = [];
        foreach (User::getUserPermissionsList() as $id) {
            $own = $user->permissions[$id] ?? null;
            $permissions[(string) $id] = $own === null ? null : (bool) $own;
        }

        return $permissions;
    }

    protected function create(array $properties)
    {
        if (!$this->user->can('create', User::class)) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
        if ($unknown = array_diff(array_keys($properties), self::CREATE)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values($unknown));
        }
        $invite = !empty($properties['sendInvite']);
        $data = [
            'first_name' => $properties['firstName'] ?? null,
            'last_name'  => $properties['lastName'] ?? null,
            'email'      => $properties['email'] ?? null,
            'role'       => ($properties['role'] ?? 'user') == 'admin' ? User::ROLE_ADMIN : User::ROLE_USER,
            'password'   => $invite ? null : ($properties['password'] ?? null),
            'mailboxes'  => $properties['mailboxIds'] ?? [],
        ];
        $rules = [
            'first_name' => 'required|string|max:20',
            'last_name'  => 'nullable|string|max:30',
            'email'      => 'required|string|email|max:100|unique:users',
            'mailboxes'  => 'array',
        ];
        if (!$invite) {
            $rules['password'] = 'required|string|min:8|max:255';
        }
        $validator = Validator::make($data, $rules);
        $messages = $validator->fails() ? array_map(fn ($errors) => $errors[0], $validator->errors()->toArray()) : [];
        if (!isset($messages['email']) && User::mailboxEmailExists((string) $data['email'])) {
            $messages['email'] = __('There is a mailbox with such email. Users and mailboxes can not have the same email addresses.');
        }
        if ($messages) {
            throw $this->invalid($messages);
        }

        $user = User::create([
            'first_name' => $data['first_name'],
            'last_name'  => $data['last_name'] ?? '',
            'email'      => $data['email'],
            // Before the invite: a random one.
            'password'   => $invite ? User::generateRandomPassword() : $data['password'],
        ]);
        $user->role = $this->user->can('changeRole', $user) ? $data['role'] : User::ROLE_USER;
        $user->timezone = config('app.timezone') ?: User::DEFAULT_TIMEZONE;
        // Modules see the new user as the form used to send it.
        $user = \Eventy::filter('user.create_save', $user, Request::create('', 'POST', [
            'first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'email' => $data['email'], 'role' => $data['role'],
            'mailboxes' => $data['mailboxes'], 'send_invite' => $invite ? 1 : null,
        ]));
        $user->save();

        $mailbox_ids = Mailbox::whereIn('id', array_map('intval', (array) $data['mailboxes']))->pluck('id')->all();
        if (!$this->user->isAdmin()) {
            // Only mailboxes the creator opens (GHSA-w36p-9vhj-x273).
            $mailbox_ids = array_values(array_intersect($mailbox_ids, $this->user->mailboxesIdsCanView()));
        }
        $user->mailboxes()->sync($mailbox_ids);
        $user->syncPersonalFolders($mailbox_ids);

        $invite_error = null;
        if ($invite) {
            try {
                $user->sendInvite(true);
            } catch (\Exception $e) {
                $invite_error = $e->getMessage().' — '.__('Check mail settings in "Manage » Settings » Mail Settings"');
            }
        }

        return ['id' => (string) $user->id, 'inviteError' => $invite_error];
    }

    /**
     * Changes an account: only what the signed-in user may change, checked as the old form was.
     */
    protected function update(User $user, array $patch)
    {
        if (!$patch || ($unknown = array_diff(array_keys($patch), array_keys(self::PATCH)))) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values($unknown ?? []));
        }
        $oneself = $user->id == $this->user->id;
        foreach (array_keys($patch) as $property) {
            $allowed = in_array($property, self::ANY_ACCOUNT) || $oneself || $this->user->can('update', $user);
            if (!$allowed || (in_array($property, self::OWN_ONLY) && !$oneself) || (in_array($property, self::ADMIN_ONLY) && !$this->user->isAdmin())) {
                throw new SetError('forbidden', __('Not enough permissions'), [$property]);
            }
            // Nobody locks themselves out, so an active admin always remains.
            if ($oneself && in_array($property, ['role', 'disabled'])) {
                throw $this->invalid([$property => $property == 'role' ? __('You can\'t change your own role.') : __('You can\'t turn off your own sign-in.')], 'forbidden');
            }
        }

        $values = [];
        foreach ($patch as $property => $value) {
            $values[self::PATCH[$property]] = $value;
        }
        $validator = Validator::make($values, array_intersect_key([
            'first_name'        => 'required|string|max:20',
            'last_name'         => 'nullable|string|max:30',
            'email'             => 'required|string|email|max:100|unique:users,email,'.$user->id,
            'emails'            => 'nullable|string',
            'job_title'         => 'nullable|string|max:100',
            'phone'             => 'nullable|string|max:60',
            'photo'             => 'nullable|string',
            'role'              => 'required|in:admin,user',
            'disabled'          => 'required|boolean:strict',
            'only_assigned'     => 'required|boolean:strict',
            'ai_drafts_per_day' => 'nullable|integer|min:0|max:10000',
            'mailboxes'         => 'present|array|list',
            'mailboxes.*'       => 'string',
            'permissions'       => 'required|array',
        ], $values + ['mailboxes.*' => null]));
        $messages = $validator->fails() ? array_map(fn ($errors) => $errors[0], $validator->errors()->toArray()) : [];
        if (isset($values['email']) && !isset($messages['email']) && User::mailboxEmailExists($values['email'])) {
            $messages['email'] = __('There is a mailbox with such email. Users and mailboxes can not have the same email addresses.');
        }
        if ($messages) {
            throw $this->invalid($messages);
        }

        foreach ($patch as $property => $value) {
            switch ($property) {
                case 'role':
                    $user->role = $value == 'admin' ? User::ROLE_ADMIN : User::ROLE_USER;
                    break;
                case 'disabled':
                    $user->status = $value ? User::STATUS_DISABLED : User::STATUS_ACTIVE;
                    break;
                case 'onlyAssigned':
                    if (!$user->isAdmin()) {
                        $value ? $user->addPermission(User::PERM_ONLY_ASSIGNED_TICKETS, false) : $user->removePermission(User::PERM_ONLY_ASSIGNED_TICKETS, false);
                    }
                    break;
                case 'aiDraftsPerDay':
                    $user->ai_drafts_per_day = $value === null || $value === '' ? null : (int) $value;
                    break;
                case 'photoBlobId':
                    $value === null ? $user->removePhoto() : $this->savePhoto($user, $value);
                    break;
                case 'mailboxIds':
                    $this->saveMailboxes($user, $value);
                    break;
                case 'permissions':
                    $this->savePermissions($user, $value);
                    break;
                default:
                    $user->setData([self::PATCH[$property] => (string) $value]);
            }
        }

        if (array_diff(array_keys($patch), self::ANY_ACCOUNT)) {
            // Modules see the profile as the form used to send it.
            $user = \Eventy::filter('user.save_profile', $user, Request::create('', 'POST', [
                'first_name' => (string) $user->first_name, 'last_name' => (string) $user->last_name, 'email' => $user->email, 'emails' => (string) $user->emails,
                'job_title' => (string) $user->job_title, 'phone' => (string) $user->phone, 'role' => $user->role, 'disabled' => $user->status == User::STATUS_DISABLED ? User::STATUS_DISABLED : null,
                'only_assigned_tickets' => $user->hasPermission(User::PERM_ONLY_ASSIGNED_TICKETS) ? 1 : null, 'ai_drafts_per_day' => $user->ai_drafts_per_day,
            ]));
        }
        $user->save();
    }

    protected function savePhoto(User $user, $blob_id)
    {
        $contents = Blobs::get($this->user, $blob_id);
        if ($contents === null) {
            throw $this->invalid(['photo' => __('Error occurred processing the image. Make sure that PHP GD extension is enabled.')], 'invalidProperties', 'photoBlobId');
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/gif'])) {
            throw $this->invalid(['photo' => __('validation.mimes', ['attribute' => __('Photo'), 'values' => 'jpeg, png, jpg, gif'])], 'invalidProperties', 'photoBlobId');
        }
        $path = tempnam(sys_get_temp_dir(), 'photo');
        try {
            file_put_contents($path, $contents);
            $photo_url = $user->savePhoto($path, $type);
        } finally {
            @unlink($path);
        }
        if (!$photo_url) {
            throw $this->invalid(['photo' => __('Error occurred processing the image. Make sure that PHP GD extension is enabled.')], 'invalidProperties', 'photoBlobId');
        }
        Blobs::delete($this->user, $blob_id);
        $user->photo_url = $photo_url;
    }

    protected function saveMailboxes(User $user, array $mailbox_ids)
    {
        $ids = Mailbox::whereIn('id', array_map('intval', $mailbox_ids))->pluck('id')->all();
        $current = $user->mailboxes()->pluck('mailboxes.id')->all();
        // Only what changed: the other mailboxes keep their settings for the user (mailbox_user).
        if ($removed = array_diff($current, $ids)) {
            $user->mailboxes()->detach($removed);
        }
        if ($added = array_diff($ids, $current)) {
            $user->mailboxes()->attach($added);
        }
        $user->syncPersonalFolders($ids);
    }

    /**
     * Each permission given: Allowed (true) and Not Allowed (false) are the user's own; null follows the
     * default (Settings › General).
     */
    protected function savePermissions(User $user, array $changes)
    {
        $permissions = $user->permissions ?: [];
        foreach ($changes as $id => $value) {
            if (!in_array((int) $id, User::getUserPermissionsList()) || !in_array($value, [true, false, null], true)) {
                throw new SetError('invalidProperties', 'permissions is {permissionId: true, false or null}.', ['permissions']);
            }
            if ($value === null) {
                unset($permissions[(int) $id]);
            } else {
                $permissions[(int) $id] = (int) $value;
            }
        }
        $user->permissions = $permissions;
    }

    /**
     * Properties refused, each with why ([column => message]), named as the API names them.
     */
    protected function invalid(array $messages, $type = 'invalidProperties', $property = null)
    {
        $names = array_flip(self::PATCH);
        $by_property = [];
        foreach ($messages as $column => $message) {
            $by_property[$property ?? $names[$column] ?? $column] = $message;
        }

        return new SetError($type, implode(' ', $by_property), array_keys($by_property), $by_property);
    }

    /**
     * The person an email goes to (sendInvite, resetPassword): an active account the signed-in admin
     * outranks.
     */
    protected function emailed(array $arguments)
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', 'Only admins email people their sign-in.');
        }
        $id = $arguments['id'] ?? null;
        $user = is_string($id) && ctype_digit($id) ? User::find((int) $id) : null;
        if (!$user || $user->isDeleted()) {
            throw new MethodError('invalidArguments', __('User not found'));
        }
        if (!$user->isActive()) {
            throw new MethodError('forbidden', __('The user is disabled or deleted.'));
        }
        if (!$this->user->outranks($user)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $user;
    }

    protected function sent($ok, $message)
    {
        return ['accountId' => Session::ACCOUNT_ID, 'sent' => $ok, 'message' => $message];
    }
}
