<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * The mailboxes the user may see (a JMAP Mailbox is a folder; Tallport's are Folder): their name,
 * short name in addresses (slug), address and color, and whether they're archived; for the
 * user, how many conversations are unread (unreadConversations) and whether active ones wait for
 * them (hasActiveForUser), as the sidebar shows them; whom its conversations can be assigned to
 * (assignableUserIds, by name); whether the user muted its notifications (isMuted), may open its
 * settings (maySeeSettings) and move conversations into it (mayMoveInto: Move's choices). Admins create mailboxes (Mailbox/set create: a name; their email and
 * other channels are set up in their settings) and delete them (destroy, with their password); the
 * user mutes them (update: isMuted).
 */
class Mailboxes extends Type
{
    const PROPERTIES = [
        'id', 'name', 'slug', 'email', 'accent', 'isArchived', 'unreadConversations', 'hasActiveForUser', 'assignableUserIds',
        'isMuted', 'maySeeSettings', 'mayMoveInto',
    ];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $counts = $this->unreadCounts();
        $muted = $this->user->mailboxesSettings()->where('mute', true)->pluck('mailbox_id')->map(fn ($id) => (int) $id)->all();
        // Move's choices (modules may take some away).
        $move_into = collect(\Eventy::filter('conversations.move_conv.mailboxes', $this->user->mailboxesCanView()))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $objects = [];
        foreach (Mailbox::whereIn('id', $this->mailboxIds() ?: [0])->orderBy('name')->get() as $mailbox) {
            $objects[$mailbox->id] = [
                'id'                  => (string) $mailbox->id,
                'name'                => (string) $mailbox->name,
                'slug'                => $mailbox->getSlug(),
                'email'               => (string) $mailbox->email,
                'accent'              => $mailbox->accent ?: 'blue',
                'isArchived'          => $mailbox->isArchived(),
                'unreadConversations' => (int) ($counts['mailboxes'][$mailbox->id] ?? 0),
                'hasActiveForUser'    => !empty($counts['for_you']['mailboxes'][$mailbox->id]),
                'assignableUserIds'   => \App\User::sortUsers($mailbox->usersAssignable())->map(fn ($user) => (string) $user->id)->values()->all(),
                'isMuted'             => in_array((int) $mailbox->id, $muted, true),
                'maySeeSettings'      => $this->user->can('updateSettings', $mailbox) || $this->user->can('updateEmailSignature', $mailbox) || $this->user->can('update', $mailbox),
                'mayMoveInto'         => in_array((int) $mailbox->id, $move_into, true),
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    public function set(array $arguments)
    {
        if (isset($arguments['create']) && (!is_array($arguments['create']) || ($arguments['create'] && array_is_list($arguments['create'])))) {
            throw new MethodError('invalidArguments', 'create is an object.');
        }
        $create = $arguments['create'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        if (count($create) + count($arguments['update'] ?? []) + count($destroy) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];

        foreach ($create as $creation_id => $properties) {
            try {
                $response['created'][$creation_id] = $this->create($properties);
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        if (isset($arguments['update']) && (!is_array($arguments['update']) || ($arguments['update'] && array_is_list($arguments['update'])))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        foreach ($arguments['update'] ?? [] as $id => $patch) {
            try {
                $this->update((string) $id, $patch);
                $response['updated'][(string) $id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }
        // Deleting needs the password (unless the user has none of their own yet).
        $password = $this->user->isDummyPassword() || (is_string($arguments['password'] ?? null) && Hash::check($arguments['password'], $this->user->password));
        foreach ($destroy as $id) {
            $mailbox = ctype_digit($id) && in_array((int) $id, $this->mailboxIds()) ? Mailbox::find($id) : null;
            if (!$mailbox) {
                $response['notDestroyed'][$id] = (new SetError('notFound'))->toArray();
            } elseif (!$this->user->can('admin', $mailbox)) {
                $response['notDestroyed'][$id] = (new SetError('forbidden'))->toArray();
            } elseif (!$password) {
                $message = __('Please double check your password, and try again');
                $response['notDestroyed'][$id] = (new SetError('invalidProperties', '', ['password'], ['password' => $message]))->toArray();
            } else {
                $mailbox->deleteMailbox();
                $response['destroyed'][] = $id;
            }
        }

        return $response;
    }

    /**
     * The user's own: whether they muted the mailbox's notifications (isMuted). Its settings are
     * changed with MailboxSettings/set.
     */
    protected function update($id, $patch)
    {
        $mailbox = ctype_digit($id) && in_array((int) $id, $this->mailboxIds(), true) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new SetError('notFound');
        }
        if (!is_array($patch) || array_keys($patch) !== ['isMuted'] || !is_bool($patch['isMuted'])) {
            throw new SetError('forbidden', 'Only isMuted (true or false) is set here; settings are changed with MailboxSettings/set.');
        }
        $settings = $this->user->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
        if (!$settings) {
            // An administrator may not be connected to the mailbox yet.
            $this->user->mailboxes()->attach($mailbox->id);
            $settings = $this->user->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
        }
        $settings->settings->mute = $patch['isMuted'];
        $settings->settings->save();
    }

    /**
     * A new mailbox by its name: its ID and short name.
     */
    protected function create($properties)
    {
        if (!$this->user->can('create', Mailbox::class)) {
            throw new SetError('forbidden');
        }
        if (!is_array($properties) || array_diff(array_keys($properties), ['name'])) {
            throw new SetError('invalidProperties', 'A new mailbox has only a name.', array_values(array_diff(array_keys((array) $properties), ['name'])));
        }
        $validator = Validator::make($properties, ['name' => 'required|string|max:40'], [], ['name' => __('Mailbox Name')]);
        if ($validator->fails()) {
            throw new SetError('invalidProperties', '', ['name'], ['name' => $validator->errors()->first('name')]);
        }
        $mailbox = new Mailbox();
        $mailbox->name = trim(strip_tags($properties['name']));
        $mailbox->save();
        $mailbox->syncPersonalFolders([]);

        return ['id' => (string) $mailbox->id, 'slug' => $mailbox->getSlug()];
    }
}
