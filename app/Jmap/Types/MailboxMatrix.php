<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Matrix\Connection;
use App\Matrix\Crypto\Account;
use App\Matrix\Crypto\SasVerification;
use App\Matrix\CryptoManager;
use App\Matrix\CryptoRecord;
use App\Matrix\MatrixMailbox;
use App\Matrix\Outbox;
use App\Matrix\Syncer;
use App\Matrix\Verification;
use App\Misc\MailboxSettings as Pages;

/**
 * A mailbox's Matrix account (App\Matrix, js/app/mailboxchannels.js), by the mailbox's ID, for those
 * who may change the mailbox: the account (null until connected; status login when it must sign in
 * again), its last problem, the homeserver and account to sign in with, a device verification under
 * way, device keys to review, and its automatic messages. set turns it on or off (isEnabled); its
 * other methods check a homeserver, connect, sync now (poll), act on a verification, approve
 * reviewed keys, disconnect and reset the device. What fails answers why (error), never a secret.
 */
class MailboxMatrix extends Type
{
    const PROPERTIES = ['id', 'account', 'problem', 'homeserver', 'matrixUser', 'verification', 'reviews', 'automaticMessages'];

    const VERIFY_ACTIONS = ['accept', 'confirm', 'cancel'];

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

    /**
     * Turns the connected account off or on again (isEnabled), where it was.
     */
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
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'Connect an account instead.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'Disconnect it instead.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || array_keys($patch) !== ['isEnabled'] || !is_bool($patch['isEnabled'])) {
                    throw new SetError('invalidProperties', 'Only isEnabled, a boolean.', array_values(array_diff(array_keys((array) $patch), ['isEnabled'])) ?: ['isEnabled']);
                }
                $identity = MatrixMailbox::forMailbox($mailbox->id);
                if (!$identity) {
                    throw new SetError('invalidProperties', 'Connect an account first.', ['isEnabled']);
                }
                $error = $this->attempt($mailbox->id, fn () => $identity->locked(function () use ($identity, $patch) {
                    $credentials = $identity->credentials;
                    if ($patch['isEnabled'] && $identity->status === 'disabled') {
                        $identity->status = $credentials['resume_status'] ?? 'verification';
                        unset($credentials['resume_status']);
                    } elseif (!$patch['isEnabled'] && $identity->status !== 'disabled') {
                        $credentials['resume_status'] = $identity->status;
                        $identity->status = 'disabled';
                    }
                    $identity->credentials = $credentials;
                    $identity->save();
                }));
                if ($error !== null) {
                    throw new SetError('serverFail', $error);
                }
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Checks a homeserver (mailboxId, homeserver): its address as it will be used, or why it can't
     * be (error). Nothing is sent but the questions whether it signs in with a password.
     */
    public function checkHomeserver(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $homeserver = $this->text($arguments, 'homeserver', 1024);
        $checked = null;
        $error = $this->attempt($mailbox->id, function () use ($homeserver, &$checked) {
            $checked = (new Connection())->checkHomeserver($homeserver);
        }, true);

        return ['homeserver' => $checked, 'error' => $error];
    }

    /**
     * Signs the mailbox in to its Matrix account (mailboxId, homeserver, user, password): the
     * homeserver is checked again first, so the password only goes to one that takes it. Answers
     * whether it is connected, or why not (error). The password is never kept.
     */
    public function connect(#[\SensitiveParameter] array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $homeserver = $this->text($arguments, 'homeserver', 1024);
        $user = $this->text($arguments, 'user', 255);
        $password = $arguments['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 4096) {
            throw new MethodError('invalidArguments', 'password is a string.');
        }
        $checked = null;
        $error = $this->attempt($mailbox->id, function () use ($homeserver, &$checked) {
            $checked = (new Connection())->checkHomeserver($homeserver);
        }, true);
        if ($error === null) {
            $error = $this->attempt($mailbox->id, fn () => (new Connection())->connect($mailbox->id, $checked, $user, $password));
        }

        return ['connected' => $error === null, 'error' => $error];
    }

    /**
     * What the settings page asks every few seconds (mailboxId): a device being verified syncs
     * now, a ready one soon (in the background). Answers why a sync failed (error).
     */
    public function poll(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        if (!$identity || !\Cache::add('matrix:settings-poll:'.$mailbox->id, true, 3)) {
            return ['error' => null];
        }
        if ($identity->status === 'verification') {
            return ['error' => $this->attempt($mailbox->id, fn () => (new Syncer())->run($identity))];
        }
        if ($identity->isReady()) {
            \App\Jobs\SyncMatrixMailbox::dispatch($identity->id);
        }

        return ['error' => null];
    }

    /**
     * Acts on the verification under way (mailboxId, action: accept, confirm or cancel, and the
     * transaction shown, so a newer one isn't answered unseen).
     */
    public function verify(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $action = $arguments['action'] ?? null;
        if (!in_array($action, self::VERIFY_ACTIONS, true)) {
            throw new MethodError('invalidArguments', 'action is accept, confirm or cancel.');
        }
        $transaction = $arguments['transaction'] ?? null;
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        if (!$identity || !is_string($transaction)) {
            return ['error' => null];
        }

        return ['error' => $this->attempt($mailbox->id, fn () => $identity->locked(function () use ($identity, $action, $transaction) {
            (new Verification($identity))->act($action, $transaction);
            Outbox::flush($identity);
        }))];
    }

    /**
     * Approves an account's device keys under review (mailboxId, reviewId, fingerprint as shown),
     * so sending to it goes on.
     */
    public function approveDevices(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $review_id = $arguments['reviewId'] ?? null;
        $fingerprint = $arguments['fingerprint'] ?? null;
        if (!is_string($review_id) || !ctype_digit($review_id) || !is_string($fingerprint)) {
            throw new MethodError('invalidArguments', 'reviewId and fingerprint are strings.');
        }
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        if (!$identity || !$identity->isReady()) {
            return ['error' => null];
        }
        $review = CryptoRecord::where('matrix_mailbox_id', $identity->id)->where('kind', 'trust_review')->find($review_id);
        if (!$review || !hash_equals($review->value['fingerprint'], $fingerprint)) {
            throw new MethodError('invalidArguments', 'The keys changed: check them again.');
        }

        return ['error' => $this->attempt($mailbox->id, fn () => $identity->locked(function () use ($identity, $review, $fingerprint) {
            (new CryptoManager($identity))->approve($review->value['user'], $fingerprint);
        }))];
    }

    /**
     * Signs the mailbox out of its account (mailboxId); received message keys are kept.
     */
    public function disconnect(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        if (!$identity) {
            return ['error' => null];
        }

        return ['error' => $this->attempt($mailbox->id, fn () => $identity->locked(function () use ($identity) {
            try {
                $identity->client()->call('POST', 'v3/logout');
            } catch (\App\Matrix\MatrixException $e) {
                if ($e->getCode() !== 401) {
                    throw $e;
                }
            }
            (new Connection())->resetDevice($identity);
            $identity->active_mailbox_id = null;
            $identity->save();
        }))];
    }

    /**
     * A new sending device (mailboxId), to sign in again: after restoring a backup. Received message
     * keys are kept.
     */
    public function resetDevice(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        if (!$identity) {
            return ['error' => null];
        }

        return ['error' => $this->attempt($mailbox->id, fn () => $identity->locked(fn () => (new Connection())->resetDevice($identity)))];
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->can('update', $mailbox);
    }

    protected function mailbox(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->visible($mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $mailbox;
    }

    protected function text(array $arguments, $name, $max)
    {
        $value = $arguments[$name] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max) {
            throw new MethodError('invalidArguments', $name.' is a string of at most '.$max.' characters.');
        }

        return $value;
    }

    /**
     * Runs a step (checking a homeserver, or another): null, or why it failed in words the user
     * may see (never a secret; the failure is logged without one). An expired session means
     * signing in again.
     */
    protected function attempt($mailbox_id, callable $callback, $checking = false)
    {
        try {
            $callback();
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            // The scheduler is already syncing this mailbox.
        } catch (\App\Matrix\MatrixException | \InvalidArgumentException | \JsonException | \SodiumException $e) {
            \App\Misc\ChatLog::failure('matrix', $mailbox_id, 'connection', $e);
            \Log::error('Matrix settings failed.', ['mailbox_id' => $mailbox_id, 'exception' => get_class($e), 'code' => $e->getCode(),
                'reason' => $e instanceof \App\Matrix\MatrixException ? $e->getMessage() : 'Matrix cryptographic validation failed.']);
            if ($e->getCode() === 401) {
                MatrixMailbox::where('active_mailbox_id', $mailbox_id)->update(['status' => 'login']);
            }
            if ($e instanceof \App\Matrix\MatrixException && $e->user_message) {
                return $e->user_message;
            }
            if ($e->getCode() === \Helper::EXCEPTION_UNSAFE_URL) {
                return $e->getMessage();
            }

            return $checking
                ? __('Check the homeserver address. Password login and Matrix v1.11 or newer are required.')
                : __('Check the Matrix connection and device verification.');
        }

        return null;
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $identity = MatrixMailbox::forMailbox($mailbox->id);
        $values = [
            'id'                => fn () => (string) $mailbox->id,
            'account'           => fn () => $identity && $identity->status !== 'login' ? $this->account($identity) : null,
            'problem'           => fn () => $identity && $identity->error ? (string) $identity->error : null,
            'homeserver'        => fn () => $identity ? (string) $identity->homeserver : '',
            'matrixUser'        => fn () => $identity ? (string) $identity->user_id : '',
            'verification'      => fn () => $identity ? $this->verification($identity) : null,
            'reviews'           => fn () => $identity ? $this->reviews($identity) : [],
            'automaticMessages' => fn () => $identity && $this->user->can('updateAutoReply', $mailbox) ? Pages::automaticMessages($mailbox, 'matrix') : null,
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * The connected account: who and where, its state, this device and its signing key, its last sync.
     */
    protected function account(MatrixMailbox $identity)
    {
        $record = CryptoRecord::read($identity->id, 'account', 'device');

        return [
            'userId'       => (string) $identity->user_id,
            'homeserver'   => (string) $identity->homeserver,
            'status'       => (string) $identity->status,
            'isReady'      => $identity->isReady(),
            'isVerified'   => $identity->isVerified(),
            'deviceId'     => (string) $identity->device_id,
            'fingerprint'  => $record ? Account::restore($record)->signingKey() : null,
            'lastSyncedAt' => $identity->last_synced_at ? self::date($identity->last_synced_at) : null,
        ];
    }

    /**
     * The device verification under way: the other device, its phase (requested, compare…),
     * whether this side confirmed, and the numbers to compare.
     */
    protected function verification(MatrixMailbox $identity)
    {
        if ($identity->status !== 'verification') {
            return null;
        }
        $verification = CryptoRecord::read($identity->id, 'verification', 'active');
        if (!$verification || $verification['expires'] <= time() || $verification['phase'] === 'cancelled') {
            return null;
        }

        return [
            'transaction' => (string) $verification['transaction'],
            'peer'        => (string) $verification['peer'],
            'phase'       => (string) $verification['phase'],
            'confirmed'   => !empty($verification['confirmed']),
            'numbers'     => $verification['phase'] === 'compare' ? array_values(SasVerification::restore($verification)->decimals(time())) : null,
        ];
    }

    /**
     * Accounts whose device keys changed, to check before sending to them goes on.
     */
    protected function reviews(MatrixMailbox $identity)
    {
        return CryptoRecord::where('matrix_mailbox_id', $identity->id)->where('kind', 'trust_review')->get()->map(fn ($review) => [
            'id'          => (string) $review->id,
            'user'        => (string) $review->value['user'],
            'master'      => (string) $review->value['keys']['master'],
            'devices'     => array_map(fn ($device) => ['id' => (string) $device['id'], 'signing' => (string) $device['signing'], 'curve' => (string) $device['curve']], array_values($review->value['keys']['devices'])),
            'fingerprint' => (string) $review->value['fingerprint'],
        ])->all();
    }
}
