<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\MailboxSettings as Pages;
use App\Nostr\Announcer;
use App\Nostr\Diagnostics;
use App\Nostr\Keys;
use App\Nostr\ListenerStatus;
use App\Nostr\MailboxKey;
use App\Nostr\NostrEvent;
use App\Nostr\NostrMailbox;
use Illuminate\Support\Facades\Validator;

/**
 * A mailbox's Nostr channel (App\Nostr, js/app/mailboxchannels.js), by the mailbox's ID, for those
 * who may change the mailbox: on or off (isEnabled), its relays, its public profile (profileName,
 * profileAbout, nip05) and the file its address's domain serves (nip05File); its identity (the key
 * and what came and went), the listener, legacy messages, retired keys and its automatic messages.
 * set saves the settings with the Save button; its other methods make, import and replace the key,
 * show the private key, delete a retired one (those three with the user's password), check the
 * relays and publish the profile now. What is refused answers why (error).
 */
class MailboxNostr extends Type
{
    const PROPERTIES = [
        'id', 'isEnabled', 'inboxRelays', 'announceRelays', 'profileName', 'profileAbout', 'nip05', 'nip05File', 'identity', 'listener',
        'legacy', 'retiredKeys', 'automaticMessages',
    ];

    const SETTINGS = ['isEnabled', 'inboxRelays', 'announceRelays', 'profileName', 'profileAbout', 'nip05'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $mailbox) {
            if ($this->visible($mailbox)) {
                $objects[$mailbox->id] = $this->object($mailbox, $properties ?? self::PROPERTIES);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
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
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s Nostr channel comes with the mailbox.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'Turn it off instead.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), self::SETTINGS)) {
                    throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $patch), self::SETTINGS)));
                }
                $this->save(NostrMailbox::forMailbox($mailbox->id), $patch);
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * The mailbox's first key (mailboxId): a new one, or imported (nsec, or hex). Answers its
     * public key (npub) and what to do next (message), or why not (error).
     */
    public function generateKey(array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if ($cfg->pubkey) {
            return ['error' => __('This mailbox already has a key. Use "Replace the key" below, which asks for your password.')];
        }
        $cfg->setPrivateKey(Keys::generatePrivateKey());
        $cfg->save();

        return ['npub' => $cfg->getNpub(), 'message' => __('The mailbox now has a keypair. Its public key is :npub. Back it up with "Show private key" before sharing it.', ['npub' => $cfg->getNpub()]), 'error' => null];
    }

    public function importKey(#[\SensitiveParameter] array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if ($cfg->pubkey) {
            return ['error' => __('This mailbox already has a key. Use "Replace the key" below, which asks for your password.')];
        }
        $hex = Keys::toHex((string) ($arguments['nsec'] ?? ''), 'priv');
        if (!$hex) {
            return ['error' => __('This is not a valid private key (nsec or hex).')];
        }
        if ($this->keyUsed(Keys::pubkeyFromPrivate($hex))) {
            return ['error' => __('This key is already used by a mailbox.')];
        }
        $cfg->setPrivateKey($hex);
        $cfg->save();

        return ['npub' => $cfg->getNpub(), 'message' => __('The mailbox now has a keypair. Its public key is :npub. Back it up with "Show private key" before sharing it.', ['npub' => $cfg->getNpub()]), 'error' => null];
    }

    /**
     * Replaces the key (mailboxId; nsec to import one, else a new one; the user's password, and
     * REPLACE typed): the current one is retired, still receiving and answering its conversations.
     */
    public function replaceKey(#[\SensitiveParameter] array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if (!$cfg->pubkey) {
            return ['error' => __('There is no key to replace yet.')];
        }
        if ($error = $this->refusedDangerous($arguments, 'REPLACE')) {
            return ['error' => $error];
        }
        $nsec = (string) ($arguments['nsec'] ?? '');
        if ($nsec !== '') {
            $hex = Keys::toHex($nsec, 'priv');
            if (!$hex) {
                return ['error' => __('This is not a valid private key (nsec or hex).')];
            }
            $new_pubkey = Keys::pubkeyFromPrivate($hex);
            if ($new_pubkey === $cfg->pubkey || $this->keyUsed($new_pubkey)) {
                return ['error' => __('This key is already used by a mailbox.')];
            }
        } else {
            $hex = Keys::generatePrivateKey();
        }
        $old = $cfg->getNpub();
        $cfg->replaceKey($hex);
        $cfg->save();
        if ($cfg->enabled && $cfg->getAllRelays()) {
            \App\Jobs\NostrTask::dispatch('announce', [$cfg->id]);
        }

        return ['npub' => $cfg->getNpub(), 'error' => null, 'message' => __(
            'The key was replaced. The new public key is :npub. The previous key (:old) was retired: it still receives messages and its conversations are still answered from it, but it is no longer announced.',
            ['npub' => $cfg->getNpub(), 'old' => Keys::shortNpub(Keys::toHex($old))]
        )];
    }

    /**
     * The private key (mailboxId, the user's password), for a backup: answered, never kept.
     */
    public function revealKey(#[\SensitiveParameter] array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if (!$cfg->pubkey) {
            return ['error' => __('Generate a key first.')];
        }
        if ($error = $this->refusedDangerous($arguments, null)) {
            return ['error' => $error];
        }

        return ['nsec' => $cfg->getNsec(), 'error' => null];
    }

    /**
     * Deletes a retired key for good (mailboxId, keyId, the user's password, DELETE typed):
     * messages still sent to it can no longer be read.
     */
    public function deleteRetiredKey(#[\SensitiveParameter] array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if ($error = $this->refusedDangerous($arguments, 'DELETE')) {
            return ['error' => $error];
        }
        $key_id = $arguments['keyId'] ?? null;
        $key = is_string($key_id) && ctype_digit($key_id) ? MailboxKey::where('mailbox_id', $mailbox->id)->where('id', $key_id)->first() : null;
        if (!$key) {
            return ['error' => __('Retired key not found.')];
        }
        $npub = $key->getShortNpub();
        $key->delete();

        return ['message' => __('The retired key :npub was deleted. Messages sent to it can no longer be read.', ['npub' => $npub]), 'error' => null];
    }

    /**
     * Asks each relay what it holds for the mailbox (mailboxId; up to a minute): a row per relay.
     */
    public function checkRelays(array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if (!$cfg->pubkey || !$cfg->getPrivateKey()) {
            return ['relays' => [], 'error' => __('Generate a key first.')];
        }
        set_time_limit(120);
        $rows = [];
        foreach ((new Diagnostics())->run($cfg, 5)['relays'] ?? [] as $url => $row) {
            $rows[] = [
                'url'         => (string) $url,
                'isInbox'     => !empty($row['inbox']),
                'ok'          => (bool) $row['ok'],
                'error'       => $row['ok'] ? null : (string) $row['error'],
                'wraps'       => (int) $row['wraps'],
                'unseenWraps' => (int) $row['unseen_wraps'],
                'legacy'      => (int) $row['legacy'],
                'hasProfile'  => (bool) $row['profile'],
                'dmRelays'    => $row['dm_relays'] === null ? null : array_values($row['dm_relays']),
            ];
        }

        return ['relays' => $rows, 'error' => null];
    }

    /**
     * Publishes the profile and relay lists now (mailboxId): how many relays took them.
     */
    public function announce(array $arguments)
    {
        [$mailbox, $cfg] = $this->channel($arguments);
        if (!$cfg->pubkey || !$cfg->getAllRelays()) {
            return ['error' => __('Generate a key and configure relays first.')];
        }
        $accepted = 0;
        $total = 0;
        foreach ((new Announcer())->announce($cfg) as $relays) {
            foreach ($relays as $result) {
                $total++;
                $accepted += empty($result['ok']) ? 0 : 1;
            }
        }
        if (!$accepted) {
            return ['error' => __('No relay accepted the events.')];
        }

        return ['message' => __('Published to the relays (:accepted of :total accepted).', ['accepted' => $accepted, 'total' => $total]), 'error' => null];
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->can('update', $mailbox);
    }

    /**
     * The mailbox a method is for (mailboxId) and its channel's row (unsaved until there is a key).
     */
    protected function channel(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->visible($mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return [$mailbox, NostrMailbox::forMailbox($mailbox->id)];
    }

    protected function keyUsed($pubkey)
    {
        return MailboxKey::where('pubkey', $pubkey)->exists() || NostrMailbox::byPubkey($pubkey);
    }

    /**
     * Why a change to the keys is refused: the user's password (password) is wrong, or the
     * phrase (confirm) isn't typed. Null when it goes ahead.
     */
    protected function refusedDangerous(#[\SensitiveParameter] array $arguments, $phrase)
    {
        $password = $arguments['password'] ?? '';
        if (!is_string($password) || $password === '' || !\Hash::check($password, $this->user->password)) {
            return __('Wrong password. Nothing was changed.');
        }
        if ($phrase !== null && strtoupper(trim((string) ($arguments['confirm'] ?? ''))) !== $phrase) {
            return __('Type :phrase to confirm. Nothing was changed.', ['phrase' => $phrase]);
        }

        return null;
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $cfg = NostrMailbox::forMailbox($mailbox->id);
        $values = [
            'id'                => fn () => (string) $mailbox->id,
            'isEnabled'         => fn () => (bool) $cfg->enabled,
            'inboxRelays'       => fn () => $cfg->getInboxRelays(),
            'announceRelays'    => fn () => $cfg->getAnnounceRelays(),
            'profileName'       => fn () => (string) $cfg->profile_name,
            'profileAbout'      => fn () => (string) $cfg->profile_about,
            'nip05'             => fn () => (string) $cfg->nip05,
            'nip05File'         => fn () => $this->nip05File($cfg),
            'identity'          => fn () => $cfg->pubkey ? $this->identity($mailbox, $cfg) : null,
            'listener'          => fn () => $this->listener($cfg),
            'legacy'            => fn () => $this->legacy($mailbox, $cfg),
            'retiredKeys'       => fn () => $cfg->exists ? $cfg->getRetiredKeys()->map(fn ($key) => [
                'id'            => (string) $key->id,
                'npub'          => $key->getNpub(),
                'pubkey'        => (string) $key->pubkey,
                'createdAt'     => $key->key_created_at ? self::date($key->key_created_at) : null,
                'retiredAt'     => $key->retired_at ? self::date($key->retired_at) : null,
                'messages'      => (int) $key->getMessageCount(),
                'lastMessageAt' => $key->getLastMessageAt() ? self::date(\Illuminate\Support\Carbon::parse($key->getLastMessageAt())) : null,
            ])->values()->all() : [],
            'automaticMessages' => fn () => $this->user->can('updateAutoReply', $mailbox) ? Pages::automaticMessages($mailbox, 'nostr') : null,
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * The mailbox's identity: its key, since when, its address and where that is served, and the
     * messages that came and went.
     */
    protected function identity(Mailbox $mailbox, NostrMailbox $cfg)
    {
        $events = NostrEvent::where('mailbox_id', $mailbox->id);

        return [
            'npub'             => $cfg->getNpub(),
            'pubkey'           => (string) $cfg->pubkey,
            'keyCreatedAt'     => $cfg->key_created_at ? self::date($cfg->key_created_at) : null,
            'address'          => $cfg->getNip05() !== '' ? $cfg->getNip05() : null,
            'addressDomain'    => $cfg->getNip05Domain(),
            'isAddressServedHere' => $cfg->nip05ServedHere(),
            'received'         => (clone $events)->where('direction', NostrEvent::DIRECTION_IN)->whereNotNull('thread_id')->count(),
            'sent'             => (clone $events)->where('direction', NostrEvent::DIRECTION_OUT)->where('status', NostrEvent::STATUS_OK)->count(),
            'failed'           => (clone $events)->where('direction', NostrEvent::DIRECTION_OUT)->where('status', NostrEvent::STATUS_FAILED)->count(),
            'lastMessageAt'    => $cfg->last_event_at ? self::date($cfg->last_event_at) : null,
            'lastAnnouncedAt'  => $cfg->last_announced_at ? self::date($cfg->last_announced_at) : null,
        ];
    }

    /**
     * The relay listener (App\Nostr\ListenerStatus): its state and process, the cron job, each
     * inbox relay's connection, and the end of its log.
     */
    protected function listener(NostrMailbox $cfg)
    {
        $summary = ListenerStatus::forMailbox($cfg);
        $status = $summary['status'] ?? [];
        $time = fn ($timestamp) => $timestamp ? self::date(\Illuminate\Support\Carbon::createFromTimestamp($timestamp)) : null;
        $relays = [];
        foreach ($summary['relays'] as $url => $relay) {
            $state = $summary['state'] == 'running' ? ($relay['state'] ?? 'none') : 'none';
            $relays[] = [
                'url'         => (string) $url,
                'state'       => (string) $state,
                'since'       => $time($relay['since'] ?? null),
                'messages'    => (int) ($relay['events'] ?? 0),
                'lastEventAt' => $time($relay['last_event_at'] ?? null),
                'isCaughtUp'  => !empty($relay['caught_up']),
                'isAuthed'    => !empty($relay['authed']),
                'retryIn'     => isset($relay['retry_in']) ? (int) $relay['retry_in'] : null,
                'error'       => !empty($relay['error']) ? (string) $relay['error'] : null,
            ];
        }

        return [
            'state'       => (string) $summary['state'],
            'pid'         => isset($status['pid']) ? (string) $status['pid'] : null,
            'host'        => isset($status['host']) ? (string) $status['host'] : null,
            'startedAt'   => $time($status['started_at'] ?? null),
            'endsAt'      => $time($status['ends_at'] ?? null),
            'heartbeatAt' => $time($status['heartbeat_at'] ?? null),
            'stoppedAt'   => $time($status['stopped_at'] ?? null),
            'stopReason'  => isset($status['stop_reason']) ? (string) $status['stop_reason'] : null,
            'cronOk'      => $summary['cron_ok'],
            'cronLastRun' => $time($summary['cron_last_run']),
            'relays'      => $relays,
            'log'         => (string) $summary['log'],
        ];
    }

    /**
     * Messages that came as legacy NIP-04 direct messages, which the channel doesn't take: how
     * many, the last one's time and sender. Null when none came.
     */
    protected function legacy(Mailbox $mailbox, NostrMailbox $cfg)
    {
        if (!$cfg->exists) {
            return null;
        }
        $query = NostrEvent::where('mailbox_id', $mailbox->id)->where('kind', \App\Nostr\IncomingMessageHandler::KIND_LEGACY_DM);
        $count = (clone $query)->count();
        if (!$count) {
            return null;
        }
        $last = $query->orderBy('id', 'desc')->first();

        return ['count' => $count, 'lastAt' => $last->created_at ? self::date($last->created_at) : null, 'from' => Keys::shortNpub($last->pubkey)];
    }

    /**
     * The file the address's domain serves (its URL and contents), when this installation doesn't.
     */
    protected function nip05File(NostrMailbox $cfg)
    {
        if (!$cfg->pubkey || !$cfg->getNip05Name() || $cfg->nip05ServedHere()) {
            return null;
        }

        return [
            'url'  => 'https://'.$cfg->getNip05Domain().'/.well-known/nostr.json',
            'json' => json_encode(['names' => [$cfg->getNip05Name() => $cfg->pubkey], 'relays' => [$cfg->pubkey => $cfg->getInboxRelays()]], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
        ];
    }

    /**
     * Its settings as changed, checked as a whole; its public profile published again when it changed.
     */
    protected function save(NostrMailbox $cfg, array $patch)
    {
        foreach (['inboxRelays', 'announceRelays'] as $name) {
            if (array_key_exists($name, $patch) && (!is_array($patch[$name]) || !array_is_list($patch[$name]) || array_filter($patch[$name], fn ($relay) => !is_string($relay)))) {
                throw new SetError('invalidProperties', 'A list of relay addresses.', [$name]);
            }
        }
        $input = [
            'isEnabled'      => array_key_exists('isEnabled', $patch) ? $patch['isEnabled'] : (bool) $cfg->enabled,
            'inboxRelays'    => array_key_exists('inboxRelays', $patch) ? NostrMailbox::normalizeRelays($patch['inboxRelays']) : $cfg->getInboxRelays(),
            'announceRelays' => array_key_exists('announceRelays', $patch) ? NostrMailbox::normalizeRelays($patch['announceRelays']) : $cfg->getAnnounceRelays(),
            'profileName'    => array_key_exists('profileName', $patch) ? trim((string) $patch['profileName']) : (string) $cfg->profile_name,
            'profileAbout'   => array_key_exists('profileAbout', $patch) ? trim((string) $patch['profileAbout']) : (string) $cfg->profile_about,
            'nip05'          => array_key_exists('nip05', $patch) ? strtolower(trim((string) $patch['nip05'])) : (string) $cfg->nip05,
        ];
        $validator = Validator::make($input, [
            'isEnabled'        => 'boolean',
            'inboxRelays.*'    => ['regex:#^wss?://[^\s/]+#i'],
            'announceRelays.*' => ['regex:#^wss?://[^\s/]+#i'],
            'profileName'      => 'nullable|string|max:255',
            'profileAbout'     => 'nullable|string',
            'nip05'            => ['nullable', 'regex:/^[a-z0-9._-]+@([a-z0-9-]+\.)+[a-z]{2,}$/', 'max:255'],
        ], [], [
            'inboxRelays.*' => __('Inbox Relays'), 'announceRelays.*' => __('Announce Relays'), 'profileName' => __('Name'), 'profileAbout' => __('About'),
            'nip05' => __('Address'),
        ]);
        $validator->after(function ($validator) use ($input, $cfg) {
            if ($input['isEnabled'] && !$cfg->pubkey) {
                $validator->errors()->add('isEnabled', __('Generate or import a key before enabling the channel.'));
            }
            if ($input['isEnabled'] && !$input['inboxRelays']) {
                $validator->errors()->add('inboxRelays', __('At least one inbox relay is required.'));
            }
        });
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->messages() as $name => $errors) {
                $messages[explode('.', $name)[0]] ??= $errors[0];
            }
            throw new SetError('invalidProperties', reset($messages), array_keys($messages), $messages);
        }

        $announce_before = $cfg->exists ? md5(json_encode([$cfg->inbox_relays, $cfg->profile_name, $cfg->profile_about, $cfg->nip05])) : '';
        $cfg->enabled = (bool) $input['isEnabled'];
        $cfg->setInboxRelays($input['inboxRelays']);
        $cfg->setAnnounceRelays($input['announceRelays']);
        $cfg->profile_name = $input['profileName'] ?: null;
        $cfg->profile_about = $input['profileAbout'] ?: null;
        $cfg->nip05 = $input['nip05'] ?: null;
        $cfg->save();

        // Its public profile changed: published again in the background.
        $announce_after = md5(json_encode([$cfg->inbox_relays, $cfg->profile_name, $cfg->profile_about, $cfg->nip05]));
        if ($cfg->enabled && $cfg->pubkey && $cfg->getAllRelays() && ($announce_before !== $announce_after || !$cfg->last_announced_at)) {
            \App\Jobs\NostrTask::dispatch('announce', [$cfg->id]);
        }
    }
}
