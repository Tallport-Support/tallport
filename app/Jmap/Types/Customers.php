<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\Customer;
use App\Email;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Misc\DeliveryReports;

/**
 * Customers the user may see (App\Policies\CustomerPolicy): their name and photo, what they do, the
 * channels they write from, their emails (each with a delivery problem when emails to it failed,
 * App\Misc\DeliveryReports), phones, websites and social profiles, where they are, notes, the
 * language replies to them are translated into and those they read besides (languages), their
 * Nostr devices by name, whether images from other servers show in their emails, and (for
 * administrators) their legal hold.
 *
 * Found as the search finds them (query, filter: text, and mailboxId: those with conversations in
 * it); their profile edited (set, update; what its lists offer: choices), another customer merged
 * into them (merge) and an email's delivery problem cleared (clearDeliveryProblem). Their
 * photo is sent to CustomersController::photo().
 */
class Customers extends Type
{
    const PROPERTIES = [
        'id', 'name', 'firstName', 'lastName', 'initials', 'photoUrl', 'jobTitle', 'company', 'channels', 'emails', 'phones',
        'websites', 'socialProfiles', 'location', 'country', 'state', 'city', 'address', 'zip', 'notes', 'language', 'languages',
        'nostrDevices', 'showsExternalImages', 'legalHold',
    ];

    /**
     * What a profile's edit sets (set, update).
     */
    const WRITABLE = [
        'firstName', 'lastName', 'company', 'jobTitle', 'notes', 'language', 'languages', 'emails', 'phones', 'websites',
        'socialProfiles', 'country', 'state', 'city', 'address', 'zip', 'legalHold', 'showsExternalImages', 'photoBlobId',
    ];

    /**
     * What a photo may be (photoBlobId).
     */
    const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    /**
     * A query's results at most, and without a limit.
     */
    const QUERY_LIMIT = 200;
    const QUERY_DEFAULT = 50;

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
     * Customers as the search finds them (filter: text, in their names, company, job title,
     * websites, social profiles, address, emails, phones and Nostr keys; mailboxId: those with
     * conversations in it), by ID.
     */
    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? self::QUERY_DEFAULT;
        if (!is_array($filter) || !is_string($filter['text'] ?? null) || array_diff(array_keys($filter), ['text', 'mailboxId'])) {
            throw new MethodError('unsupportedFilter', 'Customers are queried by text and mailboxId.');
        }
        $mailbox_id = $filter['mailboxId'] ?? null;
        if (($mailbox_id !== null && !is_string($mailbox_id)) || !is_int($position) || $position < 0 || !is_int($limit) || $limit < 0) {
            throw new MethodError('invalidArguments', 'mailboxId is a mailbox\'s ID, position and limit positive numbers.');
        }
        $query = $this->searchQuery(trim($filter['text']), $mailbox_id !== null ? (int) $mailbox_id : null);
        $total = !empty($arguments['calculateTotal']) ? (clone $query)->toBase()->getCountForPagination() : null;
        $ids = $query->offset($position)->limit(min($limit, self::QUERY_LIMIT))->pluck('customers.id');

        return array_filter([
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => (new Conversations($this->user))->state(),
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => $ids->map(fn ($id) => (string) $id)->values()->all(),
            'total'               => $total,
        ], fn ($value) => $value !== null);
    }

    /**
     * The customer search (every word somewhere, case insensitive): only customers of their
     * mailboxes when users see only those (app.limit_user_customer_visibility), and modules'
     * conditions (search.customers.apply_filters).
     */
    protected function searchQuery($q, $mailbox_id)
    {
        $user = $this->user;
        $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();
        $mailbox_ids = $user->mailboxesIdsCanView();
        $like_op = \Helper::isPgSql() ? 'ilike' : 'like';

        // An aggregate for the email: no "Grouping error" in PostgreSQL.
        $query = Customer::select(['customers.*', \DB::raw('MAX('.\DB::getTablePrefix().'emails.email)')])
            ->groupby('customers.id')
            ->leftJoin('emails', function ($join) {
                $join->on('customers.id', '=', 'emails.customer_id');
            });
        foreach (preg_split('/\s+/u', $q) ?: [''] as $word) {
            $like = '%'.mb_strtolower($word).'%';
            $query->where(function ($query) use ($like, $word, $like_op) {
                $query->where('customers.first_name', $like_op, $like)
                    ->orWhere('customers.last_name', $like_op, $like)
                    ->orWhere(!\Helper::isMySql() ? \DB::raw('('.\DB::getTablePrefix().'customers.first_name || \' \' || '.\DB::getTablePrefix().'customers.last_name)') : \DB::raw('CONCAT('.\DB::getTablePrefix().'customers.first_name, " ", '.\DB::getTablePrefix().'customers.last_name)'), $like_op, $like)
                    ->orWhere('customers.company', $like_op, $like)
                    ->orWhere('customers.job_title', $like_op, $like)
                    ->orWhere('customers.websites', $like_op, $like)
                    ->orWhere('customers.social_profiles', $like_op, $like)
                    ->orWhere('customers.address', $like_op, $like)
                    ->orWhere('customers.city', $like_op, $like)
                    ->orWhere('customers.state', $like_op, $like)
                    ->orWhere('customers.zip', $like_op, $like)
                    ->orWhere('emails.email', $like_op, $like);
                $phone_numeric = \Helper::phoneToNumeric($word);
                if ($phone_numeric) {
                    $query->orWhere('customers.phones', $like_op, '%"'.$phone_numeric.'"%');
                }
                // A Nostr key (npub).
                if (str_starts_with(strtolower($word), 'npub1') && ($pubkey = \App\Nostr\Keys::toHex($word))) {
                    $query->orWhereIn('customers.id', \App\Nostr\CustomerKey::where('pubkey', $pubkey)->select('customer_id'));
                }
            });
        }

        $filters = [];
        if ($mailbox_id !== null) {
            // Not one of theirs: none.
            $filters['mailbox'] = in_array($mailbox_id, $mailbox_ids) ? $mailbox_id : 0;
            $query->join('conversations', 'conversations.customer_id', '=', 'customers.id')
                ->where('conversations.mailbox_id', '=', $filters['mailbox']);
        } elseif ($limited_visibility) {
            $query->join('conversations', 'conversations.customer_id', '=', 'customers.id')
                ->whereIn('conversations.mailbox_id', $mailbox_ids);
        }

        return \Eventy::filter('search.customers.apply_filters', $query, $filters, $q)->orderBy('customers.id');
    }

    /**
     * Their profiles edited (update: the properties given, WRITABLE), as Edit Profile saves them: an
     * email of another customer comes to this one with that email's conversations (updated says
     * which, emailsMovedFrom: [{email, customerId, name}]), one removed goes back to whoever it
     * belongs to. A photo is uploaded, then set as photoBlobId (JPG, PNG or GIF; photoUrl then has
     * it). Customers aren't made or deleted here.
     */
    public function set(array $arguments)
    {
        foreach (['create', 'update'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || ($arguments[$name] && array_is_list($arguments[$name])))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $update = $arguments['update'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy)) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        if (count($arguments['create'] ?? []) + count($update) + count($destroy) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $state = (new Conversations($this->user))->state();
        $not_created = [];
        foreach (array_keys($arguments['create'] ?? []) as $creation_id) {
            $not_created[$creation_id] = (new SetError('forbidden', 'Customers come with their conversations, not here.'))->toArray();
        }
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $customer = ctype_digit($id) ? Customer::find((int) $id) : null;
                if (!$customer || !$this->user->can('view', $customer)) {
                    throw new SetError('notFound');
                }
                $updated[$id] = $this->update($customer, $patch);
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }
        $not_destroyed = [];
        foreach ($destroy as $id) {
            $not_destroyed[(string) $id] = (new SetError('forbidden', 'Customers aren\'t deleted here.'))->toArray();
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $state,
            'newState'     => (new Conversations($this->user))->state(),
            'created'      => null,
            'updated'      => $updated ?: null,
            'destroyed'    => null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    /**
     * Clears an email's delivery problem (emailId: one of the emails of a customer the user sees),
     * flagged when emails to it failed (App\Misc\DeliveryReports).
     */
    public function clearDeliveryProblem(array $arguments)
    {
        $id = $arguments['emailId'] ?? null;
        $email = is_string($id) && ctype_digit($id) ? Email::find($id) : null;
        if (!$email || !$email->customer || !$this->user->can('view', $email->customer)) {
            throw new MethodError('notFound', __('Not enough permissions'));
        }
        $email->delivery_problem = null;
        $email->save();

        return ['accountId' => Session::ACCOUNT_ID, 'emailId' => $id];
    }

    /**
     * What a profile's edit offers: the countries, phone types and social profiles, each [code, name].
     */
    public function choices(array $arguments)
    {
        $options = fn ($list) => array_map(fn ($value, $name) => [$value, $name], array_keys($list), array_values($list));

        return [
            'accountId'      => Session::ACCOUNT_ID,
            'countries'      => $options(array_map(fn ($name) => __($name), Customer::$countries)),
            'phoneTypes'     => $options(array_map(fn ($code) => Customer::getPhoneTypeName($code), array_combine(array_keys(Customer::$phone_types), array_keys(Customer::$phone_types)))),
            'socialProfiles' => $options(array_map(fn ($name) => __($name), Customer::$social_type_names)),
        ];
    }

    /**
     * Another customer (otherId) merged into one (id): their emails, phones, conversations and the
     * rest are this one's now (Customer::mergeWith()), and they're gone.
     */
    public function merge(array $arguments)
    {
        $id = $arguments['id'] ?? null;
        $other_id = $arguments['otherId'] ?? null;
        if (!is_string($id) || !ctype_digit($id) || !is_string($other_id) || !ctype_digit($other_id)) {
            throw new MethodError('invalidArguments', 'id and otherId are customers\' IDs.');
        }
        if ($id === $other_id) {
            throw new MethodError('invalidArguments', __('Cannot merge the same customer'));
        }
        $customer = Customer::find((int) $id);
        $other = Customer::find((int) $other_id);
        if (!$customer || !$other || !$this->user->can('view', $customer) || !$this->user->can('view', $other)) {
            throw new MethodError('notFound');
        }
        $customer->mergeWith($other);

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $customer->id];
    }

    /**
     * A profile's edit checked whole, then saved as Edit Profile saved it (CustomersController
     * before): emails, then the conversations of emails moved between customers.
     */
    protected function update(Customer $customer, $patch)
    {
        if (!is_array($patch) || !$patch || array_is_list($patch)) {
            throw new SetError('invalidPatch', 'A patch is an object.');
        }
        if ($unknown = array_values(array_diff(array_keys($patch), self::WRITABLE))) {
            throw new SetError('invalidProperties', 'Unknown properties.', $unknown);
        }
        if (array_key_exists('legalHold', $patch) && (!$this->user->isAdmin() || !in_array($patch['legalHold'], [true, false, null], true))) {
            throw new SetError($this->user->isAdmin() ? 'invalidProperties' : 'forbidden', 'legalHold is true or false, set by administrators.', ['legalHold']);
        }
        if (array_key_exists('showsExternalImages', $patch) && !is_bool($patch['showsExternalImages'])) {
            throw new SetError('invalidProperties', 'showsExternalImages is true or false.', ['showsExternalImages']);
        }
        $columns = [
            'firstName' => 'first_name', 'lastName' => 'last_name', 'company' => 'company', 'jobTitle' => 'job_title', 'notes' => 'notes',
            'country' => 'country', 'state' => 'state', 'city' => 'city', 'address' => 'address', 'zip' => 'zip',
        ];
        $data = [];
        foreach ($columns as $property => $column) {
            if (array_key_exists($property, $patch)) {
                if ($patch[$property] !== null && !is_string($patch[$property])) {
                    throw new SetError('invalidProperties', $property.' is text.', [$property]);
                }
                $data[$column] = trim((string) $patch[$property]);
            }
        }
        $list = function ($property, $item) use ($patch) {
            $value = $patch[$property];
            if (!is_array($value) || !array_is_list($value)) {
                throw new SetError('invalidProperties', $property.' is a list.', [$property]);
            }
            $items = [];
            foreach ($value as $one) {
                $one = $item($one);
                if ($one === false) {
                    throw new SetError('invalidProperties', 'Not a '.$property.' item.', [$property]);
                }
                if ($one !== null) {
                    $items[] = $one;
                }
            }

            return $items;
        };
        if (array_key_exists('emails', $patch)) {
            $data['emails'] = $list('emails', fn ($email) => is_string($email) ? (trim($email) !== '' ? trim($email) : null) : false);
        }
        if (array_key_exists('websites', $patch)) {
            $data['websites'] = $list('websites', fn ($website) => is_string($website) ? (trim($website) !== '' ? trim($website) : null) : false);
        }
        $typed = fn ($known) => function ($item) use ($known) {
            if (!is_array($item) || !is_string($item['value'] ?? null) || !is_int($item['typeId'] ?? null) || !array_key_exists($item['typeId'], $known)) {
                return false;
            }

            return trim($item['value']) !== '' ? ['type' => $item['typeId'], 'value' => trim($item['value'])] : null;
        };
        if (array_key_exists('phones', $patch)) {
            $data['phones'] = $list('phones', $typed(Customer::$phone_types));
        }
        if (array_key_exists('socialProfiles', $patch)) {
            $data['social_profiles'] = $list('socialProfiles', $typed(Customer::$social_types));
        }
        $languages = array_keys(\App\Ai\Settings::LANGUAGES);
        if (array_key_exists('language', $patch) && $patch['language'] !== null && !in_array($patch['language'], $languages, true)) {
            throw new SetError('invalidProperties', __('Error occurred'), ['language']);
        }
        if (array_key_exists('languages', $patch) && (!is_array($patch['languages']) || array_diff($patch['languages'], $languages))) {
            throw new SetError('invalidProperties', __('Error occurred'), ['languages']);
        }

        $validator = \Validator::make($data, [
            'first_name' => 'nullable|string|max:255',
            'last_name'  => 'nullable|string|max:255',
            'company'    => 'nullable|string|max:255',
            'job_title'  => 'nullable|string|max:255',
            'city'       => 'nullable|string|max:255',
            'state'      => 'nullable|string|max:255',
            'address'    => 'nullable|string|max:255',
            'zip'        => 'nullable|string|max:12',
            'country'    => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Customer::$countries))],
            'emails.*'   => 'email|distinct|max:191',
        ]);
        $validator->setAttributeNames([
            'first_name' => __('First Name'), 'last_name' => __('Last Name'), 'company' => __('Company'), 'job_title' => __('Job Title'),
            'city' => __('City'), 'state' => __('State'), 'address' => __('Address'), 'zip' => __('ZIP'), 'country' => __('Country'), 'emails.*' => __('Email'),
        ]);
        if ($validator->fails()) {
            $properties = array_flip($columns) + ['emails' => 'emails'];
            $failed = array_unique(array_map(fn ($key) => $properties[explode('.', $key)[0]] ?? $key, array_keys($validator->errors()->messages())));
            throw new SetError('invalidProperties', implode(' ', $validator->errors()->all()), array_values($failed));
        }
        // A name or an email at least.
        $first_name = $data['first_name'] ?? (string) $customer->first_name;
        $emails = $data['emails'] ?? $customer->emails()->pluck('email')->all();
        if ($first_name === '' && !$emails && (array_key_exists('firstName', $patch) || array_key_exists('emails', $patch))) {
            throw new SetError('invalidProperties', __('validation.required_without', ['attribute' => __('First Name'), 'values' => __('Email')]), ['firstName', 'emails']);
        }
        // A photo: an uploaded image, made the photo's size (stored before anything else changes).
        $photo_url = null;
        if (array_key_exists('photoBlobId', $patch)) {
            $photo = is_string($patch['photoBlobId']) ? \App\Jmap\Blobs::get($this->user, $patch['photoBlobId']) : null;
            if ($photo === null) {
                throw new SetError('blobNotFound', 'photoBlobId is an uploaded file.', ['photoBlobId']);
            }
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($photo);
            if (!in_array($type, self::PHOTO_TYPES, true)) {
                throw new SetError('invalidProperties', __('validation.mimes', ['attribute' => __('Photo'), 'values' => 'jpeg, png, jpg, gif']), ['photoBlobId']);
            }
            $path = tempnam(sys_get_temp_dir(), 'photo');
            try {
                file_put_contents($path, $photo);
                $photo_url = $customer->savePhoto($path, $type);
            } finally {
                @unlink($path);
            }
            if (!$photo_url) {
                throw new SetError('invalidProperties', __('Error occurred processing the image. Make sure that PHP GD extension is enabled.'), ['photoBlobId']);
            }
        }

        // Emails another customer has: theirs no longer (with a name when it was all they had).
        $moved = [];
        $old_emails = $customer->emails()->pluck('email')->all();
        $added = isset($data['emails']) ? array_diff($data['emails'], $old_emails) : [];
        $removed = isset($data['emails']) ? array_diff($old_emails, $data['emails']) : [];
        $taken = [];
        foreach ($added as $address) {
            $email = Email::where('email', $address)->first();
            if (!$email || !$email->customer || $email->customer_id == $customer->id) {
                continue;
            }
            if (!$this->user->can('view', $email->customer)) {
                throw new SetError('forbidden', __('The specified email belongs to a customer from an inaccessible mailbox.'), ['emails']);
            }
            $taken[] = $email;
        }
        foreach ($taken as $email) {
            $other = $email->customer;
            if (!$other->first_name && count($other->emails) == 1) {
                // The name given, else the profile's, else the email's.
                $name = ($data['first_name'] ?? '') ?: ((string) $customer->first_name ?: mb_ucfirst(mb_strtolower($email->getNameFromEmail())));
                $other->first_name = $name;
                $other->save();
            }
            $moved[] = ['email' => $email->email, 'customerId' => (string) $other->id, 'name' => (string) $other->getFullName(true)];
        }

        if (array_key_exists('legalHold', $patch)) {
            if ($patch['legalHold'] && !$customer->retention_hold_at) {
                $customer->retention_hold_at = now();
                $customer->retention_hold_by = $this->user->id;
            } elseif (!$patch['legalHold']) {
                $customer->retention_hold_at = null;
                $customer->retention_hold_by = null;
            }
        }
        $customer->setData($data);
        if (array_key_exists('language', $patch)) {
            $customer->language = $patch['language'];
        }
        if (array_key_exists('languages', $patch)) {
            $customer->languages = array_values(array_unique($patch['languages'])) ?: null;
        }
        if (array_key_exists('showsExternalImages', $patch)) {
            // Images from other servers in their emails: shown always, or asked about (App\Misc\ExternalImages).
            $customer->setMeta(\App\Misc\ExternalImages::META_KEY, $patch['showsExternalImages'] ? 1 : 0);
        }
        if ($photo_url) {
            $customer->photo_url = $photo_url;
            $customer->photo_type = Customer::PHOTO_TYPE_UKNOWN;
            \App\Jmap\Blobs::delete($this->user, $patch['photoBlobId']);
        }
        $customer->save();
        if (isset($data['emails'])) {
            $customer->syncEmails($data['emails']);
        }

        // The conversations of the emails it took: this customer's (all of the other customer's,
        // phone ones too, when it was the only email they had).
        foreach ($taken as $email) {
            $other_id = $email->customer_id;
            $conversations = Email::where('customer_id', $other_id)->exists()
                ? Conversation::where('customer_id', $other_id)->where('customer_email', $email->email)->get()
                : Conversation::where('customer_id', $other_id)->get();
            foreach ($conversations as $conversation) {
                $conversation->changeCustomer($email->email, $customer, $this->user);
            }
        }
        // Those of emails it no longer has: whoever has the email now.
        foreach ($removed as $address) {
            $email = Email::where('email', $address)->first();
            if ($email) {
                foreach (Conversation::where('customer_email', $email->email)->get() as $conversation) {
                    $conversation->changeCustomer($email->email, $email->customer, $this->user);
                }
            }
        }

        \Eventy::action('customer.updated', $customer);

        return $moved ? ['emailsMovedFrom' => $moved] : null;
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
            $phones[] = [
                'value'  => (string) $phone['value'],
                'type'   => Customer::isDefaultPhoneType($phone['type']) ? null : Customer::getPhoneTypeName($phone['type']),
                'typeId' => (int) $phone['type'],
            ];
        }
        $profiles = [];
        foreach ($customer->getSocialProfiles() as $profile) {
            if (!isset($profile['type'], $profile['value'])) {
                continue;
            }
            $formatted = Customer::formatSocialProfile($profile);
            $profiles[] = ['name' => (string) $formatted['type_name'], 'url' => (string) $formatted['value_url'], 'typeId' => (int) $profile['type'], 'value' => (string) $profile['value']];
        }
        // Since when and by whom (administrators see it).
        $hold = $this->user->isAdmin() && $customer->retention_hold_at
            ? ['since' => self::date($customer->retention_hold_at), 'by' => (string) (\App\User::find($customer->retention_hold_by)?->getFullName() ?? '?')]
            : null;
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
            'country'             => (string) $customer->country,
            'state'               => (string) $customer->state,
            'city'                => (string) $customer->city,
            'address'             => (string) $customer->address,
            'zip'                 => (string) $customer->zip,
            'notes'               => (string) $customer->notes,
            'language'            => $customer->language ?: null,
            'languages'           => array_values(array_map('strval', (array) $customer->languages)),
            'nostrDevices'        => $devices,
            'showsExternalImages' => (bool) $customer->getMeta(\App\Misc\ExternalImages::META_KEY),
            'legalHold'           => $hold,
        ];
    }
}
