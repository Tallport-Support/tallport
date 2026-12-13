<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * The open conversation's customer inspector, drawn by the browser (public/js/app/inspector.js):
 * the customer (Customer/get), what the conversation adds (Details/get) and their previous
 * conversations (Conversation/query).
 */
class ConversationInspectorTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function conversation($subject, $from = 'Casey Customer <casey@customer.example.org>')
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => $from, 'to' => $this->mailbox->email, 'subject' => $subject]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function customer(Customer $customer, $user = null)
    {
        return $this->result('Customer/get', ['ids' => [(string) $customer->id]], $user)['list'][0];
    }

    public function testTheCustomer()
    {
        $customer = $this->conversation('Broken zipper')->customer;
        $customer->job_title = 'Buyer';
        $customer->company = 'Acme';
        $customer->city = 'Utrecht';
        $customer->notes = 'Prefers email.';
        $customer->setPhones([['value' => '+31 30 123 4567', 'type' => Customer::PHONE_TYPE_WORK], ['value' => '+31 6 1234 5678', 'type' => Customer::PHONE_TYPE_MOBILE]]);
        $customer->setWebsites(['https://acme.example.org']);
        $customer->setSocialProfiles([['value' => 'linkedin.com/in/casey', 'type' => Customer::SOCIAL_TYPE_LINKEDIN]]);
        $customer->save();
        \App\Nostr\CustomerKey::link($customer, str_repeat('a', 64), \App\Nostr\CustomerKey::SOURCE_MANUAL, 'Phone');
        \App\Nostr\CustomerKey::link($customer, str_repeat('b', 64));

        $shown = $this->customer($customer);
        $this->assertSame(['Casey Customer', 'CC', 'Buyer', 'Acme', 'Utrecht', 'Prefers email.'], [$shown['name'], $shown['initials'], $shown['jobTitle'], $shown['company'], $shown['location'], $shown['notes']]);
        $this->assertSame([['id' => (string) $customer->emails->first()->id, 'email' => 'casey@customer.example.org', 'deliveryProblem' => null]], $shown['emails']);
        // The default type of phone goes unsaid.
        $this->assertSame([
            ['value' => '+31 30 123 4567', 'type' => null, 'typeId' => Customer::PHONE_TYPE_WORK],
            ['value' => '+31 6 1234 5678', 'type' => Customer::getPhoneTypeName(Customer::PHONE_TYPE_MOBILE), 'typeId' => Customer::PHONE_TYPE_MOBILE],
        ], $shown['phones']);
        $this->assertSame(['https://acme.example.org'], $shown['websites']);
        $this->assertSame([['name' => Customer::$social_type_names[Customer::SOCIAL_TYPE_LINKEDIN], 'url' => 'http://linkedin.com/in/casey', 'typeId' => Customer::SOCIAL_TYPE_LINKEDIN, 'value' => 'linkedin.com/in/casey']], $shown['socialProfiles']);
        // Devices by name: an unnamed key isn't one.
        $this->assertSame([['pubkey' => str_repeat('a', 64), 'label' => 'Phone']], $shown['nostrDevices']);
        $this->assertFalse($shown['showsExternalImages']);
        $this->assertNull($shown['language']);

        // Only a customer the user may see.
        config(['app.limit_user_customer_visibility' => true]);
        $this->assertSame([(string) $customer->id], $this->result('Customer/get', ['ids' => [(string) $customer->id]], $this->createUser())['notFound']);
        $this->assertSame('Casey Customer', $this->customer($customer)['name']);
    }

    /**
     * What the conversation adds: a website chat's visitor, the customer's time and the AI tokens used.
     */
    public function testWhatTheConversationAdds()
    {
        $conversation = $this->conversation('Broken zipper');
        $details = fn () => $this->result('Details/get', ['ids' => [(string) $conversation->id], 'properties' => ['visitor', 'senderTimeOffset', 'isTranslated', 'aiTokens']])['list'][0];
        $this->assertSame(['id' => (string) $conversation->id, 'visitor' => null, 'senderTimeOffset' => \App\Misc\SenderTime::offset($conversation), 'isTranslated' => false, 'aiTokens' => \App\Ai\Usage::forConversation($conversation)], $details());

        $conversation->channel = \App\WebChat\WebChat::CHANNEL;
        $conversation->save();
        $visitor = new \App\WebChat\Visitor();
        $visitor->forceFill(['conversation_id' => $conversation->id, 'mailbox_id' => $this->mailbox->id, 'token' => str_repeat('t', 40), 'page' => 'https://shop.example.org/cart', 'data' => json_encode(['plan' => 'Pro', 'account_id' => 42, 'tags' => ['a']])]);
        $visitor->save();
        $this->assertSame(['isBlocked' => false, 'page' => 'https://shop.example.org/cart', 'data' => [['name' => 'Plan', 'value' => 'Pro'], ['name' => 'Account id', 'value' => '42']]], $details()['visitor']);
    }

    /**
     * Their previous conversations in the mailbox: published, not spam, newest first.
     */
    public function testPreviousConversations()
    {
        $first = $this->conversation('First question');
        $spam = $this->conversation('Cheap watches');
        $spam->changeStatus(Conversation::STATUS_SPAM, $this->agent);
        $this->conversation('Not theirs', 'sam@customer.example.org');
        $current = $this->conversation('Second question');

        $previous = $this->result('Conversation/query', [
            'filter' => ['operator' => 'AND', 'conditions' => [
                ['customerId' => (string) $current->customer_id, 'mailboxId' => (string) $this->mailbox->id, 'state' => Conversation::STATE_PUBLISHED],
                ['operator' => 'NOT', 'conditions' => [['status' => Conversation::STATUS_SPAM]]],
            ]],
            'sort'           => [['property' => 'createdAt', 'isAscending' => false]],
            'calculateTotal' => true,
        ]);
        $this->assertSame([(string) $current->id, (string) $first->id], $previous['ids']);
        $this->assertSame(2, $previous['total']);
        $this->assertSame('invalidArguments', $this->failure('Conversation/query', ['filter' => ['state' => 'published']]));
    }
}
