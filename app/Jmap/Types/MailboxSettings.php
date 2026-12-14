<?php

namespace App\Jmap\Types;

use App\Jmap\Blobs;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\MailboxUser;
use App\Misc\ChatConversations;
use App\Misc\MailboxSettings as Pages;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A mailbox's settings as its pages show them (js/app/mailboxsettings.js), by the mailbox's ID: the
 * pages the user may open (pages, in order with their current values; modulePages, modules' links),
 * General (name, isArchived, accent, photoUrl, defaultAssignee, undoSeconds, chatStartNew,
 * chatReopenDays), Permissions (access: the users who open it, admins aside; people: everyone's
 * hideFromAssign and permissions in it) and what the user may change (myRights). What the user may
 * not open is null; with them, the choices General offers (choices: undoSeconds, accents).
 * MailboxSettings/set changes General and Permissions.
 */
class MailboxSettings extends Type
{
    const PROPERTIES = [
        'id', 'name', 'slug', 'pages', 'modulePages', 'isArchived', 'accent', 'photoUrl', 'defaultAssignee', 'undoSeconds',
        'chatStartNew', 'chatReopenDays', 'access', 'people', 'permissionList', 'myRights',
    ];

    const ASSIGNEE = [
        Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT        => 'keepCurrent',
        Mailbox::TICKET_ASSIGNEE_ANYONE              => 'anyone',
        Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED => 'replyingIfUnassigned',
        Mailbox::TICKET_ASSIGNEE_REPLYING            => 'replying',
    ];

    /**
     * General's properties, and the form's names they're checked as (for the same messages).
     */
    const GENERAL = [
        'name' => 'name', 'isArchived' => 'state', 'accent' => 'accent', 'photoBlobId' => 'photo', 'defaultAssignee' => 'ticket_assignee',
        'undoSeconds' => 'undo_seconds', 'chatStartNew' => 'chat_start_new', 'chatReopenDays' => 'chat_reopen_days',
    ];

    /**
     * What only admins change.
     */
    const ADMIN_ONLY = ['name', 'isArchived'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $mailbox) {
            $pages = $this->pages($mailbox);
            if ($pages) {
                $objects[$mailbox->id] = $this->object($mailbox, $pages, $properties ?? self::PROPERTIES);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16))
            + ['choices' => ['undoSeconds' => Mailbox::UNDO_CHOICES, 'accents' => \FruitUI\Fruit::ACCENTS]];
    }

    public function set(array $arguments)
    {
        if (isset($arguments['update']) && (!is_array($arguments['update']) || ($arguments['update'] && array_is_list($arguments['update'])))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $update = $arguments['update'] ?? [];
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];
        foreach (array_keys($arguments['create'] ?? []) as $creation_id) {
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox is created with Mailbox/set.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'A mailbox is deleted with Mailbox/set.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->pages($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_diff(array_keys($patch), array_merge(array_keys(self::GENERAL), ['access', 'people']))) {
                    throw new SetError('invalidProperties', 'Unknown properties.', array_keys((array) $patch));
                }
                $general = array_intersect_key($patch, self::GENERAL);
                if ($general) {
                    $this->saveGeneral($mailbox, $general);
                }
                if (array_key_exists('access', $patch) || array_key_exists('people', $patch)) {
                    $this->savePermissions($mailbox, $patch);
                }
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * The pages the user may open, General first (none: the mailbox's settings aren't theirs).
     */
    protected function pages(Mailbox $mailbox)
    {
        $pages = Pages::pages($mailbox, $this->user);
        if (Pages::canOpenMailbox($mailbox, $this->user)) {
            array_unshift($pages, ['id' => 'mailboxes.general', 'label' => __('General'), 'url' => route('mailboxes.general', ['id' => $mailbox->getSlug()]), 'value' => null, 'problem' => false, 'group' => null]);
        }

        return array_map(fn ($page) => array_intersect_key($page, array_flip(['id', 'label', 'url', 'value', 'problem', 'group'])), $pages);
    }

    /**
     * The mailbox's settings, only the properties asked for (the list of its pages needs few).
     */
    protected function object(Mailbox $mailbox, array $pages, array $properties)
    {
        $general = $this->user->can('updateSettings', $mailbox);
        $permissions = $this->user->can('updatePermissions', $mailbox);
        $values = [
            'id'              => fn () => (string) $mailbox->id,
            'name'            => fn () => (string) $mailbox->name,
            'slug'            => fn () => $mailbox->getSlug(),
            'pages'           => fn () => $pages,
            'modulePages'     => fn () => array_map(fn ($link) => ['label' => $link['label'], 'url' => $link['url']], Pages::moduleLinks($mailbox)),
            'isArchived'      => fn () => $mailbox->isArchived(),
            'accent'          => fn () => $mailbox->accent ?: 'blue',
            'photoUrl'        => fn () => $general ? ($mailbox->getPhotoUrl() ?: null) : null,
            'defaultAssignee' => fn () => $general ? (self::ASSIGNEE[(int) $mailbox->ticket_assignee] ?? 'keepCurrent') : null,
            'undoSeconds'     => fn () => $general ? $mailbox->undoSeconds() : null,
            'chatStartNew'    => fn () => $general ? (bool) $mailbox->getMeta('chat_start_new') : null,
            'chatReopenDays'  => fn () => $general ? ChatConversations::reopenDays($mailbox) : null,
            'access'          => fn () => $permissions ? $this->accessIds($mailbox) : null,
            'people'          => fn () => $permissions ? $this->people($mailbox) : null,
            'permissionList'  => fn () => $permissions ? array_map(fn ($perm) => ['id' => $perm, 'name' => Mailbox::getAccessPermissionName($perm)], Mailbox::$access_permissions) : null,
            'myRights'        => fn () => [
                'mayChangeGeneral'        => $general,
                'mayRename'               => $general && $this->user->isAdmin(),
                'mayChangePermissions'    => $permissions,
                'mayChangeOwnPermissions' => $this->user->isAdmin(),
            ],
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * Who opens the mailbox, admins aside (they open all).
     */
    protected function accessIds(Mailbox $mailbox)
    {
        return $mailbox->users()->where('role', '!=', User::ROLE_ADMIN)->pluck('users.id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * Everyone, with whether they're hidden from its Assign list and their permissions in it (admins: all).
     */
    protected function people(Mailbox $mailbox)
    {
        $settings = MailboxUser::where('mailbox_id', $mailbox->id)->get()->keyBy('user_id');
        $people = [];
        foreach (User::sortUsers(User::nonDeleted()->get()) as $user) {
            $pivot = $settings[$user->id] ?? null;
            $access = $pivot ? (is_array($pivot->access) ? $pivot->access : json_decode($pivot->access ?? '', true)) : null;
            $people[] = [
                'id'             => (string) $user->id,
                'name'           => $user->getFullName(),
                'isAdmin'        => $user->isAdmin(),
                'isYou'          => $user->id == $this->user->id,
                'hideFromAssign' => (bool) ($pivot->hide ?? false),
                'permissions'    => $user->isAdmin() ? Mailbox::$access_permissions : array_values(array_intersect(Mailbox::$access_permissions, (array) $access)),
            ];
        }

        return $people;
    }

    protected function saveGeneral(Mailbox $mailbox, array $patch)
    {
        if (!$this->user->can('updateSettings', $mailbox) || (!$this->user->isAdmin() && array_intersect_key($patch, array_flip(self::ADMIN_ONLY)))) {
            throw new SetError('forbidden');
        }
        $given = [];
        foreach ($patch as $property => $value) {
            $given[self::GENERAL[$property]] = $value;
        }
        $validator = Validator::make($given, [
            'name'             => 'sometimes|required|string|max:40',
            'state'            => 'sometimes|boolean:strict',
            'accent'           => ['sometimes', 'required', Rule::in(\FruitUI\Fruit::ACCENTS)],
            'photo'            => 'sometimes|nullable|string',
            'ticket_assignee'  => ['sometimes', 'required', Rule::in(self::ASSIGNEE)],
            'undo_seconds'     => ['sometimes', 'required', 'integer', Rule::in(Mailbox::UNDO_CHOICES)],
            'chat_start_new'   => 'sometimes|boolean:strict',
            'chat_reopen_days' => 'sometimes|required|integer|min:1|max:3650',
        ], [], ['name' => __('Mailbox Name'), 'chat_reopen_days' => __('Reopen Window'), 'photo' => __('Image')]);
        if ($validator->fails()) {
            throw $this->invalid($validator->errors()->toArray());
        }

        if (array_key_exists('name', $patch)) {
            $mailbox->name = trim(strip_tags($patch['name']));
        }
        if (array_key_exists('isArchived', $patch)) {
            $mailbox->state = $patch['isArchived'] ? Mailbox::STATE_ARCHIVED : Mailbox::STATE_ACTIVE;
        }
        if (array_key_exists('accent', $patch)) {
            $mailbox->accent = $patch['accent'];
        }
        if (array_key_exists('defaultAssignee', $patch)) {
            $mailbox->ticket_assignee = array_search($patch['defaultAssignee'], self::ASSIGNEE);
        }
        if (array_key_exists('chatStartNew', $patch)) {
            $patch['chatStartNew'] ? $mailbox->setMetaParam('chat_start_new', true) : $mailbox->removeMetaParam('chat_start_new');
        }
        if (array_key_exists('chatReopenDays', $patch)) {
            $mailbox->setMetaParam('chat_reopen_days', (int) $patch['chatReopenDays']);
        }
        if (array_key_exists('undoSeconds', $patch)) {
            $mailbox->setMetaParam('undo_seconds', (int) $patch['undoSeconds']);
        }
        if (array_key_exists('photoBlobId', $patch)) {
            $patch['photoBlobId'] === null ? $mailbox->removePhoto() : $this->savePhoto($mailbox, $patch['photoBlobId']);
        }
        $mailbox->save();
        // Its image is every channel's: Nostr's public profile is announced again with it (Matrix's
        // follows with its sync, App\Matrix\Profile).
        if ($mailbox->wasChanged('photo_url')) {
            $nostr = \App\Nostr\NostrMailbox::where('mailbox_id', $mailbox->id)->where('enabled', true)->first();
            if ($nostr && $nostr->pubkey && $nostr->getAllRelays()) {
                \App\Jobs\NostrTask::dispatch('announce', [$nostr->id]);
            }
        }
    }

    /**
     * An uploaded image (Blobs) as the mailbox's: what customers see beside its name.
     */
    protected function savePhoto(Mailbox $mailbox, $blob_id)
    {
        $failed = fn () => $this->invalid(['photo' => [__('Error occurred processing the image. Make sure that PHP GD extension is enabled.')]]);
        $contents = Blobs::get($this->user, $blob_id);
        if ($contents === null) {
            throw $failed();
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/gif'])) {
            throw $this->invalid(['photo' => [__('validation.mimes', ['attribute' => __('Image'), 'values' => 'jpeg, png, jpg, gif'])]]);
        }
        $path = tempnam(sys_get_temp_dir(), 'mailbox');
        try {
            file_put_contents($path, $contents);
            $saved = $mailbox->savePhoto(new UploadedFile($path, 'image', $type, null, true));
        } finally {
            @unlink($path);
        }
        if (!$saved) {
            throw $failed();
        }
        Blobs::delete($this->user, $blob_id);
    }

    /**
     * Who opens the mailbox (access) and everyone's settings in it (people: id, hideFromAssign,
     * permissions), as Permissions' form saved them: admins open every mailbox and keep their other
     * settings; someone with the Permissions permission doesn't change their own.
     */
    protected function savePermissions(Mailbox $mailbox, array $patch)
    {
        if (!$this->user->can('updatePermissions', $mailbox)) {
            throw new SetError('forbidden');
        }
        $access = $patch['access'] ?? $this->accessIds($mailbox);
        $people = $patch['people'] ?? $this->people($mailbox);
        $user_ids = User::nonDeleted()->where('role', '!=', User::ROLE_ADMIN)->pluck('id')->map(fn ($id) => (string) $id)->all();
        if (!is_array($access) || !array_is_list($access) || array_diff($access, $user_ids)) {
            throw $this->invalid(['access' => [__('validation.in', ['attribute' => __('Users')])]], 'access');
        }
        $settings_by_user = [];
        foreach ((array) $people as $person) {
            if (!is_array($person) || !is_string($person['id'] ?? null) || !is_bool($person['hideFromAssign'] ?? false)
                || !is_array($person['permissions'] ?? []) || array_diff($person['permissions'] ?? [], Mailbox::$access_permissions)
            ) {
                throw $this->invalid(['people' => [__('validation.in', ['attribute' => __('Access Settings')])]], 'people');
            }
            $settings_by_user[$person['id']] = $person;
        }
        $hide = fn ($user_id) => (int) !empty($settings_by_user[(string) $user_id]['hideFromAssign']);

        $user_ids = \Eventy::filter('mailbox.permission_users', $access, $mailbox->id);
        // Each one's other settings (mute…) stay.
        $pivots = MailboxUser::where('mailbox_id', $mailbox->id)->get()->keyBy('user_id')->toArray();
        $mailbox->users()->sync(collect($user_ids)->mapWithKeys(fn ($user_id) => [$user_id => $pivots[$user_id] ?? []])->all());
        $mailbox->syncPersonalFolders($access);

        foreach (User::nonDeleted()->where('role', User::ROLE_ADMIN)->get() as $admin) {
            $mailbox_user = $admin->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
            if (!$mailbox_user) {
                // Not connected to the mailbox yet.
                $admin->mailboxes()->attach($mailbox->id);
                $mailbox_user = $admin->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
            }
            foreach (MailboxUser::$pivot_settings as $pivot_parameter) {
                if (isset($pivots[$admin->id][$pivot_parameter])) {
                    $mailbox_user->settings->$pivot_parameter = $pivots[$admin->id][$pivot_parameter];
                }
            }
            $mailbox_user->settings->hide = $hide($admin->id);
            $mailbox_user->settings->save();
        }

        foreach ($mailbox->users()->get() as $user) {
            $mailbox_user = $user->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
            if (!$user->isAdmin() && ($user->id != $this->user->id || $this->user->isAdmin())) {
                $mailbox_user->settings->access = json_encode(array_values(array_intersect(Mailbox::$access_permissions, $settings_by_user[(string) $user->id]['permissions'] ?? [])));
            }
            $mailbox_user->settings->hide = $hide($user->id);
            $mailbox_user->settings->save();
        }
    }

    /**
     * A refusal with why, by property (the form's names mapped back), in the user's language.
     */
    protected function invalid(array $errors, $property = null)
    {
        $messages = [];
        foreach ($errors as $field => $field_errors) {
            $messages[$property ?? (array_search($field, self::GENERAL) ?: $field)] = $field_errors[0];
        }

        return new SetError('invalidProperties', '', array_keys($messages), $messages);
    }
}
