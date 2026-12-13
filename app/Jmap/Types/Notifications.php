<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Misc\Helper;
use App\Notifications\TeamMentionNotification;
use App\Notifications\WebsiteNotification;
use App\User;

/**
 * The user's notifications (the sidebar's bell, js/app/notifications.js): what happened in
 * conversations they're notified of (App\Notifications\WebsiteNotification) and mentions in team
 * chats (TeamMentionNotification). Newest first (query, filter isRead), read one by one (set:
 * isRead) or all at once (readAll). Each says what happened and who did it, with the start of the
 * message; one whose conversation the user no longer sees keeps its line, without the message.
 */
class Notifications extends Type
{
    const PROPERTIES = ['id', 'kind', 'isRead', 'createdAt', 'text', 'personName', 'person', 'preview', 'conversationId', 'messageId', 'mailboxId'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $uuids = array_values(array_filter($ids, fn ($id) => \Str::isUuid($id)));
        $notifications = $uuids ? $this->user->notifications()->whereIn('id', $uuids)->get() : [];
        $objects = [];
        foreach (WebsiteNotification::fetchNotificationsData($notifications, $this->user) as $entry) {
            $objects[$entry['notification']->id] = $this->object($entry);
        }

        return $this->found($objects, $ids, $properties, $this->state());
    }

    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        if ($filter !== null && (!is_array($filter) || array_keys($filter) != ['isRead'] || !is_bool($filter['isRead']))) {
            throw new MethodError('unsupportedFilter', 'Notifications are filtered by isRead.');
        }
        $sort = $arguments['sort'] ?? null;
        if ($sort !== null && (!is_array($sort) || count($sort) != 1 || ($sort[0]['property'] ?? null) !== 'createdAt' || ($sort[0]['isAscending'] ?? true) !== false)) {
            throw new MethodError('unsupportedSort', 'Notifications come newest first (createdAt, not ascending).');
        }
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? User::WEBSITE_NOTIFICATIONS_PAGE_SIZE;
        if (!is_int($position) || $position < 0 || !is_int($limit) || $limit < 0) {
            throw new MethodError('invalidArguments', 'position and limit are positive numbers.');
        }
        $query = $this->user->notifications();
        if ($filter !== null && $filter['isRead']) {
            $query->whereNotNull('read_at');
        } elseif ($filter !== null) {
            $query->whereNull('read_at');
        }
        $total = !empty($arguments['calculateTotal']) ? (clone $query)->reorder()->count() : null;
        // Those of the same second in one order, page after page.
        $ids = $limit ? $query->orderBy('id', 'desc')->offset($position)->limit(min($limit, Session::MAX_OBJECTS_IN_GET))->pluck('id')->all() : [];

        return array_filter([
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => $this->state(),
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => array_map('strval', $ids),
            'total'               => $total,
        ], fn ($value) => $value !== null);
    }

    /**
     * Read or unread (update: isRead); notifications aren't created or destroyed here.
     */
    public function set(array $arguments)
    {
        if (!empty($arguments['create']) || !empty($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'Notifications are only updated (isRead).');
        }
        $update = $arguments['update'] ?? [];
        if (!is_array($update) || ($update && array_is_list($update))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $state = $this->state();
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            $notification = \Str::isUuid($id) ? $this->user->notifications()->where('id', $id)->first() : null;
            if (!$notification) {
                $not_updated[$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            if (!is_array($patch) || array_keys($patch) != ['isRead'] || !is_bool($patch['isRead'])) {
                $not_updated[$id] = (new SetError('invalidProperties', 'Only isRead is changed.', array_keys((array) $patch)))->toArray();
                continue;
            }
            if ($patch['isRead'] != (bool) $notification->read_at) {
                $notification->read_at = $patch['isRead'] ? now() : null;
                $notification->save();
            }
            $updated[$id] = null;
        }
        if ($updated) {
            $this->user->clearWebsiteNotificationsCache();
        }

        return [
            'accountId'  => Session::ACCOUNT_ID,
            'oldState'   => $state,
            'newState'   => $this->state(),
            'updated'    => $updated ?: null,
            'notUpdated' => $not_updated ?: null,
        ];
    }

    /**
     * Mark All as Read: every unread notification of the user's.
     */
    public function readAll(array $arguments)
    {
        $state = $this->state();
        $count = $this->user->unreadNotifications()->update(['read_at' => now()]);
        if ($count) {
            $this->user->clearWebsiteNotificationsCache();
        }

        return ['accountId' => Session::ACCOUNT_ID, 'oldState' => $state, 'newState' => $this->state(), 'count' => $count];
    }

    /**
     * Changes with every notification that comes and each one read.
     */
    public function state()
    {
        $row = $this->user->notifications()->reorder()->toBase()
            ->selectRaw('count(*) as total, count(read_at) as seen, max(created_at) as latest, max(read_at) as last_read')->first();

        return implode('-', [(int) $row->total, (int) $row->seen, $row->latest ? strtotime($row->latest) : 0, $row->last_read ? strtotime($row->last_read) : 0]);
    }

    /**
     * A notification as WebsiteNotification::fetchNotificationsData() found it.
     */
    protected function object(array $entry)
    {
        $notification = $entry['notification'];
        $object = [
            'id'        => (string) $notification->id,
            'isRead'    => (bool) $notification->read_at,
            'createdAt' => self::date($entry['created_at']),
            'preview'   => Helper::textPreview($entry['last_thread_body']),
        ];
        if (!empty($entry['team_message'])) {
            $message = $entry['team_message'];

            return $object + [
                'kind'           => 'mention',
                'text'           => TeamMentionNotification::description($message),
                'personName'     => $message->user ? $message->user->getFullName() : '',
                'person'         => $this->person($message->user),
                'conversationId' => null,
                'messageId'      => null,
                'mailboxId'      => (string) $message->mailbox_id,
            ];
        }
        $conversation = $entry['conversation'];
        $thread = $entry['thread'];
        // As Thread::getActionDescription() says it, as text.
        $name = (string) $thread->getActionPerson($conversation->number) ?: __('System');
        $did_this = $thread->getActionText($conversation->number, false, false, null, $name, $this->user);
        $person = $this->person(\Eventy::filter('web_notification.person', $thread->getPerson(true), $entry));
        // Someone without a name: the system, as the line says.
        if ($person && $person['initials'] === '') {
            $person['initials'] = mb_strtoupper(mb_substr($name, 0, 1));
        }

        return $object + [
            'kind'           => 'conversation',
            'text'           => __($did_this, ['person' => $name, 'did_this' => $did_this]),
            'personName'     => $name,
            'person'         => $person,
            'conversationId' => (string) $conversation->id,
            'messageId'      => (string) $thread->id,
            'mailboxId'      => (string) $conversation->mailbox_id,
        ];
    }

    /**
     * Who it's from, for their picture: a user or a customer.
     */
    protected function person($person)
    {
        if (!$person) {
            return null;
        }
        $is_customer = method_exists($person, 'getMainEmail');
        $initials = mb_strtoupper(mb_substr((string) $person->first_name, 0, 1).mb_substr((string) $person->last_name, 0, 1));
        if ($initials === '' && $is_customer) {
            $initials = mb_strtoupper(mb_substr((string) $person->getMainEmail(), 0, 1));
        }

        return [
            'name'     => (string) ($is_customer ? $person->getFullName(true) : $person->getFullName()),
            'initials' => $initials,
            'photoUrl' => $person->photo_url ? $person->getPhotoUrl() : null,
        ];
    }
}
