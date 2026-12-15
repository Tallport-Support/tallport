<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\Folder;
use App\Inbox\Changes;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\Addresses;
use App\Misc\AllMailboxes;

/**
 * The folders the user sees: their mailboxes' folders and their own personal ones (Mine,
 * Starred), and All Mailboxes' (negative IDs). Each says how its list is sorted (sort: as
 * Conversation/query's comparators; null when a client can't sort a copy so, Sent), which date
 * its rows show (timeProperty) and how many its list has (totalConversations; null for Sent, which
 * conversations' folderIds don't name); for the user, how many of those are unread
 * (unreadConversations, as the sidebar counts them) and whether active ones wait for them,
 * assigned to them or to nobody (hasActiveForUser: the sidebar's dot). Type is the app's code
 * (Folder::TYPE_*).
 *
 * Its list's order is the user's choice for its kind of folder (sortBy: date, activity, sent,
 * number or subject; isSortAscending), which Folder/set changes for every folder of that kind;
 * statuses: those its list can be filtered by (Conversation/query's status); url: its page.
 * Folder/empty deletes a Deleted or Spam folder's conversations for good.
 */
class Folders extends Type
{
    const PROPERTIES = [
        'id', 'mailboxId', 'userId', 'type', 'name', 'url', 'sort', 'sortBy', 'isSortAscending', 'timeProperty',
        'statuses', 'totalConversations', 'unreadConversations', 'hasActiveForUser',
    ];

    /**
     * What a list can be sorted by (its Sort By menu).
     */
    const SORT_BY = ['date', 'activity', 'sent', 'number', 'subject'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = $this->objects();

        return $this->found($objects, $ids, $properties, $this->state($objects));
    }

    /**
     * The user opened a folder (id): its mailbox, or All Mailboxes, is where they work from now on
     * (App\Misc\Sidebar::select()).
     */
    public function select(array $arguments)
    {
        $folder = (new Conversations($this->user))->folder($arguments['id'] ?? null);
        if (!$folder) {
            throw new MethodError('notFound');
        }
        \App\Misc\Sidebar::select($folder);

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $folder->id];
    }

    /**
     * Empty Trash and Delete All: deletes for good the conversations of a Deleted or Spam folder
     * (id; All Mailboxes': that folder of each of the user's mailboxes), for those who may delete
     * conversations; those who see only theirs delete only theirs. Modules may empty it themselves
     * (conversations.empty_folder: processed).
     */
    public function emptyFolder(array $arguments)
    {
        $id = $arguments['id'] ?? null;
        if (!is_string($id) || !preg_match('/^-?\d+$/', $id)) {
            throw new MethodError('invalidArguments', 'id is a folder\'s ID.');
        }
        $user = $this->user;
        if (!$user->isAdmin() && !$user->hasPermission(\App\User::PERM_DELETE_CONVERSATIONS)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        if ((int) $id < 0) {
            if (!AllMailboxes::emptyFolder($user, $id)) {
                throw new MethodError('notFound', __('Folder not found'));
            }

            return ['accountId' => Session::ACCOUNT_ID, 'id' => $id];
        }
        $folder = Folder::find($id);
        if (!$folder || !$folder->mailbox || !in_array($folder->type, [Folder::TYPE_SPAM, Folder::TYPE_DELETED])) {
            throw new MethodError('notFound', __('Folder not found'));
        }
        if (!$folder->mailbox->userHasAccess($user->id)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $response = \Eventy::filter('conversations.empty_folder', ['status' => 'error', 'msg' => ''], (string) $folder->mailbox_id, (string) $folder->id);
        if (empty($response['processed'])) {
            $conversations = Conversation::where('folder_id', $folder->id)->get();
            // Users who see only their conversations delete only those.
            if (!$user->isAdmin() && $user->canSeeOnlyAssignedConversations()) {
                $conversations = $conversations->filter(fn ($conversation) => $conversation->isAssignedToUser($user));
            }
            Conversation::deleteConversationsForever($conversations->pluck('id')->toArray());
            Conversation::clearStarredByUserCache($user->id, $folder->mailbox_id);
            $folder->mailbox->updateFoldersCounters();
        }

        return ['accountId' => Session::ACCOUNT_ID, 'id' => $id];
    }

    /**
     * Changes a folder's order (sortBy, isSortAscending): the user's for its kind of folder. Folders
     * aren't created or destroyed here.
     */
    public function set(array $arguments)
    {
        foreach (['create', 'update'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || (array_is_list($arguments[$name]) && $arguments[$name]))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy)) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        $objects = $this->objects();
        $old_state = $this->state($objects);
        if (isset($arguments['ifInState']) && $arguments['ifInState'] !== $old_state) {
            throw new MethodError('stateMismatch');
        }
        $folders = $this->seen()->keyBy('id');
        $updated = [];
        $not_updated = [];
        foreach ($arguments['update'] ?? [] as $id => $patch) {
            $folder = $folders[(int) $id] ?? null;
            $wrong = array_diff(array_keys(is_array($patch) ? $patch : []), ['sortBy', 'isSortAscending']);
            if (!$folder || (string) $folder->id !== (string) $id) {
                $not_updated[$id] = ['type' => 'notFound'];
            } elseif (!is_array($patch) || array_is_list($patch) && $patch) {
                $not_updated[$id] = ['type' => 'invalidPatch'];
            } elseif ($wrong) {
                $not_updated[$id] = ['type' => 'invalidProperties', 'properties' => array_values($wrong)];
            } elseif (array_key_exists('sortBy', $patch) && !in_array($patch['sortBy'], self::SORT_BY, true)) {
                $not_updated[$id] = ['type' => 'invalidProperties', 'properties' => ['sortBy']];
            } elseif (array_key_exists('isSortAscending', $patch) && !is_bool($patch['isSortAscending'])) {
                $not_updated[$id] = ['type' => 'invalidProperties', 'properties' => ['isSortAscending']];
            } else {
                $object = $objects[$folder->id];
                Conversation::saveSorting($this->user, $folder->type, [
                    'sort_by' => $patch['sortBy'] ?? $object['sortBy'],
                    'order'   => ($patch['isSortAscending'] ?? $object['isSortAscending']) ? 'asc' : 'desc',
                ]);
                $updated[$id] = null;
            }
        }
        if ($updated) {
            $after = $this->objects();
            foreach ($updated as $id => $nothing) {
                // What else changed with it: its order and the date its rows show.
                $changed = array_diff_key(array_filter($after[$id], fn ($value, $name) => $value !== $objects[$id][$name], ARRAY_FILTER_USE_BOTH), array_flip(['sortBy', 'isSortAscending']));
                $updated[$id] = $changed ?: null;
            }
            $objects = $after;
        }
        $not_created = [];
        foreach ($arguments['create'] ?? [] as $creation_id => $create) {
            $not_created[$creation_id] = ['type' => 'forbidden', 'description' => 'Folders are not created here.'];
        }
        $not_destroyed = [];
        foreach ($destroy as $id) {
            $not_destroyed[(string) $id] = ['type' => 'forbidden', 'description' => 'Folders are not destroyed here.'];
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $old_state,
            'newState'     => $this->state($objects),
            'created'      => null,
            'updated'      => $updated ?: null,
            'destroyed'    => null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    protected function state(array $objects)
    {
        return substr(sha1(json_encode($objects)), 0, 16);
    }

    /**
     * The folders the user sees.
     */
    protected function seen()
    {
        $folders = Folder::with('mailbox')->whereIn('mailbox_id', $this->mailboxIds() ?: [0])->where(function ($query) {
            $query->whereNull('user_id')->orWhere('user_id', $this->user->id);
        })->get();
        if (AllMailboxes::isAvailable($this->user)) {
            $folders = $folders->concat(AllMailboxes::folders($this->user));
        }

        return $folders;
    }

    protected function objects()
    {
        $folders = $this->seen();
        $properties = array_flip(Conversations::SORT);
        $totals = $this->totals($folders);
        $counts = $this->unreadCounts();
        $objects = [];
        foreach ($folders as $folder) {
            $sort = [];
            foreach ($folder->getOrderByArray() as $block) {
                foreach ($block as $column => $direction) {
                    $sort[] = ['property' => $properties[$column] ?? null, 'isAscending' => $direction == 'asc'];
                }
            }
            $sorting = Conversation::getConvTableSorting(null, $folder);
            $time = Conversation::SORT_COLUMNS[$sorting['sort_by']] ?? $folder->getWaitingSinceField();
            $objects[$folder->id] = [
                'id'                  => (string) $folder->id,
                'mailboxId'           => $folder->id < 0 ? null : (string) $folder->mailbox_id,
                'userId'              => $folder->user_id ? (string) $folder->user_id : null,
                'type'                => (int) $folder->type,
                'name'                => (string) $folder->getTypeName(),
                'url'                 => Addresses::folderUrl($folder),
                'sort'                => $sort && !in_array(null, array_column($sort, 'property'), true) ? $sort : null,
                'sortBy'              => in_array($sorting['sort_by'], self::SORT_BY, true) ? $sorting['sort_by'] : 'date',
                'isSortAscending'     => $sorting['order'] == 'asc',
                'timeProperty'        => $properties[$time] ?? 'lastReplyAt',
                'statuses'            => array_map('intval', $folder->statuses()),
                'totalConversations'  => $totals[$folder->id] ?? null,
                'unreadConversations' => (int) ($counts['folders'][$folder->id] ?? 0),
                'hasActiveForUser'    => !empty($counts['for_you']['folders'][$folder->id]),
            ];
        }

        return $objects;
    }

    /**
     * How many conversations each folder's list has (as its own query counts them), until the
     * next change. Not Sent's (grouped by the user's replies).
     */
    protected function totals($folders)
    {
        $scope = (new Conversations($this->user))->scope();

        return \Cache::remember('jmap_folder_totals_'.$this->user->id.'_'.Changes::latest().'_'.$scope, 60, function () use ($folders) {
            $totals = [];
            foreach ($folders as $folder) {
                if ($folder->type == AllMailboxes::TYPE_SENT) {
                    continue;
                }
                $query = $folder->id < 0 ? AllMailboxes::query($folder, $this->user) : Conversation::getQueryByFolder($folder, $this->user->id);
                $totals[$folder->id] = (int) $query->count();
            }

            return $totals;
        });
    }
}
