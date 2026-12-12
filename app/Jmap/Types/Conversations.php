<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\ConversationRead;
use App\Folder;
use App\Inbox\Changes;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\AllMailboxes;

/**
 * Conversations as the user sees them: their folders (the lists that show them), read and
 * starred (keywords $seen, $flagged), the subject and preview in their language. Status, state
 * and type are the app's codes (Conversation::STATUS_*, STATE_*, TYPE_*).
 *
 * Its state is the change log's (App\Inbox\Changes) with what the user may see: when that
 * changes (mailbox access, a role, "only assigned"), /changes can't say what changed and the
 * client starts over. One that changed and left the user's view is destroyed for them; one that
 * came into it may be reported as updated.
 */
class Conversations extends Type
{
    const PROPERTIES = [
        'id', 'number', 'mailboxId', 'folderIds', 'status', 'state', 'type', 'channel', 'channelName',
        'assigneeId', 'customer', 'subject', 'translatedSubject', 'preview', 'listPreview', 'keywords',
        'messageCount', 'hasAttachment', 'lastActivityAt', 'lastReplyAt', 'lastSentAt', 'closedAt',
        'updatedAt', 'userUpdatedAt', 'createdAt', 'paneVersion',
    ];

    /**
     * What a query sorts by: [property => column].
     */
    const SORT = [
        'status'         => 'status',
        'lastReplyAt'    => 'last_reply_at',
        'lastActivityAt' => 'last_activity_at',
        'lastSentAt'     => 'last_sent_at',
        'updatedAt'      => 'updated_at',
        'closedAt'       => 'closed_at',
        'userUpdatedAt'  => 'user_updated_at',
        'createdAt'      => 'created_at',
        'number'         => 'number',
        'subject'        => 'subject',
    ];

    const MAX_CHANGES = 500;
    const MAX_QUERY = 5000;

    /**
     * Folders of the user's mailboxes, their own personal ones: [mailbox ID => [...]].
     */
    protected $folders = [];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        // Before the objects: a change meanwhile comes again with the next /changes.
        $state = $this->state();

        return $this->found($this->objects($ids), $ids, $properties, $state);
    }

    public function changes(array $arguments)
    {
        $since = $arguments['sinceState'] ?? null;
        $max = $arguments['maxChanges'] ?? null;
        if (!is_string($since) || ($max !== null && (!is_int($max) || $max < 1))) {
            throw new MethodError('invalidArguments', 'sinceState is a state, maxChanges a positive number.');
        }
        if (!preg_match('/^([0-9a-f]+)-(\d+)-(\d+)$/', $since, $m) || $m[1] !== $this->scope()) {
            throw new MethodError('cannotCalculateChanges');
        }
        [$cursor, $last_id] = [(int) $m[2], (int) $m[3]];
        // The log keeps 30 days.
        $oldest = Changes::oldest();
        if ($oldest && $cursor < $oldest - 1) {
            throw new MethodError('cannotCalculateChanges');
        }
        $max = min($max ?: self::MAX_CHANGES, self::MAX_CHANGES);
        $changes = \DB::table('inbox_changes')->where('id', '>', $cursor)->orderBy('id')->limit($max)->get(['id', 'conversation_id']);
        $ids = $changes->pluck('conversation_id')->unique()->values()->all();
        $visible = $ids ? $this->visible(\DB::table('conversations')->whereIn('id', $ids))->pluck('id')->all() : [];
        $created = [];
        $updated = [];
        // New since: after the last conversation then (IDs only grow).
        foreach ($visible as $id) {
            if ($id > $last_id) {
                $created[] = (string) $id;
            } else {
                $updated[] = (string) $id;
            }
        }
        $last_id = max(array_merge([$last_id], $visible));

        return [
            'accountId'      => Session::ACCOUNT_ID,
            'oldState'       => $since,
            'newState'       => $this->scope().'-'.($changes->max('id') ?: $cursor).'-'.$last_id,
            'hasMoreChanges' => $changes->count() >= $max,
            'created'        => $created,
            'updated'        => $updated,
            'destroyed'      => array_map('strval', array_values(array_diff($ids, $visible))),
        ];
    }

    /**
     * Conversations by a filter (FilterCondition, or FilterOperator AND/OR/NOT), sorted. Only a
     * folder, unsorted: as its list shows it.
     */
    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $sort = $arguments['sort'] ?? null;
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? null;
        if (!is_int($position) || ($limit !== null && (!is_int($limit) || $limit < 0)) || ($filter !== null && !is_array($filter))) {
            throw new MethodError('invalidArguments', 'position and limit are numbers, filter an object.');
        }
        if (isset($arguments['anchor'])) {
            throw new MethodError('invalidArguments', 'anchor is not supported.');
        }
        $state = $this->state();
        $folder_only = is_array($filter) && array_keys($filter) === ['folderId'] && !$sort;
        if ($folder_only) {
            $folder = $this->folder($filter['folderId']);
            $query = $folder ? $folder->queryAddOrderBy($this->visible($this->folderQuery($folder))) : Conversation::whereRaw('0 = 1');
        } else {
            $query = $this->visible(Conversation::query());
            if ($filter !== null) {
                $this->filter($query, $filter);
            }
            $this->sort($query, $sort ?? [['property' => 'lastActivityAt', 'isAscending' => false]]);
        }
        $total = null;
        if (!empty($arguments['calculateTotal']) || $position < 0) {
            $total = $folder_only ? $this->total($query) : (clone $query)->count();
        }
        if ($position < 0) {
            $position = max(0, $total + $position);
        }
        $limit = min($limit ?? self::MAX_QUERY, self::MAX_QUERY);
        $query->offset($position)->limit($limit);
        // A folder's own query (its columns): as its list.
        $ids = $folder_only ? $query->get()->pluck('id') : $query->pluck('conversations.id');

        return array_filter([
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => $state,
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => $ids->map(fn ($id) => (string) $id)->values()->all(),
            'total'               => $total,
            'limit'               => isset($arguments['limit']) && $arguments['limit'] > $limit ? $limit : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * What the user may see, in short: when it changes, the client's copy starts over.
     */
    public function scope()
    {
        $mailbox_ids = $this->mailboxIds();
        sort($mailbox_ids);

        return substr(sha1(json_encode([1, $mailbox_ids, $this->user->isAdmin(), $this->user->canSeeOnlyAssignedConversations()])), 0, 16);
    }

    /**
     * What the user may see, the latest change, and the last conversation then (new ones after it).
     */
    public function state()
    {
        $last_id = (int) Conversation::max('id');

        return $this->scope().'-'.Changes::latest().'-'.$last_id;
    }

    /**
     * A folder the user sees (All Mailboxes': a negative ID), or null.
     */
    public function folder($id)
    {
        if (!is_string($id) || !preg_match('/^-?\d+$/', $id)) {
            return null;
        }
        if ((int) $id < 0) {
            return AllMailboxes::isAvailable($this->user) ? AllMailboxes::folder($this->user, (int) $id) : null;
        }
        $folder = Folder::find((int) $id);

        return $folder && in_array((int) $folder->mailbox_id, $this->mailboxIds()) && (!$folder->user_id || $folder->user_id == $this->user->id) ? $folder : null;
    }

    /**
     * A folder's conversations, as its list has them.
     */
    public function folderQuery(Folder $folder)
    {
        return $folder->id < 0 ? AllMailboxes::query($folder, $this->user) : Conversation::getQueryByFolder($folder, $this->user->id);
    }

    /**
     * How many a folder's list has (a grouped query too).
     */
    protected function total($query)
    {
        return (int) \DB::query()->fromSub((clone $query)->reorder()->select('conversations.id'), 'listed')->count();
    }

    protected function filter($query, $filter)
    {
        if (!is_array($filter)) {
            throw new MethodError('invalidArguments', 'A filter is an object.');
        }
        if (array_key_exists('operator', $filter)) {
            $operator = $filter['operator'];
            $conditions = $filter['conditions'] ?? null;
            if (!in_array($operator, ['AND', 'OR', 'NOT'], true) || !is_array($conditions) || !array_is_list($conditions)) {
                throw new MethodError('unsupportedFilter', 'An operator is AND, OR or NOT, with conditions.');
            }
            $any = function ($group) use ($conditions, $operator) {
                foreach ($conditions as $condition) {
                    $group->{$operator == 'AND' ? 'where' : 'orWhere'}(fn ($query) => $this->filter($query, $condition));
                }
            };
            $operator == 'NOT' ? $query->whereNot($any) : $query->where($any);

            return;
        }
        foreach ($filter as $name => $value) {
            switch ($name) {
                case 'folderId':
                    $folder = $this->folder($value);
                    $folder ? $query->whereIn('conversations.id', $this->folderQuery($folder)->reorder()->select('conversations.id')) : $query->whereRaw('0 = 1');
                    break;
                case 'mailboxId':
                    $query->where('conversations.mailbox_id', is_string($value) ? (int) $value : 0);
                    break;
                case 'assigneeId':
                    $value === null ? $query->whereNull('conversations.user_id') : $query->where('conversations.user_id', is_string($value) ? (int) $value : 0);
                    break;
                case 'isUnread':
                    $unread = fn ($query) => ConversationRead::whereUnread($query, $this->user);
                    $this->boolean($value) ? $query->where($unread) : $query->whereNot($unread);
                    break;
                case 'isStarred':
                    $this->boolean($value) ? $query->whereIn('conversations.id', $this->starredIds()) : $query->whereNotIn('conversations.id', $this->starredIds());
                    break;
                case 'isOpen':
                    $open = fn ($query) => $query->whereIn('conversations.status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])->where('conversations.state', Conversation::STATE_PUBLISHED);
                    $this->boolean($value) ? $query->where($open) : $query->whereNot($open);
                    break;
                case 'lastActivityAfter':
                    try {
                        $query->where('conversations.last_activity_at', '>=', \Carbon\Carbon::parse($value)->utc()->format('Y-m-d H:i:s'));
                    } catch (\Throwable $e) {
                        throw new MethodError('invalidArguments', 'lastActivityAfter is a date.');
                    }
                    break;
                default:
                    throw new MethodError('unsupportedFilter', 'Unknown filter: '.$name);
            }
        }
    }

    protected function boolean($value)
    {
        if (!is_bool($value)) {
            throw new MethodError('invalidArguments', 'A filter that is true or false.');
        }

        return $value;
    }

    protected function sort($query, $sort)
    {
        if (!is_array($sort) || !array_is_list($sort)) {
            throw new MethodError('invalidArguments', 'sort is a list of comparators.');
        }
        foreach ($sort as $comparator) {
            $column = is_array($comparator) ? (self::SORT[$comparator['property'] ?? ''] ?? null) : null;
            if (!$column) {
                throw new MethodError('unsupportedSort', 'Sorted by: '.implode(', ', array_keys(self::SORT)).'.');
            }
            $query->orderBy('conversations.'.$column, ($comparator['isAscending'] ?? true) ? 'asc' : 'desc');
        }
        // The same order every time, for pages.
        $query->orderBy('conversations.id', 'desc');
    }

    /**
     * Conversations the user may see, as objects: [ID => object].
     */
    public function objects(array $ids)
    {
        $ids = array_filter($ids, fn ($id) => ctype_digit($id));
        if (!$ids) {
            return [];
        }
        $objects = [];
        $conversations = $this->visible(Conversation::whereIn('id', $ids))->with(['customer'])->get();
        if ($conversations->isEmpty()) {
            return [];
        }
        $unread = array_flip(ConversationRead::unreadIds($conversations, $this->user));
        $indirect = \DB::table('conversation_folder')->whereIn('conversation_id', $conversations->pluck('id'))->get(['conversation_id', 'folder_id'])->groupBy('conversation_id');
        $all = $this->allMailboxesFolders($conversations->pluck('id')->all());
        $panes = \App\Inbox\Sync::paneVersions($conversations);
        // As the list shows them: in the user's language.
        $subjects = \App\Ai\Translations::subjects($conversations, $this->user);
        $previews = \App\Ai\Translations::previews($conversations, $this->user);
        foreach ($conversations as $conversation) {
            $id = $conversation->id;
            $open = in_array($conversation->status, [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING]) && $conversation->state == Conversation::STATE_PUBLISHED;
            $folders = array_merge($this->folderIds($conversation, $conversation->user_id == $this->user->id && $open, $indirect[$id] ?? collect()), $all[$id] ?? []);
            $customer = $conversation->customer;
            $one_liner = \App\Ai\Summaries::getAny($conversation, \App\Ai\Settings::language($conversation->mailbox_cached, $this->user))['one_liner'] ?? '';
            $objects[$id] = [
                'id'                => (string) $id,
                'number'            => (int) $conversation->number,
                'mailboxId'         => (string) $conversation->mailbox_id,
                'folderIds'         => (object) array_fill_keys(array_map('strval', $folders), true),
                'status'            => (int) $conversation->status,
                'state'             => (int) $conversation->state,
                'type'              => (int) $conversation->type,
                'channel'           => $conversation->channel ? (int) $conversation->channel : null,
                'channelName'       => $conversation->hasChannel() ? ($conversation->getChannelName() ?: __('Chat')) : null,
                'assigneeId'        => $conversation->user_id ? (string) $conversation->user_id : null,
                'customer'          => [
                    'id'    => $conversation->customer_id ? (string) $conversation->customer_id : null,
                    'name'  => $customer ? $customer->getFullName(true) : (string) $conversation->customer_email,
                    'email' => (string) $conversation->customer_email,
                ],
                'subject'           => (string) $conversation->getSubject(),
                'translatedSubject' => $subjects[$id] ?? null,
                'preview'           => (string) $conversation->preview,
                // What the list shows: its summary's line, else the preview (in their language).
                'listPreview'       => (string) ($one_liner ?: ($previews[$id] ?? $conversation->preview)),
                'keywords'          => (object) array_filter(['$seen' => !isset($unread[$id]), '$flagged' => in_array($this->starredFolderId($conversation->mailbox_id), $folders, true)]),
                'messageCount'      => (int) $conversation->threads_count,
                'hasAttachment'     => (bool) $conversation->has_attachments,
                'lastActivityAt'    => self::date($conversation->last_activity_at),
                'lastReplyAt'       => self::date($conversation->last_reply_at),
                'lastSentAt'        => self::date($conversation->last_sent_at),
                'closedAt'          => self::date($conversation->closed_at),
                'updatedAt'         => self::date($conversation->updated_at),
                'userUpdatedAt'     => self::date($conversation->user_updated_at),
                'createdAt'         => self::date($conversation->created_at),
                // What its pane shows, in short (the browser's snapshots of it: App\Inbox\Sync::paneVersions()).
                'paneVersion'       => $panes[$id] ?? null,
            ];
        }

        return $objects;
    }

    /**
     * The folders whose lists show a conversation, for this user: its own folder (not Assigned
     * when it's theirs: Mine then), Mine, and the folders it's in besides (Starred, Drafts) that
     * are theirs to see.
     */
    protected function folderIds(Conversation $conversation, $mine_open, $indirect)
    {
        $folders = $this->mailboxFolders($conversation->mailbox_id);
        $ids = [];
        $main = $folders['by_id'][$conversation->folder_id] ?? null;
        if ($main && !($main->type == Folder::TYPE_ASSIGNED && $conversation->user_id == $this->user->id)) {
            $ids[] = (int) $main->id;
        }
        if ($mine_open && isset($folders['mine'])) {
            $ids[] = (int) $folders['mine']->id;
        }
        foreach ($indirect as $link) {
            $folder = $folders['by_id'][$link->folder_id] ?? null;
            // Starred: not deleted ones (Conversation::getQueryByFolder()).
            if ($folder && (!$folder->user_id || $folder->user_id == $this->user->id)
                && !($folder->type == Folder::TYPE_STARRED && $conversation->state != Conversation::STATE_PUBLISHED)
            ) {
                $ids[] = (int) $folder->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * All Mailboxes' folders these conversations are in (minus their type), by All Mailboxes' own
     * queries: [conversation ID => [folder ID, ...]]. Not Sent (its order is by the user's own
     * replies: the server's list).
     */
    protected function allMailboxesFolders(array $ids)
    {
        $folders = [];
        if (!AllMailboxes::isAvailable($this->user)) {
            return $folders;
        }
        foreach (AllMailboxes::folders($this->user) as $folder) {
            if ($folder->type == AllMailboxes::TYPE_SENT) {
                continue;
            }
            foreach (AllMailboxes::query($folder, $this->user)->whereIn('conversations.id', $ids)->pluck('conversations.id') as $id) {
                $folders[$id][] = (int) $folder->id;
            }
        }

        return $folders;
    }

    /**
     * The conversations the user starred (a subquery).
     */
    protected function starredIds()
    {
        return \DB::table('conversation_folder')->join('folders', 'folders.id', '=', 'conversation_folder.folder_id')
            ->where('folders.type', Folder::TYPE_STARRED)->where('folders.user_id', $this->user->id)->select('conversation_folder.conversation_id');
    }

    protected function starredFolderId($mailbox_id)
    {
        return isset($this->mailboxFolders($mailbox_id)['starred']) ? (int) $this->mailboxFolders($mailbox_id)['starred']->id : null;
    }

    protected function mailboxFolders($mailbox_id)
    {
        if (!isset($this->folders[$mailbox_id])) {
            $folders = Folder::where('mailbox_id', $mailbox_id)->where(function ($query) {
                $query->whereNull('user_id')->orWhere('user_id', $this->user->id);
            })->get();
            $this->folders[$mailbox_id] = [
                'by_id'   => $folders->keyBy('id')->all(),
                'mine'    => $folders->first(fn ($folder) => $folder->type == Folder::TYPE_MINE),
                'starred' => $folders->first(fn ($folder) => $folder->type == Folder::TYPE_STARRED),
            ];
        }

        return $this->folders[$mailbox_id];
    }

    /**
     * Only conversations the user may see: their mailboxes; only theirs when they see only assigned.
     */
    public function visible($query)
    {
        $query->whereIn('conversations.mailbox_id', $this->mailboxIds() ?: [0]);
        if ($this->user->canSeeOnlyAssignedConversations()) {
            $query->where('conversations.user_id', $this->user->id);
        }

        return $query;
    }
}
