<?php

namespace App\Jmap\Types;

use App\Attachment;
use App\Jmap\Blobs;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\TeamMessage;

/**
 * The messages of the team chat rooms the user can open (App\TeamMessage), in the order written:
 * a room's (query, filter: mailboxId, isPinned), a window of them at a time (position, negative
 * from the newest, or anchor and anchorOffset around one). Its text as written (body) and as
 * shown (bodyHtml: #1234 linking the conversations the user may see, mentions in bold). Written
 * (set, create: mailboxId, body, attachments uploaded first: blobId and name) and pinned for
 * everyone (update: isPinned); not deleted.
 */
class TeamMessages extends Type
{
    const PROPERTIES = ['id', 'mailboxId', 'userId', 'author', 'body', 'bodyHtml', 'createdAt', 'isPinned', 'attachments'];

    /**
     * The most messages a query gives at once.
     */
    const WINDOW = 300;

    const MAX_BODY = 20000;
    const MAX_FILES = 10;

    protected $rooms = null;

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $rooms = $this->rooms();
        $messages = TeamMessage::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->whereIn('mailbox_id', $rooms->keys()->all() ?: [0])
            ->with(['user', 'attachments'])->get();
        $members = [];
        $objects = [];
        foreach ($messages as $message) {
            $mailbox = $rooms[$message->mailbox_id];
            $members[$mailbox->id] ??= TeamMessage::members($mailbox);
            $objects[$message->id] = $this->object($message, $mailbox, $members[$mailbox->id]);
        }

        return $this->found($objects, $ids, $properties, $this->state());
    }

    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        if (!is_array($filter) || !is_string($filter['mailboxId'] ?? null) || array_diff(array_keys($filter), ['mailboxId', 'isPinned'])
            || (array_key_exists('isPinned', $filter) && !is_bool($filter['isPinned']))) {
            throw new MethodError('unsupportedFilter', 'Messages are queried by mailboxId, and isPinned.');
        }
        $sort = $arguments['sort'] ?? null;
        if ($sort !== null && $sort != [['property' => 'createdAt', 'isAscending' => true]]) {
            throw new MethodError('unsupportedSort', 'Messages come in the order written (createdAt, ascending).');
        }
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? self::WINDOW;
        $anchor = $arguments['anchor'] ?? null;
        $anchor_offset = $arguments['anchorOffset'] ?? 0;
        if (!is_int($position) || !is_int($limit) || $limit < 0 || !is_int($anchor_offset) || ($anchor !== null && !is_string($anchor))) {
            throw new MethodError('invalidArguments', 'position, limit and anchorOffset are numbers, anchor an ID.');
        }
        $mailbox_id = $filter['mailboxId'];
        $query = TeamMessage::where('mailbox_id', ctype_digit($mailbox_id) && $this->rooms()->has((int) $mailbox_id) ? (int) $mailbox_id : 0);
        if (array_key_exists('isPinned', $filter)) {
            $filter['isPinned'] ? $query->whereNotNull('pinned_at') : $query->whereNull('pinned_at');
        }
        $total = (clone $query)->count();
        if ($anchor !== null) {
            if (!ctype_digit($anchor) || !(clone $query)->whereKey($anchor)->exists()) {
                throw new MethodError('anchorNotFound');
            }
            $position = max(0, (clone $query)->where('id', '<', $anchor)->count() + $anchor_offset);
        } elseif ($position < 0) {
            $position = max(0, $total + $position);
        }
        $ids = $query->orderBy('id')->offset($position)->limit(min($limit, self::WINDOW))->pluck('id');

        $response = [
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => $this->state(),
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => $ids->map(fn ($id) => (string) $id)->all(),
        ];
        if (!empty($arguments['calculateTotal'])) {
            $response['total'] = $total;
        }
        if ($limit > self::WINDOW) {
            $response['limit'] = self::WINDOW;
        }

        return $response;
    }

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
        $state = $this->state();

        $created = [];
        $not_created = [];
        foreach ($create as $creation_id => $properties) {
            try {
                $created[$creation_id] = $this->create($properties);
            } catch (SetError $e) {
                $not_created[$creation_id] = $e->toArray();
            }
        }
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            try {
                $this->update((string) $id, $patch);
                $updated[$id] = null;
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }
        $not_destroyed = [];
        foreach ($destroy as $id) {
            $not_destroyed[$id] = (new SetError('forbidden', 'Messages are not deleted.'))->toArray();
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $state,
            'newState'     => $this->state(),
            'created'      => $created ?: null,
            'notCreated'   => $not_created ?: null,
            'updated'      => $updated ?: null,
            'notUpdated'   => $not_updated ?: null,
            'destroyed'    => null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    /**
     * Changes with each message written or pinned in the user's rooms.
     */
    public function state()
    {
        $row = TeamMessage::whereIn('mailbox_id', $this->rooms()->keys()->all() ?: [0])
            ->selectRaw('MAX(id) AS last_id, MAX(updated_at) AS updated, COUNT(*) AS total')->first();

        return substr(sha1(json_encode([$row->last_id ?? null, $row->updated ?? null, $row->total ?? 0])), 0, 16);
    }

    /**
     * A message written: its files stored encrypted, as its text; the room read by its writer, the
     * teammates it mentions notified, everyone's room following (realtime).
     */
    protected function create($properties)
    {
        if (!is_array($properties) || array_diff(array_keys($properties), ['mailboxId', 'body', 'attachments'])) {
            throw new SetError('invalidProperties', 'A message has mailboxId, body and attachments.', array_values(array_diff(array_keys((array) $properties), ['mailboxId', 'body', 'attachments'])));
        }
        $mailbox_id = $properties['mailboxId'] ?? null;
        $mailbox = is_string($mailbox_id) && ctype_digit($mailbox_id) ? $this->rooms()->get((int) $mailbox_id) : null;
        if (!$mailbox) {
            throw new SetError('invalidProperties', 'mailboxId is a room the user can open.', ['mailboxId']);
        }
        $body = $properties['body'] ?? '';
        if (!is_string($body) || mb_strlen($body) > self::MAX_BODY) {
            throw new SetError('invalidProperties', 'body is text of at most '.self::MAX_BODY.' characters.', ['body']);
        }
        $files = $properties['attachments'] ?? [];
        if (!is_array($files) || !array_is_list($files) || count($files) > self::MAX_FILES
            || array_filter($files, fn ($file) => !is_array($file) || !is_string($file['blobId'] ?? null) || !is_string($file['name'] ?? null) || trim($file['name']) === '')) {
            throw new SetError('invalidProperties', 'attachments are at most '.self::MAX_FILES.' files, each a blobId and a name.', ['attachments']);
        }
        $body = trim($body);
        if ($body === '' && !$files) {
            throw new SetError('invalidProperties', 'Nothing to send.', ['body']);
        }
        $contents = [];
        foreach ($files as $i => $file) {
            $contents[$i] = Blobs::get($this->user, $file['blobId']);
            if ($contents[$i] === null) {
                throw new SetError('blobNotFound', 'No such blob: '.$file['blobId'].'.', ['attachments']);
            }
        }

        $user = $this->user;
        $saved_files = [];
        try {
            $message = \DB::transaction(function () use ($mailbox, $user, $body, $files, $contents, &$saved_files) {
                $message = TeamMessage::create(['mailbox_id' => $mailbox->id, 'user_id' => $user->id, 'body' => $body]);
                // Files are stored encrypted, as the text (OpenController::downloadAttachment() decrypts them).
                foreach ($files as $i => $file) {
                    $mime_type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents[$i]) ?: 'application/octet-stream';
                    $file_name = \Helper::sanitizeUploadedFileName($file['name'], null, $contents[$i], $mime_type);
                    $attachment = Attachment::create($file_name, $mime_type, null, \Crypt::encryptString($contents[$i]), null, false, null, $user->id, \Helper::UPLOAD_MODE_DEFAULT, true);
                    // Refused (an unsafe SVG).
                    if ($attachment === false) {
                        throw new SetError('invalidProperties', __('Unsupported file type'), ['attachments']);
                    }
                    if (!$attachment || !$attachment->fileExists()) {
                        throw new \RuntimeException('Could not store team chat attachment.');
                    }
                    $saved_files[] = $attachment->getStorageFilePath();
                    $attachment->team_message_id = $message->id;
                    $attachment->size = strlen($contents[$i]);
                    $attachment->save();
                }

                return $message;
            });
        } catch (\Throwable $e) {
            foreach ($saved_files as $path) {
                try {
                    Attachment::getDisk()->delete($path);
                } catch (\Throwable $cleanup_error) {
                    \Helper::logException($cleanup_error, '[TeamMessages::create()]');
                }
            }
            // The files stay uploaded: sent again, the message goes.
            throw $e;
        }
        foreach ($files as $file) {
            Blobs::delete($user, $file['blobId']);
        }
        TeamMessage::readBy($user, $mailbox->id);

        // Mentioned teammates are notified; everyone's room and unread count follow.
        $members = TeamMessage::members($mailbox);
        foreach (TeamMessage::mentioned($body, $members) as $member) {
            if ($member->id != $user->id) {
                $member->notify(new \App\Notifications\TeamMentionNotification($message));
                $member->clearWebsiteNotificationsCache();
            }
        }
        \App\Events\RealtimeTeamMessage::dispatchSelf($message);
        \Eventy::action('team_chat.message_created', $message);

        return $this->object($message->load(['user', 'attachments']), $mailbox, $members);
    }

    /**
     * Pinned for everyone in the room, or not any more.
     */
    protected function update($id, $patch)
    {
        $message = ctype_digit($id) ? TeamMessage::whereIn('mailbox_id', $this->rooms()->keys()->all() ?: [0])->find($id) : null;
        if (!$message) {
            throw new SetError('notFound');
        }
        if (!is_array($patch) || array_keys($patch) != ['isPinned'] || !is_bool($patch['isPinned'])) {
            throw new SetError('invalidProperties', 'Only isPinned is changed.', array_keys((array) $patch));
        }
        if ($patch['isPinned'] != (bool) $message->pinned_at) {
            $message->pinned_at = $patch['isPinned'] ? now() : null;
            $message->pinned_by_user_id = $patch['isPinned'] ? $this->user->id : null;
            $message->save();
            \App\Events\RealtimeTeamMessage::dispatchSelf($message);
        }
    }

    protected function object(TeamMessage $message, $mailbox, $members)
    {
        $author = $message->user;

        return [
            'id'          => (string) $message->id,
            'mailboxId'   => (string) $message->mailbox_id,
            'userId'      => $message->user_id ? (string) $message->user_id : null,
            'author'      => [
                'name'     => $author ? (string) $author->getFullName() : '',
                'initials' => $author ? (string) $author->getInitials() : '',
                'photoUrl' => $author ? ($author->getPhotoUrl(false) ?: null) : null,
            ],
            'body'        => (string) $message->body,
            'bodyHtml'    => TeamMessage::html($message->body, $mailbox, $this->user, $members),
            'createdAt'   => self::date($message->created_at),
            'isPinned'    => (bool) $message->pinned_at,
            'attachments' => $message->attachments->map(fn ($attachment) => [
                'id'   => (string) $attachment->id,
                'name' => (string) $attachment->file_name,
                'size' => (int) $attachment->size,
                'type' => (string) $attachment->mime_type,
                'url'  => $attachment->url(),
            ])->values()->all(),
        ];
    }

    /**
     * The rooms the user can open, by mailbox ID.
     */
    protected function rooms()
    {
        if ($this->rooms === null) {
            $this->rooms = TeamMessage::rooms($this->user)->keyBy('id');
        }

        return $this->rooms;
    }
}
