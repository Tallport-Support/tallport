<?php

namespace App\Jmap\Types;

use App\Api\ApiKey;
use App\Api\Webhook;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\DatabaseSettings;
use App\Option;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The REST API's settings, one object ("singleton"), for admins, as Settings › API & Webhooks shows
 * them (js/app/apisettings.js): the global key (apiKey, which may do everything), the websites that
 * may call the API from a browser (corsHosts; locked: its note when .env sets it), the secret
 * webhooks are signed with, and the keys users made (userKeys). newKey makes another global key
 * (the old one stops working); revokeKey revokes a user's key. Webhooks are Webhook objects.
 */
class ApiSettings extends Type
{
    const ID = 'singleton';

    const PROPERTIES = ['id', 'apiKey', 'corsHosts', 'locked', 'webhookSecret', 'userKeys'];

    public function get(array $arguments)
    {
        $this->mayChange();
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $object = $this->object();

        return $this->found([self::ID => $object], $ids, $properties, $this->state($object));
    }

    public function set(array $arguments)
    {
        $this->mayChange();
        if (isset($arguments['create']) || isset($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'The settings are only updated.');
        }
        $update = $arguments['update'] ?? [];
        if (!is_array($update)) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state($this->object()), 'updated' => null, 'notUpdated' => null];
        foreach ($update as $id => $patch) {
            if ($id !== self::ID) {
                $response['notUpdated'][(string) $id] = (new SetError('notFound'))->toArray();
                continue;
            }
            try {
                $this->save($patch);
                $response['updated'][self::ID] = null;
            } catch (SetError $e) {
                $response['notUpdated'][self::ID] = $e->toArray();
            }
        }
        $response['newState'] = $this->state($this->object());

        return $response;
    }

    /**
     * Makes another global API key: {apiKey}. Integrations using the old one stop working.
     */
    public function newKey(array $arguments)
    {
        $this->mayChange();
        if (DatabaseSettings::lockedByEnv('api.key_salt')) {
            throw new MethodError('forbidden', DatabaseSettings::lockedNote('api.key_salt'));
        }
        $salt = Str::random(10);
        Option::set('api.key_salt', $salt);
        config(['api.key_salt' => $salt]);

        return ['apiKey' => ApiKey::globalKey()];
    }

    /**
     * Revokes a user's API key ({id}): {revoked: true}.
     */
    public function revokeKey(array $arguments)
    {
        $this->mayChange();
        $id = $arguments['id'] ?? null;
        $key = is_string($id) && ctype_digit($id) ? ApiKey::find($id) : null;
        if (!$key) {
            throw new MethodError('invalidArguments', 'No such key.');
        }
        $key->delete();

        return ['revoked' => true];
    }

    protected function mayChange()
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
    }

    protected function state(array $object)
    {
        return substr(sha1(json_encode($object)), 0, 16);
    }

    protected function object()
    {
        $mailboxes = Mailbox::pluck('name', 'id')->all();
        $keys = [];
        foreach (ApiKey::with('user')->orderBy('user_id')->orderBy('id')->get() as $key) {
            $keys[] = [
                'id'           => (string) $key->id,
                'userName'     => $key->user ? $key->user->getFullName() : '',
                'name'         => $key->name,
                'tokenPreview' => $key->token_preview,
                'access'       => $key->canWrite() ? 'write' : 'read',
                'mailboxes'    => $key->mailboxes ? array_values(array_filter(array_map(fn ($id) => $mailboxes[$id] ?? null, $key->mailboxes))) : null,
                'lastUsedAt'   => self::date($key->last_used_at),
            ];
        }

        return [
            'id'            => self::ID,
            'apiKey'        => ApiKey::globalKey(),
            'corsHosts'     => (string) config('api.cors_hosts'),
            'locked'        => array_filter(['corsHosts' => DatabaseSettings::lockedNote('api.cors_hosts')]),
            'webhookSecret' => Webhook::secret(),
            'userKeys'      => $keys,
        ];
    }

    protected function save($patch)
    {
        if (!is_array($patch)) {
            throw new SetError('invalidPatch', 'The patch is an object.');
        }
        $unknown = array_values(array_diff(array_keys($patch), ['corsHosts']));
        if ($unknown) {
            throw new SetError('invalidProperties', 'Not settable: '.implode(', ', $unknown), $unknown);
        }
        if (!array_key_exists('corsHosts', $patch)) {
            return;
        }
        if (DatabaseSettings::lockedByEnv('api.cors_hosts')) {
            throw new SetError('invalidProperties', DatabaseSettings::lockedNote('api.cors_hosts'), ['corsHosts'], ['corsHosts' => DatabaseSettings::lockedNote('api.cors_hosts')]);
        }
        $validator = Validator::make(['value' => $patch['corsHosts']], ['value' => ['nullable', 'string', 'max:1000']]);
        if ($validator->fails()) {
            $message = $validator->errors()->first('value');

            throw new SetError('invalidProperties', $message, ['corsHosts'], ['corsHosts' => $message]);
        }
        $value = DatabaseSettings::optionValue('api.cors_hosts', trim((string) $patch['corsHosts']));
        Option::set('api.cors_hosts', $value);
        config(['api.cors_hosts' => $value, 'cors.allowed_origins' => DatabaseSettings::corsOrigins($value)]);
    }
}
