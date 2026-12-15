<?php

namespace App\Jmap\Types;

use App\Attachment;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\TeamMessage;

/**
 * The team chat rooms the user can open, one per mailbox they see (App\TeamMessage): its name,
 * the messages by others they haven't read (how many, and the newest in short: newestUnread, unless
 * they muted the mailbox) and the last one they read, its members (as they
 * are mentioned: @mentionName), its newest files and whether Team Chat opens it for the user
 * (isCurrent: the one they opened last). Reading a room moves its marker forward (set, update:
 * lastReadId), which reads the user's mentions up to there too; opening one makes it current
 * (isCurrent: true).
 */
class TeamRooms extends Type
{
    const PROPERTIES = ['id', 'name', 'unread', 'newestUnread', 'lastReadId', 'isCurrent', 'members', 'recentFiles'];

    /**
     * How many files recentFiles lists.
     */
    const FILES = 6;

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $wanted = $properties ?? self::PROPERTIES;
        $rooms = TeamMessage::rooms($this->user);
        if ($ids !== null) {
            $rooms = $rooms->whereIn('id', array_map('intval', array_filter($ids, 'ctype_digit')));
        }
        $unread = TeamMessage::unreadCounts($this->user, $rooms->pluck('id')->all());
        $newest = in_array('newestUnread', $wanted) ? TeamMessage::newestUnread($this->user, $rooms->pluck('id')->all()) : [];
        $current = TeamMessage::roomFor($this->user);
        $objects = [];
        foreach ($rooms as $mailbox) {
            $last_read_id = TeamMessage::lastReadId($mailbox->id, $this->user->id);
            $objects[$mailbox->id] = [
                'id'           => (string) $mailbox->id,
                'name'         => (string) $mailbox->name,
                'unread'       => $unread[$mailbox->id] ?? 0,
                'newestUnread' => $newest[$mailbox->id] ?? null,
                'lastReadId'   => $last_read_id ? (string) $last_read_id : null,
                'isCurrent'    => $current && $current->id == $mailbox->id,
                'members'      => in_array('members', $wanted) ? $this->members($mailbox) : [],
                'recentFiles'  => in_array('recentFiles', $wanted) ? $this->files($mailbox) : [],
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    public function set(array $arguments)
    {
        if (!empty($arguments['create']) || !empty($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'Rooms are only updated (lastReadId, isCurrent).');
        }
        $update = $arguments['update'] ?? [];
        if (!is_array($update) || ($update && array_is_list($update))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $rooms = TeamMessage::rooms($this->user)->pluck('id')->all();
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                if (!ctype_digit($id) || !in_array((int) $id, $rooms)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_diff(array_keys($patch), ['lastReadId', 'isCurrent'])) {
                    throw new SetError('invalidProperties', 'Only lastReadId and isCurrent are changed.', array_keys((array) $patch));
                }
                if (array_key_exists('isCurrent', $patch) && $patch['isCurrent'] !== true) {
                    throw new SetError('invalidProperties', 'A room is made current (true); another one opened stops it being.', ['isCurrent']);
                }
                // A message of the room's; the marker doesn't move back.
                $message = null;
                if (array_key_exists('lastReadId', $patch)) {
                    $message = is_string($patch['lastReadId']) && ctype_digit($patch['lastReadId']) ? TeamMessage::where('mailbox_id', $id)->find($patch['lastReadId']) : null;
                    if (!$message) {
                        throw new SetError('invalidProperties', 'lastReadId is a message in the room.', ['lastReadId']);
                    }
                }
                if ($message) {
                    TeamMessage::readBy($this->user, (int) $id, $message->id);
                }
                if (isset($patch['isCurrent'])) {
                    TeamMessage::open($this->user, (int) $id);
                }
                $updated[$id] = null;
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }

        return [
            'accountId'  => Session::ACCOUNT_ID,
            'oldState'   => null,
            'newState'   => $this->get(['ids' => null, 'properties' => ['unread', 'lastReadId']])['state'],
            'updated'    => $updated ?: null,
            'notUpdated' => $not_updated ?: null,
        ];
    }

    protected function members($mailbox)
    {
        return TeamMessage::members($mailbox)->map(fn ($member) => [
            'id'          => (string) $member->id,
            'name'        => (string) $member->getFullName(),
            'firstName'   => (string) $member->first_name,
            'initials'    => (string) $member->getInitials(),
            'photoUrl'    => $member->getPhotoUrl(false) ?: null,
            'mentionName' => (string) TeamMessage::mentionName($member),
        ])->all();
    }

    protected function files($mailbox)
    {
        $files = Attachment::whereIn('team_message_id', TeamMessage::where('mailbox_id', $mailbox->id)->select('id'))
            ->orderBy('id', 'desc')->limit(self::FILES)->get();
        $authors = \App\User::whereIn('id', $files->pluck('user_id')->filter()->unique())->get()->keyBy('id');

        return $files->map(fn ($file) => [
            'id'         => (string) $file->id,
            'name'       => (string) $file->file_name,
            'size'       => (int) $file->size,
            'url'        => $file->url(),
            'authorName' => isset($authors[$file->user_id]) ? (string) $authors[$file->user_id]->getFullName() : null,
        ])->all();
    }
}
