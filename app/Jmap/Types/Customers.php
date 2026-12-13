<?php

namespace App\Jmap\Types;

use App\Customer;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\DeliveryReports;

/**
 * Customers the user may see (App\Policies\CustomerPolicy): their name and photo, what they do, the
 * channels they write from, their emails (each with a delivery problem when emails to it failed,
 * App\Misc\DeliveryReports), phones, websites and social profiles, where they are, notes, the
 * language replies to them are translated into and those they read besides (languages), their
 * Nostr devices by name, and whether images from other servers show in their emails. Those whose
 * name matches what the user types (query, filter: text) are a phone conversation's customer.
 */
class Customers extends Type
{
    const PROPERTIES = [
        'id', 'name', 'firstName', 'lastName', 'initials', 'photoUrl', 'jobTitle', 'company', 'channels', 'emails', 'phones',
        'websites', 'socialProfiles', 'location', 'address', 'zip', 'notes', 'language', 'languages', 'nostrDevices',
        'showsExternalImages',
    ];

    /**
     * Suggestions at most.
     */
    const QUERY_LIMIT = 20;

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $numbers = array_filter($ids, fn ($id) => ctype_digit($id));
        $objects = [];
        foreach ($numbers ? Customer::whereIn('id', $numbers)->with('emails')->get() : [] as $customer) {
            if ($this->user->can('view', $customer)) {
                $objects[$customer->id] = $this->object($customer);
            }
        }

        return $this->found($objects, $ids, $properties, (new Conversations($this->user))->state());
    }

    /**
     * Customers whose name matches the text (two characters at least), as the customer search finds
     * them.
     */
    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $limit = $arguments['limit'] ?? self::QUERY_LIMIT;
        if (!is_array($filter) || !is_string($filter['text'] ?? null) || count($filter) != 1) {
            throw new MethodError('unsupportedFilter', 'Customers are queried by text.');
        }
        if (!is_int($limit) || $limit < 0) {
            throw new MethodError('invalidArguments', 'limit is a positive number.');
        }
        $text = trim($filter['text']);
        $ids = [];
        if (mb_strlen($text) >= 2) {
            $data = app(\App\Http\Controllers\CustomersController::class)
                ->ajaxSearch(new \Illuminate\Http\Request(['q' => $text, 'search_by' => 'name', 'use_id' => 1]))
                ->getData(true);
            $ids = array_values(array_unique(array_filter(array_map('strval', array_column($data['results'] ?? [], 'id')))));
        }

        return [
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => (new Conversations($this->user))->state(),
            'canCalculateChanges' => false,
            'position'            => 0,
            'ids'                 => array_slice($ids, 0, min($limit, self::QUERY_LIMIT)),
        ];
    }

    protected function object(Customer $customer)
    {
        $emails = [];
        foreach ($customer->emails as $email) {
            $problem = !empty($email->delivery_problem['kind']) ? $email->delivery_problem : null;
            $emails[] = [
                'id'              => (string) $email->id,
                'email'           => (string) $email->email,
                'deliveryProblem' => $problem ? ['text' => DeliveryReports::flagText($problem), 'reason' => DeliveryReports::reasonText($problem['reason'] ?? '')] : null,
            ];
        }
        $phones = [];
        foreach ($customer->getPhones() as $phone) {
            $phones[] = ['value' => (string) $phone['value'], 'type' => Customer::isDefaultPhoneType($phone['type']) ? null : Customer::getPhoneTypeName($phone['type'])];
        }
        $profiles = [];
        foreach ($customer->getSocialProfiles() as $profile) {
            $formatted = Customer::formatSocialProfile($profile);
            $profiles[] = ['name' => (string) $formatted['type_name'], 'url' => (string) $formatted['value_url']];
        }
        $devices = [];
        foreach (\App\Nostr\CustomerKey::forCustomer($customer->id) as $key) {
            if ($key->label) {
                $devices[] = ['pubkey' => (string) $key->pubkey, 'label' => (string) $key->label];
            }
        }

        return [
            'id'                  => (string) $customer->id,
            // Their name, else the first part of their email.
            'name'                => (string) $customer->getFullName(true, true),
            'firstName'           => (string) $customer->first_name,
            'lastName'            => (string) $customer->last_name,
            'initials'            => mb_strtoupper(mb_substr((string) $customer->first_name, 0, 1).mb_substr((string) $customer->last_name, 0, 1)) ?: mb_strtoupper(mb_substr((string) $customer->getMainEmail(), 0, 1)),
            'photoUrl'            => $customer->photo_url ? $customer->getPhotoUrl() : null,
            'jobTitle'            => (string) $customer->job_title,
            'company'             => (string) $customer->company,
            'channels'            => $customer->getChannels()->map(fn ($channel) => (string) $channel->getChannelName())->filter()->values()->all(),
            'emails'              => $emails,
            'phones'              => $phones,
            'websites'            => array_values(array_map('strval', $customer->getWebsites())),
            'socialProfiles'      => $profiles,
            'location'            => implode(', ', array_filter([$customer->city, $customer->state, $customer->getCountryName()])),
            'address'             => (string) $customer->address,
            'zip'                 => (string) $customer->zip,
            'notes'               => (string) $customer->notes,
            'language'            => $customer->language ?: null,
            'languages'           => array_values(array_map('strval', (array) $customer->languages)),
            'nostrDevices'        => $devices,
            'showsExternalImages' => (bool) $customer->getMeta(\App\Misc\ExternalImages::META_KEY),
        ];
    }
}
