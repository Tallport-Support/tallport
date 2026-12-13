<?php

namespace App\Jmap\Types;

use App\Api\Webhook;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Webhooks (App\Api\Webhook), for admins, as Settings › API & Webhooks shows them (js/app/apisettings.js):
 * the address events are sent to, the events, the mailboxes whose conversations count (mailboxIds; null:
 * every mailbox), how the last delivery went, and the failed deliveries, latest first. get also gives
 * the choices: the events (modules add theirs) and the mailboxes.
 */
class Webhooks extends Type
{
    const PROPERTIES = ['id', 'url', 'events', 'mailboxIds', 'lastRunAt', 'lastRunError', 'failedDeliveries'];

    /**
     * Failed deliveries listed.
     */
    const DELIVERIES = 20;

    public function get(array $arguments)
    {
        $this->mayChange();
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Webhook::orderBy('id')->get() as $webhook) {
            $objects[$webhook->id] = $this->object($webhook, in_array('failedDeliveries', $properties ?? self::PROPERTIES));
        }
        $response = $this->found($objects, $ids, $properties, $this->state());
        $response['choices'] = [
            'events'      => Webhook::allEvents(),
            'mailboxes'   => Mailbox::orderBy('name')->get(['id', 'name'])->map(fn ($mailbox) => ['id' => (string) $mailbox->id, 'name' => $mailbox->name])->all(),
            'maxAttempts' => Webhook::MAX_ATTEMPTS,
        ];

        return $response;
    }

    public function set(array $arguments)
    {
        $this->mayChange();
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
                $webhook = $this->save(new Webhook(), $properties, true);
                $response['created'][$creation_id] = ['id' => (string) $webhook->id];
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach ($update as $id => $patch) {
            $webhook = ctype_digit((string) $id) ? Webhook::find($id) : null;
            if (!$webhook) {
                $response['notUpdated'][(string) $id] = (new SetError('notFound'))->toArray();
                continue;
            }
            try {
                $this->save($webhook, $patch, false);
                $response['updated'][(string) $id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }
        foreach ($destroy as $id) {
            $webhook = ctype_digit($id) ? Webhook::find($id) : null;
            if (!$webhook) {
                $response['notDestroyed'][$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            $webhook->logs()->delete();
            $webhook->delete();
            $response['destroyed'][] = $id;
        }
        $response['newState'] = $this->state();

        return $response;
    }

    protected function mayChange()
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
    }

    protected function state()
    {
        return substr(sha1(json_encode(Webhook::orderBy('id')->get(['id', 'url', 'events', 'mailboxes', 'last_run_time', 'last_run_error'])->toArray())), 0, 16);
    }

    protected function object(Webhook $webhook, $deliveries)
    {
        $object = [
            'id'           => (string) $webhook->id,
            'url'          => $webhook->url,
            'events'       => array_values((array) $webhook->events),
            'mailboxIds'   => $webhook->mailboxes ? array_map('strval', $webhook->mailboxes) : null,
            'lastRunAt'    => self::date($webhook->last_run_time),
            'lastRunError' => $webhook->last_run_error ?: null,
        ];
        if ($deliveries) {
            $object['failedDeliveries'] = $webhook->logs()->orderBy('id', 'desc')->limit(self::DELIVERIES)->get()->map(fn ($log) => [
                'at'         => self::date($log->updated_at),
                'event'      => $log->event,
                'statusCode' => $log->status_code ?: null,
                'delivered'  => $log->isSuccess(),
                'error'      => (string) $log->error,
                'attempts'   => $log->attempts,
                'finished'   => $log->finished,
            ])->all();
        }

        return $object;
    }

    /**
     * Saves a webhook: a new one has its url and events; a patch changes those it has.
     */
    protected function save(Webhook $webhook, $properties, $new)
    {
        if (!is_array($properties)) {
            throw new SetError('invalidProperties', 'A webhook is an object.');
        }
        $unknown = array_values(array_diff(array_keys($properties), ['url', 'events', 'mailboxIds']));
        if ($unknown) {
            throw new SetError('invalidProperties', 'Not settable: '.implode(', ', $unknown), $unknown);
        }
        $rules = [
            'url'          => 'required|string|url:http,https|max:255',
            'events'       => 'required|array|list',
            'events.*'     => ['string', Rule::in(Webhook::allEvents())],
            'mailboxIds'   => 'nullable|array|list',
            'mailboxIds.*' => ['string', Rule::in(Mailbox::pluck('id')->map(fn ($id) => (string) $id)->all())],
        ];
        // A patch: only what it changes.
        if (!$new) {
            $rules = array_intersect_key($rules, array_flip(array_merge(...array_map(fn ($name) => [$name, $name.'.*'], array_keys($properties)))));
        }
        $names = ['url' => __('URL'), 'events' => __('Events'), 'events.*' => __('Events'), 'mailboxIds' => __('Mailboxes'), 'mailboxIds.*' => __('Mailboxes')];
        $validator = Validator::make($properties, $rules, [], $names);
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->toArray() as $property => $errors) {
                $messages[explode('.', $property)[0]] ??= $errors[0];
            }

            throw new SetError('invalidProperties', implode(' ', $messages), array_keys($messages), $messages);
        }
        if (array_key_exists('url', $properties)) {
            $webhook->url = $properties['url'];
        }
        if (array_key_exists('events', $properties)) {
            $webhook->events = array_values($properties['events']);
        }
        if (array_key_exists('mailboxIds', $properties)) {
            $webhook->mailboxes = array_values(array_map('intval', (array) $properties['mailboxIds'])) ?: null;
        }
        $webhook->save();

        return $webhook;
    }
}
