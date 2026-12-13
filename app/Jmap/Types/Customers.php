<?php

namespace App\Jmap\Types;

use App\Customer;
use App\Misc\DeliveryReports;

/**
 * Customers the user may see (App\Policies\CustomerPolicy): their name and photo, what they do, the
 * channels they write from, their emails (each with a delivery problem when emails to it failed,
 * App\Misc\DeliveryReports), phones, websites and social profiles, where they are, notes, the
 * language replies to them are translated into and those they read besides (languages), their
 * Nostr devices by name, and whether images from other servers show in their emails.
 */
class Customers extends Type
{
    const PROPERTIES = [
        'id', 'name', 'firstName', 'lastName', 'initials', 'photoUrl', 'jobTitle', 'company', 'channels', 'emails', 'phones',
        'websites', 'socialProfiles', 'location', 'address', 'zip', 'notes', 'language', 'languages', 'nostrDevices',
        'showsExternalImages',
    ];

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
