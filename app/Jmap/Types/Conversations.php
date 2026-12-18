<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\ConversationRead;
use App\Customer;
use App\Email;
use App\Folder;
use App\Inbox\Changes;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\AllMailboxes;
use App\Search\ConversationSearch;
use App\Search\SearchQuery;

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
        'messageCount', 'hasAttachment', 'isExpired', 'createdBy', 'lastReplyBy', 'lastActivityAt', 'lastReplyAt', 'lastSentAt', 'closedAt',
        'updatedAt', 'userUpdatedAt', 'createdAt', 'paneVersion', 'summary', 'research', 'isFollowing',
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
     * folder, unsorted: as its list shows it. With text (what the user searches for, its operators
     * included, App\Search\SearchQuery), as the search finds them (search()): best match first
     * unless sorted.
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
        $searching = is_array($filter) && array_key_exists('text', $filter) && !array_key_exists('operator', $filter);
        // A folder's list (with other conditions, its filters), unsorted: in the folder's own order.
        $folder_only = !$searching && is_array($filter) && isset($filter['folderId']) && !array_key_exists('operator', $filter) && !$sort;
        if ($searching) {
            $query = $this->search($filter, $sort);
        } elseif ($folder_only) {
            $folder = $this->folder($filter['folderId']);
            $query = $folder ? $folder->queryAddOrderBy($this->visible($this->folderQuery($folder))) : Conversation::whereRaw('0 = 1');
            $conditions = array_diff_key($filter, ['folderId' => true]);
            if ($folder && $conditions) {
                $this->filter($query, $conditions);
            }
        } else {
            $query = $this->visible(Conversation::query());
            if ($filter !== null) {
                $this->filter($query, $filter);
            }
            $this->sort($query, $sort ?? [['property' => 'lastActivityAt', 'isAscending' => false]]);
        }
        $total = null;
        if (!empty($arguments['calculateTotal']) || $position < 0) {
            // A search's query may be grouped (without the index).
            $total = $folder_only ? $this->total($query) : ($searching ? (clone $query)->reorder()->toBase()->getCountForPagination() : (clone $query)->count());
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
     * What the user changes (/set), each as the app does it (its lineitem, notifications, hooks):
     * read, starred and followed by them (keywords $seen, $flagged; isFollowing), status, assignee,
     * subject, whether it's research (research/answer: research, genuine, or null to take it back),
     * and to the Deleted folder and back (state). Destroyed: deleted forever, only from
     * Deleted. Each update is whole or not at all. New conversations aren't made here.
     */
    public function set(array $arguments)
    {
        foreach (['create', 'update'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || ($arguments[$name] && array_is_list($arguments[$name])))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $create = $arguments['create'] ?? [];
        $update = $arguments['update'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        if (count($create) + count($update) + count($destroy) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $old_state = $this->state();
        if (isset($arguments['ifInState']) && $arguments['ifInState'] !== $old_state) {
            throw new MethodError('stateMismatch');
        }

        $not_created = [];
        foreach (array_keys($create) as $creation_id) {
            $not_created[$creation_id] = (new SetError('forbidden', 'Conversations are started as new conversations, not here.'))->toArray();
        }
        $update_ids = array_map('strval', array_keys($update));
        $ids = array_filter(array_merge($update_ids, $destroy), fn ($id) => ctype_digit($id));
        $conversations = $ids ? $this->visible(Conversation::whereIn('id', $ids))->get()->keyBy('id') : collect();
        $before = $this->objects($update_ids);

        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $updated[$id] = $this->update($conversations->get((int) $id), $patch);
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }
        // What changed besides what was asked (closing takes it, folders follow): the client's copy follows.
        $after = $this->objects(array_map('strval', array_keys($updated)));
        foreach ($updated as $id => $patched) {
            $changed = [];
            foreach ($after[$id] ?? [] as $property => $value) {
                if (!in_array($property, $patched) && $value != ($before[$id][$property] ?? null)) {
                    $changed[$property] = $value;
                }
            }
            $updated[$id] = $changed ?: null;
        }

        $destroyed = [];
        $not_destroyed = [];
        foreach ($destroy as $id) {
            try {
                $this->destroy($conversations->get((int) $id));
                $destroyed[] = $id;
            } catch (SetError $e) {
                $not_destroyed[$id] = $e->toArray();
            }
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $old_state,
            'newState'     => $this->state(),
            'created'      => null,
            'updated'      => $updated ?: null,
            'destroyed'    => $destroyed ?: null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    /**
     * The user opened a conversation (id), beside a folder's list (folderId, or null): it's read, its
     * notifications too (only notificationId's: opened from it), and modules and the AI hear of it
     * (conversation.view.start, App\Ai\Summaries::opened()). wasUnread: it was unread (the lists and
     * counts change); folderId: the folder it's beside (without one asked for, its own for the user,
     * as its link to share opens it).
     */
    public function open(array $arguments)
    {
        $id = $arguments['id'] ?? null;
        $folder_id = $arguments['folderId'] ?? null;
        $notification_id = $arguments['notificationId'] ?? null;
        if (!is_string($id) || ($folder_id !== null && !is_string($folder_id)) || ($notification_id !== null && !is_string($notification_id))) {
            throw new MethodError('invalidArguments', 'id is a conversation\'s ID, folderId a folder\'s or null, notificationId a notification\'s or null.');
        }
        $conversation = ctype_digit($id) ? $this->visible(Conversation::where('id', (int) $id))->first() : null;
        if (!$conversation || !$this->user->can('view', $conversation)) {
            throw new MethodError('notFound');
        }
        $user = $this->user;
        // Nothing waits for these: after the answer is sent.
        app()->terminating(function () use ($conversation, $user, $notification_id) {
            \App\Http\Controllers\ConversationsController::markNotificationsRead($conversation, $user, $notification_id);
            \App\Events\RealtimeConvView::dispatchSelf($conversation->id, $user, false);
            \App\Misc\CustomerPhotos::request($conversation->customer, $conversation->customer_email);
        });
        $unread = (bool) ConversationRead::unreadIds([$conversation], $user);
        if ($unread) {
            ConversationRead::markRead($conversation->id, $user);
        }
        $folder = $folder_id !== null ? $this->folder($folder_id) : null;
        $folder = $folder ?: \App\Misc\Sidebar::conversationFolder($conversation, $user);
        \Eventy::action('conversation.view.start', $conversation, request());
        \App\Ai\Summaries::opened($conversation, $user);

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $conversation->id, 'wasUnread' => $unread, 'folderId' => $folder ? (string) $folder->id : null];
    }

    /**
     * Move: a conversation (id) into another mailbox (mailboxId: one of Mailbox/get's mayMoveInto,
     * or mailboxEmail: one by its address), as Conversation::moveToMailbox() does it, by those who
     * may change it. visible: whether the user still sees it.
     */
    public function move(array $arguments)
    {
        $mailbox_id = $arguments['mailboxId'] ?? null;
        $email = $arguments['mailboxEmail'] ?? null;
        if (($mailbox_id === null) === ($email === null) || ($mailbox_id !== null && !(is_string($mailbox_id) && ctype_digit($mailbox_id))) || ($email !== null && !is_string($email))) {
            throw new MethodError('invalidArguments', 'mailboxId is a mailbox\'s ID, or mailboxEmail its address.');
        }
        $conversation = $this->changeable($arguments['id'] ?? null);
        $mailbox = $email !== null ? (trim($email) !== '' ? Mailbox::where('email', trim($email))->first() : null) : Mailbox::find((int) $mailbox_id);
        if (!$mailbox) {
            throw new MethodError('notFound', __('Mailbox not found'));
        }
        try {
            $conversation->moveToMailbox($mailbox, $this->user);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Matrix rooms stay in their mailbox.
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return [
            'accountId' => Session::ACCOUNT_ID,
            'id'        => (string) $conversation->id,
            'mailboxId' => (string) $mailbox->id,
            'visible'   => $this->visible(Conversation::where('id', $conversation->id))->exists() && $this->user->can('view', $conversation->fresh()),
        ];
    }

    /**
     * Merge: other conversations the user sees (otherIds) into one (id), as
     * Conversation::mergeConversations() does it: their messages move into it and they go to
     * Deleted. Those that can't be: notMerged, each with why (a SetError).
     */
    public function merge(array $arguments)
    {
        $other_ids = $arguments['otherIds'] ?? null;
        if (!is_array($other_ids) || !$other_ids || !array_is_list($other_ids) || array_filter($other_ids, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'otherIds is a list of conversations\' IDs.');
        }
        if (count($other_ids) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' conversations.');
        }
        $conversation = $this->seen($arguments['id'] ?? null);
        $merged = [];
        $not_merged = [];
        foreach (array_unique($other_ids) as $other_id) {
            $other = ctype_digit($other_id) ? Conversation::find((int) $other_id) : null;
            if ($other && $other->id == $conversation->id) {
                $not_merged[$other_id] = (new SetError('forbidden', __('A conversation can not be merged with itself.')))->toArray();
            } elseif (!$other || !$this->user->can('view', $other)) {
                $not_merged[$other_id] = (new SetError('notFound', __('Conversation not found')))->toArray();
            } else {
                try {
                    $conversation->mergeConversations($other, $this->user);
                    $merged[] = $other_id;
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    // Only a Matrix room's own conversations merge.
                    $not_merged[$other_id] = (new SetError('forbidden', __('Not enough permissions').': #'.$other->number))->toArray();
                }
            }
        }

        return [
            'accountId' => Session::ACCOUNT_ID,
            'id'        => (string) $conversation->id,
            'merged'    => $merged ?: null,
            'notMerged' => $not_merged ?: null,
        ];
    }

    /**
     * Change Customer: the conversation's (id) customer is the one of an address (email), by those
     * who may change it; with firstName (and lastName), a new customer with that address. One of
     * customers they don't see isn't theirs to take (app.limit_user_customer_visibility).
     */
    public function changeCustomer(array $arguments)
    {
        $email = $arguments['email'] ?? null;
        $creating = array_key_exists('firstName', $arguments) || array_key_exists('lastName', $arguments);
        if (!is_string($email) || ($creating && (!is_string($arguments['firstName'] ?? null) || !is_string($arguments['lastName'] ?? '')))) {
            throw new MethodError('invalidArguments', 'email is an address; firstName and lastName text.');
        }
        $conversation = $this->changeable($arguments['id'] ?? null);
        $email = trim($email);
        $limited = config('app.limit_user_customer_visibility') && !$this->user->isAdmin();
        if ($creating) {
            $data = ['first_name' => trim($arguments['firstName']), 'last_name' => trim($arguments['lastName'] ?? ''), 'email' => $email];
            $validator = \Validator::make($data, [
                'first_name' => 'required|string|max:255',
                'last_name'  => 'nullable|string|max:255',
                'email'      => $limited ? 'required|email' : 'required|email|unique:emails,email',
            ], [], ['first_name' => __('First Name'), 'last_name' => __('Last Name'), 'email' => __('Email')]);
            if ($validator->fails()) {
                throw new MethodError('invalidArguments', implode(' ', $validator->errors()->all()));
            }
            $existing = Email::where('email', $email)->first();
            if ($existing && $existing->customer && !$this->user->can('view', $existing->customer)) {
                throw new MethodError('forbidden', __('The specified email belongs to a customer from an inaccessible mailbox.'));
            }
            $customer = Customer::create($email, $data);
        } else {
            $customer = Customer::getByEmail($email);
            if ($customer && !$this->user->can('view', $customer)) {
                $customer = null;
            }
        }
        if (!$customer) {
            throw new MethodError('notFound', __('Customer not found'));
        }
        $conversation->changeCustomer($email, $customer, $this->user);

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $conversation->id, 'customerId' => (string) $customer->id];
    }

    /**
     * Clone Conversation (a message's menu, messageId: a customer's message or a reply): a new
     * conversation in the same mailbox for the same customer and assignee, with a copy of the
     * message and its attachments. Answers the new conversation's ID.
     */
    public function cloneMessage(array $arguments)
    {
        $id = $arguments['messageId'] ?? null;
        $original_thread = is_string($id) && ctype_digit($id) ? \App\Thread::find((int) $id) : null;
        if (!$original_thread || !in_array($original_thread->type, [\App\Thread::TYPE_CUSTOMER, \App\Thread::TYPE_MESSAGE])
            || $original_thread->state != \App\Thread::STATE_PUBLISHED
        ) {
            throw new MethodError('notFound', __('Thread not found'));
        }
        $original = $this->seen((string) $original_thread->conversation_id);

        $conversation = new Conversation();
        $conversation->type = $original->type;
        $conversation->subject = $original->subject;
        $conversation->mailbox_id = $original->mailbox_id;
        $conversation->preview = '';
        // Set before saving: PostgreSQL wants it.
        $conversation->source_via = $original->source_via;
        $conversation->source_type = $original->source_type;
        $conversation->customer_id = $original->customer_id;
        $conversation->customer_email = $original->customer ? $original->customer->getMainEmail() : $original->customer_email;
        $conversation->status = Conversation::STATUS_ACTIVE;
        $conversation->state = Conversation::STATE_PUBLISHED;
        $conversation->cc = $original_thread->cc;
        $conversation->bcc = $original_thread->bcc;
        $conversation->user_id = $original->user_id;
        $conversation->updateFolder();
        $conversation->save();

        $thread = \App\Thread::createExtended([
            'conversation_id'        => $conversation->id,
            'user_id'                => $original_thread->user_id,
            'type'                   => $original_thread->type,
            'status'                 => $conversation->status,
            'state'                  => $conversation->state,
            'body'                   => $original_thread->body,
            'headers'                => $original_thread->headers,
            'from'                   => $original_thread->from,
            'to'                     => $original_thread->to,
            'cc'                     => $original_thread->getCcArray(),
            'bcc'                    => $original_thread->getBccArray(),
            'has_attachments'        => $original_thread->has_attachments,
            'message_id'             => 'clone'.crc32(microtime()).'-'.$original_thread->message_id,
            'source_via'             => $original_thread->source_via,
            'source_type'            => $original_thread->source_type,
            'customer_id'            => $original_thread->customer_id,
            'created_by_customer_id' => $original_thread->created_by_customer_id,
        ], $conversation);
        foreach (\App\Attachment::where('thread_id', $original_thread->id)->get() as $attachment) {
            $attachment->duplicate($thread->id);
        }

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $conversation->id];
    }

    /**
     * A conversation the user sees (id), else notFound.
     */
    protected function seen($id)
    {
        $conversation = is_string($id) && ctype_digit($id) ? $this->visible(Conversation::where('id', (int) $id))->first() : null;
        if (!$conversation || !$this->user->can('view', $conversation)) {
            throw new MethodError('notFound', __('Conversation not found'));
        }

        return $conversation;
    }

    /**
     * One they may also change, in a mailbox of theirs (Move, Change Customer), else forbidden.
     */
    protected function changeable($id)
    {
        $conversation = $this->seen($id);
        if (!$this->user->can('update', $conversation) || !$conversation->mailbox->userHasAccess($this->user->id)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $conversation;
    }

    /**
     * A conversation's PatchObject, checked whole before anything changes: the properties it sets.
     */
    protected function update($conversation, $patch)
    {
        if (!$conversation || !$this->user->can('view', $conversation)) {
            throw new SetError('notFound');
        }
        if (!is_array($patch) || ($patch && array_is_list($patch))) {
            throw new SetError('invalidPatch', 'A patch is an object.');
        }
        $change = [];
        foreach ($patch as $path => $value) {
            switch ($path) {
                case 'keywords':
                    if (!is_array($value) || array_diff(array_keys($value), ['$seen', '$flagged']) || array_filter($value, fn ($on) => $on !== true)) {
                        throw new SetError('invalidProperties', 'Keywords: $seen and $flagged.', ['keywords']);
                    }
                    $change['seen'] = isset($value['$seen']);
                    $change['flagged'] = isset($value['$flagged']);
                    break;
                case 'keywords/$seen':
                case 'keywords/$flagged':
                    if (!in_array($value, [true, false, null], true)) {
                        throw new SetError('invalidProperties', 'A keyword is true, or null to remove it.', [$path]);
                    }
                    $change[$path == 'keywords/$seen' ? 'seen' : 'flagged'] = (bool) $value;
                    break;
                case 'status':
                    if (!is_int($value) || !array_key_exists($value, Conversation::$statuses)) {
                        throw new SetError('invalidProperties', __('Incorrect status'), ['status']);
                    }
                    $change['status'] = $value;
                    break;
                case 'assigneeId':
                    if ($value !== null && (!is_string($value) || !ctype_digit($value))) {
                        throw new SetError('invalidProperties', 'assigneeId is a user\'s ID, or null.', ['assigneeId']);
                    }
                    $change['assignee'] = (int) $value;
                    break;
                case 'state':
                    if (!in_array($value, [Conversation::STATE_PUBLISHED, Conversation::STATE_DELETED], true)
                        || ($value == Conversation::STATE_PUBLISHED && $conversation->state == Conversation::STATE_DRAFT)
                    ) {
                        throw new SetError('invalidProperties', 'state: to the Deleted folder ('.Conversation::STATE_DELETED.') and back ('.Conversation::STATE_PUBLISHED.').', ['state']);
                    }
                    $change['state'] = $value;
                    break;
                case 'subject':
                    if (!is_string($value) || trim($value) === '') {
                        throw new SetError('invalidProperties', 'subject is text.', ['subject']);
                    }
                    $change['subject'] = trim($value);
                    break;
                case 'isFollowing':
                    if (!is_bool($value)) {
                        throw new SetError('invalidProperties', 'isFollowing is true or false.', ['isFollowing']);
                    }
                    $change['following'] = $value;
                    break;
                case 'research/answer':
                    if (!in_array($value, [\App\Ai\Research::RESEARCH, \App\Ai\Research::GENUINE, null], true)) {
                        throw new SetError('invalidProperties', 'research/answer is research, genuine or null.', [$path]);
                    }
                    $change['research'] = $value;
                    break;
                default:
                    throw new SetError('invalidProperties', 'Not set here.', [$path]);
            }
        }

        $user = $this->user;
        if ((isset($change['status']) || isset($change['assignee']) || isset($change['subject'])) && !$user->can('update', $conversation)) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
        if (isset($change['state']) && $change['state'] != $conversation->state && !$user->can('delete', $conversation)) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
        if (!empty($change['assignee']) && !$conversation->mailbox->userHasAccess($change['assignee'])) {
            throw new SetError('invalidProperties', __('Not enough permissions'), ['assigneeId']);
        }
        if (isset($change['status']) && $change['status'] != $conversation->status && $conversation->isChatUnavailable()
            && in_array(Conversation::toMainStatus($change['status']), [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])
        ) {
            throw new SetError('forbidden', \App\Misc\ChatConversations::unavailableMessage());
        }

        // Back from Deleted first, to Deleted last; the assignee after the status (closing takes it).
        if (($change['state'] ?? null) === Conversation::STATE_PUBLISHED && $conversation->state == Conversation::STATE_DELETED) {
            $conversation->restoreFromFolder($user);
        }
        if (isset($change['status']) && $change['status'] != $conversation->status) {
            $conversation->changeStatus($change['status'], $user);
        }
        if (isset($change['assignee']) && $change['assignee'] != (int) $conversation->user_id) {
            $conversation->changeUser($change['assignee'] ?: -1, $user);
        }
        if (($change['state'] ?? null) === Conversation::STATE_DELETED && $conversation->state != Conversation::STATE_DELETED) {
            $conversation->deleteToFolder($user);
        }
        if (isset($change['subject']) && $change['subject'] !== $conversation->getSubject()) {
            $conversation->changeSubject($change['subject'], $user);
        }
        if (isset($change['seen'])) {
            $change['seen'] ? ConversationRead::markRead($conversation->id, $user) : ConversationRead::markUnread($conversation->id, $user);
        }
        if (isset($change['flagged']) && $change['flagged'] != $conversation->isStarredByUser($user->id)) {
            $change['flagged'] ? $conversation->star($user) : $conversation->unstar($user);
        }
        if (isset($change['following'])) {
            \App\Misc\ConversationActions::follow($conversation, $user, $change['following']);
        }
        if (array_key_exists('research', $change)) {
            \App\Ai\Research::answer($conversation, $change['research'], $user);
        }

        return array_values(array_unique(array_map(fn ($path) => explode('/', $path)[0], array_keys($patch))));
    }

    /**
     * Deleted forever: from the Deleted folder only, as the app.
     */
    protected function destroy($conversation)
    {
        if (!$conversation || !$this->user->can('view', $conversation)) {
            throw new SetError('notFound');
        }
        if (!$this->user->can('delete', $conversation)) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
        if ($conversation->state != Conversation::STATE_DELETED) {
            throw new SetError('forbidden', __('Only deleted conversations can be deleted forever.'));
        }
        $mailbox = $conversation->mailbox;
        $conversation->deleteForever();
        $mailbox->updateFoldersCounters();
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
                case 'status':
                    if (!is_int($value) || !array_key_exists($value, Conversation::$statuses)) {
                        throw new MethodError('invalidArguments', 'status is a conversation status.');
                    }
                    $query->where('conversations.status', $value);
                    break;
                case 'assigneeId':
                    $value === null ? $query->whereNull('conversations.user_id') : $query->where('conversations.user_id', is_string($value) ? (int) $value : 0);
                    break;
                case 'customerId':
                    $query->where('conversations.customer_id', is_string($value) ? (int) $value : 0);
                    break;
                case 'state':
                    if (!is_int($value)) {
                        throw new MethodError('invalidArguments', 'state is a conversation state.');
                    }
                    $query->where('conversations.state', $value);
                    break;
                case 'number':
                    // As shown (App\Misc\Addresses::findConversation()).
                    $query->where(config('app.custom_number') ? 'conversations.number' : 'conversations.id', is_string($value) ? (int) $value : 0);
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

    /**
     * A search (Conversation/query with text): the search page's conditions besides the text
     * (mailboxId, assigneeId, customerId, statuses, states, subject, body, hasAttachment,
     * attachmentName, type, number, isFollowing, id, after, before) as its filters, the index's
     * search (App\Search\ConversationSearch) or, without it, Conversation::search(). A
     * conversation's number (#123) is that conversation.
     */
    protected function search(array $filter, $sort)
    {
        if (!is_string($filter['text'])) {
            throw new MethodError('invalidArguments', 'text is text.');
        }
        $q = trim($filter['text']);
        $text = function ($value, $name) {
            if (!is_string($value)) {
                throw new MethodError('invalidArguments', $name.' is text.');
            }

            return trim($value);
        };
        $codes = function ($value, $known, $name) {
            if (!is_array($value) || !array_is_list($value) || array_filter($value, fn ($code) => !is_int($code) || !array_key_exists($code, $known))) {
                throw new MethodError('invalidArguments', $name.' is a list of codes.');
            }

            return $value;
        };
        $filters = [];
        foreach ($filter as $name => $value) {
            switch ($name) {
                case 'text':
                    break;
                case 'mailboxId':
                    $filters['mailbox'] = is_string($value) && ctype_digit($value) ? (int) $value : 0;
                    break;
                case 'assigneeId':
                    $filters['assigned'] = $value === null ? Conversation::USER_UNASSIGNED : (is_string($value) && ctype_digit($value) ? (int) $value : 0);
                    break;
                case 'customerId':
                    $filters['customer'] = is_string($value) && ctype_digit($value) ? (int) $value : 0;
                    break;
                case 'statuses':
                    $filters['status'] = $codes($value, Conversation::$statuses, $name);
                    break;
                case 'states':
                    $filters['state'] = $codes($value, Conversation::$states, $name);
                    break;
                case 'subject':
                case 'body':
                    $filters[$name] = $text($value, $name);
                    break;
                case 'attachmentName':
                    $filters['attachment name'] = $text($value, $name);
                    break;
                case 'hasAttachment':
                    $filters['attachments'] = $this->boolean($value) ? 'yes' : 'no';
                    break;
                case 'type':
                    $filters['type'] = $codes([$value], Conversation::$types, $name)[0];
                    break;
                case 'number':
                case 'id':
                    if (!is_int($value) && !(is_string($value) && ctype_digit(trim($value)))) {
                        throw new MethodError('invalidArguments', $name.' is a number.');
                    }
                    $filters[$name] = (int) $value;
                    break;
                case 'isFollowing':
                    if ($this->boolean($value)) {
                        $filters['following'] = 'yes';
                    }
                    break;
                case 'after':
                case 'before':
                    if (!is_string($value) || !strtotime($value)) {
                        throw new MethodError('invalidArguments', $name.' is a date.');
                    }
                    $filters[$name] = date('Y-m-d', strtotime($value));
                    break;
                default:
                    throw new MethodError('unsupportedFilter', 'Unknown filter: '.$name);
            }
        }
        // Only what they may see (their own when they only see those assigned to them).
        if ($this->user->canSeeOnlyAssignedConversations()) {
            $filters['assigned'] = $this->user->id;
        }

        $query = null;
        if (preg_match('/^#(\d+)$/', $q, $m)) {
            $query = $this->visible(Conversation::where('conversations.'.Conversation::numberFieldName(), (int) $m[1]));
            $query = (clone $query)->exists() ? $query->orderBy('conversations.id') : null;
        }
        if (!$query) {
            $request = new \Illuminate\Http\Request(['sorting' => ['sort_by' => SearchQuery::parse($q)->hasTerms() ? 'relevance' : 'date', 'order' => 'desc']]);
            $query = ConversationSearch::available()
                ? ConversationSearch::query($q, $filters, $this->user, null, $request)
                : Conversation::search($q, $filters, $this->user, null, [], $request);
            $this->visible($query);
            // A mailbox they can't see: none (the search would look in all of theirs).
            if (array_key_exists('mailbox', $filters)) {
                $query->where('conversations.mailbox_id', $filters['mailbox']);
            }
        }
        if ($sort) {
            $query->reorder();
            $this->sort($query, $sort);
        }

        return $query;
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
        $following = array_flip(\App\Follower::where('user_id', $this->user->id)->whereIn('conversation_id', $conversations->pluck('id'))->pluck('conversation_id')->all());
        foreach ($conversations as $conversation) {
            $id = $conversation->id;
            $open = in_array($conversation->status, [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING]) && $conversation->state == Conversation::STATE_PUBLISHED;
            $folders = array_merge($this->folderIds($conversation, $conversation->user_id == $this->user->id && $open, $indirect[$id] ?? collect()), $all[$id] ?? []);
            $customer = $conversation->customer;
            $language = \App\Ai\Settings::language($conversation->mailbox_cached, $this->user);
            $summary = \App\Ai\Summaries::get($conversation, $language) ?: \App\Ai\Summaries::getAny($conversation, $language);
            $one_liner = trim($summary['one_liner'] ?? '');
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
                    'id'       => $conversation->customer_id ? (string) $conversation->customer_id : null,
                    'name'     => $customer ? $customer->getFullName(true) : (string) $conversation->customer_email,
                    'email'    => (string) $conversation->customer_email,
                    'initials' => $customer ? (mb_strtoupper(mb_substr((string) $customer->first_name, 0, 1).mb_substr((string) $customer->last_name, 0, 1)) ?: mb_strtoupper(mb_substr((string) $customer->getMainEmail(), 0, 1))) : '',
                    'photoUrl' => $customer && $customer->photo_url ? $customer->getPhotoUrl() : null,
                ],
                'subject'           => (string) $conversation->getSubject(),
                'translatedSubject' => $subjects[$id] ?? null,
                'preview'           => (string) $conversation->preview,
                // What the list shows: its summary's line, else the preview (in their language).
                'listPreview'       => (string) ($one_liner ?: ($previews[$id] ?? $conversation->preview)),
                'keywords'          => (object) array_filter(['$seen' => !isset($unread[$id]), '$flagged' => in_array($this->starredFolderId($conversation->mailbox_id), $folders, true)]),
                'messageCount'      => (int) $conversation->threads_count,
                'hasAttachment'     => (bool) $conversation->has_attachments,
                // Who started it and who replied last: customer or user.
                'createdBy'         => Conversation::$persons[$conversation->source_via] ?? null,
                'lastReplyBy'       => Conversation::$persons[$conversation->last_reply_from] ?? null,
                // Deleted for good at retention unless restored (or the customer writes again).
                'isExpired'         => $conversation->expired_at !== null && $conversation->state == Conversation::STATE_DELETED,
                'lastActivityAt'    => self::date($conversation->last_activity_at),
                'lastReplyAt'       => self::date($conversation->last_reply_at),
                'lastSentAt'        => self::date($conversation->last_sent_at),
                'closedAt'          => self::date($conversation->closed_at),
                'updatedAt'         => self::date($conversation->updated_at),
                'userUpdatedAt'     => self::date($conversation->user_updated_at),
                'createdAt'         => self::date($conversation->created_at),
                // What opening it shows, in short (what the browser keeps of it: App\Inbox\Sync::paneVersions()).
                'paneVersion'       => $panes[$id] ?? null,
                // The AI's summary (App\Ai\Summaries) in their language, else another: where it stands, and
                // for a long one what's been tried and what's open.
                'summary'           => $one_liner !== '' ? [
                    'oneLiner'   => $one_liner,
                    'background' => array_values(array_filter(array_map(fn ($line) => trim(preg_replace('/^[-*]\s+/', '', trim($line))), preg_split('/\r\n|\r|\n/', trim($summary['background'] ?? ''))), fn ($line) => $line !== '')),
                    'at'         => self::date($summary['at'] ?? null),
                ] : null,
                // Whether it reads like research, and the unpublished details it asks for (App\Ai\Research).
                'research'          => \App\Ai\Research::warning($conversation),
                // The user follows it (its notifications).
                'isFollowing'       => isset($following[$id]),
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
