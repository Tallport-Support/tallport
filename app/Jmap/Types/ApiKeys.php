<?php

namespace App\Jmap\Types;

use App\Api\ApiKey;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The user's own keys for the REST API (App\Api\ApiKey, js/app/security.js), newest first: each acts
 * as the user, read only or read and write, in some of their mailboxes (mailboxIds) or all (null).
 * ApiKey/set creates them, the key itself given once (token), and revokes them (destroy); they
 * aren't changed. Like Security, they need the password confirmed recently: until then calls are
 * refused with passwordRequired.
 */
class ApiKeys extends Type
{
    const PROPERTIES = ['id', 'name', 'tokenPreview', 'access', 'mailboxIds', 'lastUsedAt', 'createdAt'];

    const ACCESS = [ApiKey::ABILITY_READ => 'read', ApiKey::ABILITY_WRITE => 'write'];

    public function get(array $arguments)
    {
        $this->passwordConfirmed();
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach ($this->keys()->get() as $key) {
            $objects[$key->id] = $this->object($key);
        }

        return $this->found($objects, $ids, $properties, $this->state());
    }

    public function set(array $arguments)
    {
        $this->passwordConfirmed();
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
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state(), 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];

        foreach ($create as $creation_id => $properties) {
            try {
                $response['created'][$creation_id] = $this->create($properties);
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach (array_keys($update) as $id) {
            $response['notUpdated'][(string) $id] = (new SetError('forbidden', 'A key isn\'t changed: revoke it and create another.'))->toArray();
        }
        foreach ($destroy as $id) {
            $key = ctype_digit($id) ? $this->keys()->find($id) : null;
            if (!$key) {
                $response['notDestroyed'][$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            $key->delete();
            $response['destroyed'][] = $id;
        }
        $response['newState'] = $this->state();

        return $response;
    }

    /**
     * A new key: {name, access, mailboxIds}; its object with the key itself (token), given only now.
     */
    protected function create($properties)
    {
        if (!is_array($properties) || array_diff(array_keys($properties), ['name', 'access', 'mailboxIds'])) {
            throw new SetError('invalidProperties', 'A key has a name, access and mailboxIds.', array_keys((array) $properties));
        }
        $validator = Validator::make($properties, [
            'name'         => 'required|string|max:255',
            'access'       => ['required', Rule::in(self::ACCESS)],
            'mailboxIds'   => 'nullable|array|list',
            'mailboxIds.*' => ['string', Rule::in(array_map('strval', $this->mailboxIds()))],
        ], [], ['name' => __('Name'), 'access' => __('Access'), 'mailboxIds' => __('Mailboxes'), 'mailboxIds.*' => __('Mailboxes')]);
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->toArray() as $property => $errors) {
                $messages[explode('.', $property)[0]] ??= $errors[0];
            }

            throw new SetError('invalidProperties', '', array_keys($messages), $messages);
        }

        [$key, $token] = ApiKey::generate($this->user, $properties['name'], array_search($properties['access'], self::ACCESS), $properties['mailboxIds'] ?? null);

        return $this->object($key) + ['token' => $token];
    }

    protected function object(ApiKey $key)
    {
        return [
            'id'           => (string) $key->id,
            'name'         => $key->name,
            'tokenPreview' => $key->token_preview,
            'access'       => $key->canWrite() ? 'write' : 'read',
            'mailboxIds'   => $key->mailboxes ? array_map('strval', $key->mailboxes) : null,
            'lastUsedAt'   => self::date($key->last_used_at),
            'createdAt'    => self::date($key->created_at),
        ];
    }

    protected function keys()
    {
        return ApiKey::where('user_id', $this->user->id)->orderBy('id', 'desc');
    }

    protected function state()
    {
        return substr(sha1(json_encode($this->keys()->get(['id', 'last_used_at'])->toArray())), 0, 16);
    }
}
