<?php

namespace App\Jmap\Types;

use App\Customer;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Nostr\CustomerKey;
use App\Nostr\Keys;

/**
 * The Nostr public keys of customers the user may see (App\Nostr\CustomerKey): messages from any
 * of them go into the customer's Nostr conversations. A customer's (query, filter: customerId),
 * linked by hand (set, create: customerId, pubkey as npub, nprofile or hex, label), labeled
 * (update: label) and unlinked (destroy).
 */
class NostrKeys extends Type
{
    const PROPERTIES = ['id', 'customerId', 'pubkey', 'npub', 'label', 'displayName', 'source', 'lastSeenAt'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach ($this->visible(array_filter($ids, fn ($id) => ctype_digit($id))) as $key) {
            $objects[$key->id] = $this->object($key);
        }

        return $this->found($objects, $ids, $properties, (new Conversations($this->user))->state());
    }

    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        if (!is_array($filter) || !is_string($filter['customerId'] ?? null) || count($filter) != 1) {
            throw new MethodError('unsupportedFilter', 'Keys are queried by customerId.');
        }
        $customer = $this->customer($filter['customerId']);

        return [
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => (new Conversations($this->user))->state(),
            'canCalculateChanges' => false,
            'position'            => 0,
            'ids'                 => $customer ? CustomerKey::forCustomer($customer->id)->map(fn ($key) => (string) $key->id)->values()->all() : [],
        ];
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
        $state = (new Conversations($this->user))->state();

        $created = [];
        $not_created = [];
        foreach ($create as $creation_id => $key) {
            try {
                $created[$creation_id] = $this->create($key);
            } catch (SetError $e) {
                $not_created[$creation_id] = $e->toArray();
            }
        }
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $key = $this->visible([$id])->first();
                if (!$key) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || array_keys($patch) != ['label'] || ($patch['label'] !== null && !is_string($patch['label']))) {
                    throw new SetError('invalidProperties', 'Only the label is changed.', array_keys((array) $patch));
                }
                $key->label = mb_substr(trim((string) $patch['label']), 0, 255) ?: null;
                $key->save();
                $updated[$id] = null;
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }
        $destroyed = [];
        $not_destroyed = [];
        foreach ($destroy as $id) {
            $key = $this->visible([$id])->first();
            if (!$key) {
                $not_destroyed[$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            $customer = $key->customer;
            $key->delete();
            if ($customer) {
                CustomerKey::syncPrimary($customer);
            }
            $destroyed[] = $id;
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $state,
            'newState'     => (new Conversations($this->user))->state(),
            'created'      => $created ?: null,
            'updated'      => $updated ?: null,
            'destroyed'    => $destroyed ?: null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    /**
     * A key linked by hand; one another customer has stays theirs (merge the two if they're the
     * same person).
     */
    protected function create($key)
    {
        if (!is_array($key) || array_diff(array_keys($key), ['customerId', 'pubkey', 'label']) || !is_string($key['customerId'] ?? null) || !is_string($key['pubkey'] ?? null)) {
            throw new SetError('invalidProperties', 'A key is customerId, pubkey and label.');
        }
        $customer = $this->customer($key['customerId']);
        if (!$customer) {
            throw new SetError('notFound');
        }
        $hex = Keys::toHex(trim($key['pubkey']));
        if (!$hex) {
            throw new SetError('invalidProperties', __('This is not a valid public key. Use an npub, nprofile or hex key.'), ['pubkey']);
        }
        $existing = CustomerKey::byPubkey($hex);
        if ($existing && $existing->customer_id != $customer->id) {
            $name = $existing->customer ? $existing->customer->getFullName(true) : '#'.$existing->customer_id;
            throw new SetError('alreadyExists', strip_tags(__('This key already belongs to :customer. Merge the two customers if they are the same person.', ['customer' => $name])), ['pubkey']);
        }
        $label = is_string($key['label'] ?? null) ? mb_substr(trim($key['label']), 0, 255) : null;
        $linked = CustomerKey::link($customer, $hex, CustomerKey::SOURCE_MANUAL, $label ?: null);

        return $this->object($linked);
    }

    /**
     * Keys by ID, of customers the user may see.
     */
    protected function visible(array $ids)
    {
        $keys = $ids ? CustomerKey::whereIn('id', array_map('intval', array_filter($ids, fn ($id) => ctype_digit((string) $id))))->with('customer')->get() : collect();

        return $keys->filter(fn ($key) => $key->customer && $this->user->can('view', $key->customer))->values();
    }

    protected function customer($id)
    {
        $customer = ctype_digit($id) ? Customer::find((int) $id) : null;

        return $customer && $this->user->can('view', $customer) ? $customer : null;
    }

    protected function object(CustomerKey $key)
    {
        return [
            'id'          => (string) $key->id,
            'customerId'  => (string) $key->customer_id,
            'pubkey'      => (string) $key->pubkey,
            'npub'        => (string) $key->getNpub(),
            'label'       => $key->label !== null ? (string) $key->label : null,
            'displayName' => $key->getDisplayName() ?: null,
            'source'      => (string) $key->source,
            'lastSeenAt'  => self::date($key->last_seen_at),
        ];
    }
}
