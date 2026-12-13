<?php

namespace App\Jmap\Types;

use App\Customer;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\DeliveryReports;
use App\Misc\Noreply;

/**
 * Email addresses as the composer shows them (an address is its own ID): the customer (customerId)
 * and their name, whether it reads replies (App\Misc\Noreply) and an email to it that failed
 * (App\Misc\DeliveryReports), and customers' addresses matching what the user types (query, filter:
 * text).
 */
class Addresses extends Type
{
    const PROPERTIES = ['id', 'customerId', 'name', 'isNoreply', 'deliveryWarning'];

    /**
     * Suggestions at most.
     */
    const QUERY_LIMIT = 20;

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $flagged = DeliveryReports::flagged($ids);

        $objects = [];
        foreach ($ids as $email) {
            $customer = trim($email) !== '' ? Customer::getByEmail($email) : null;
            $flagged_key = \App\Email::sanitizeEmail(trim($email));
            // Only a customer the user may see.
            $customer = $customer && $this->user->can('view', $customer) ? $customer : null;
            $objects[$email] = [
                'id'              => $email,
                'customerId'      => $customer ? (string) $customer->id : null,
                'name'            => $customer && $customer->getFullName() !== '' ? $customer->getFullName() : null,
                'isNoreply'       => (bool) Noreply::isNoreply($email),
                'deliveryWarning' => $flagged_key && isset($flagged[$flagged_key]) ? DeliveryReports::warningText($email, $flagged[$flagged_key]) : null,
            ];
        }

        return $this->found($objects, $ids, $properties, (new Conversations($this->user))->state());
    }

    /**
     * Customers' addresses matching the text (two characters at least), as the customer search finds
     * them.
     */
    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $limit = $arguments['limit'] ?? self::QUERY_LIMIT;
        if (!is_array($filter) || !is_string($filter['text'] ?? null) || count($filter) != 1) {
            throw new MethodError('unsupportedFilter', 'Addresses are queried by text.');
        }
        if (!is_int($limit) || $limit < 0) {
            throw new MethodError('invalidArguments', 'limit is a positive number.');
        }
        $text = trim($filter['text']);
        $ids = mb_strlen($text) >= 2 ? $this->search($text) : [];

        return [
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => (new Conversations($this->user))->state(),
            'canCalculateChanges' => false,
            'position'            => 0,
            'ids'                 => array_slice($ids, 0, min($limit, self::QUERY_LIMIT)),
        ];
    }

    /**
     * The customer search: addresses whose own or whose customer's name has the text (an address
     * of each customer found, when users see only customers of their mailboxes:
     * app.limit_user_customer_visibility).
     */
    protected function search($q)
    {
        $limited_visibility = config('app.limit_user_customer_visibility') && !$this->user->isAdmin();
        // https://github.com/freescout-help-desk/freescout/issues/5032
        $email = $limited_visibility ? \DB::raw('MAX('.\DB::getTablePrefix().'emails.email)') : 'emails.email';
        $query = Customer::select(['customers.id', 'first_name', 'last_name', $email])
            ->join('emails', 'customers.id', '=', 'emails.customer_id')
            ->where(function ($query) use ($q) {
                $query->where('emails.email', 'like', '%'.$q.'%')
                    ->orWhere('first_name', 'like', '%'.$q.'%')
                    ->orWhere('last_name', 'like', '%'.$q.'%')
                    ->orWhere(!\Helper::isMySql() ? \DB::raw('(first_name || \' \' || last_name)') : \DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%'.$q.'%');
            });
        if ($limited_visibility) {
            $query->join('conversations', 'conversations.customer_id', '=', 'customers.id')
                ->whereIn('conversations.mailbox_id', $this->user->mailboxesIdsCanView())
                ->groupby('customers.id');
        }
        // https://github.com/freescout-helpdesk/freescout/issues/4057
        $addresses = $query->limit(self::QUERY_LIMIT)->get()->map(fn ($customer) => (string) ($customer->email ?? $customer->getMainEmail()));

        return $addresses->filter()->unique()->values()->all();
    }
}
