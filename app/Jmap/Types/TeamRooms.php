<?php

namespace App\Jmap\Types;

use App\Attachment;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\TeamMessage;

/**
 * The team chat rooms the user can open, one per mailbox they see (App\TeamMessage): its name,
 * the messages by others they haven't read and the last one they read, its members (as they
 * are mentioned: @mentionName) and its newest files. Reading a room moves its marker forward
 * (set, update: lastReadId), which reads the user's mentions up to there too.
 */
class TeamRooms extends Type
{
    const PROPERTIES = ['id', 'name', 'unread', 'lastReadId', 'members', 'recentFiles'];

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
        $objects = [];
        foreach ($rooms as $mailbox) {
            $last_read_id = TeamMessage::lastReadId($mailbox->id, $this->user->id);
            $objects[$mailbox->id] = [
                'id'          => (string) $mailbox->id,
                'name'        => (string) $mailbox->name,
                'unread'      => $unread[$mailbox->id] ?? 0,
                'lastReadId'  => $last_read_id ? (string) $last_read_id : null,
                'members'     => in_array('members', $wanted) ? $this->members($mailbox) : [],
                'recentFiles' => in_array('recentFiles', $wanted) ? $this->files($mailbox) : [],
            ];
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    public function set(array $arguments)
    {
        if (!empty($arguments['create']) || !empty($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'Rooms are only updated (lastReadId).');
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
                if (!is_array($patch) || array_keys($patch) != ['lastReadId'] || !is_string($patch['lastReadId'])) {
                    throw new SetError('invalidProperties', 'Only lastReadId is changed.', array_keys((array) $patch));
                }
                // A message of the room's; the marker doesn't move back.
                $message = ctype_digit($patch['lastReadId']) ? TeamMessage::where('mailbox_id', $id)->find($patch['lastReadId']) : null;
                if (!$message) {
                    throw new SetError('invalidProperties', 'lastReadId is a message in the room.', ['lastReadId']);
                }
                TeamMessage::readBy($this->user, (int) $id, $message->id);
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
