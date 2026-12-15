<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Email;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Customer profiles: creating, viewing, editing, merging and searching. Their pages are drawn by the
 * browser (js/app/customer.js).
 */
class CustomersTest extends FeatureTestCase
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

    protected function receiveFrom($from, $subject)
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from'    => $from,
            'to'      => $this->mailbox->email,
            'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->where('subject', $subject)->first();
    }

    /**
     * Change Customer's new customer (Conversation/changeCustomer with a name).
     */
    public function testCreateCustomer()
    {
        $conversation = $this->receiveFrom('Casey <casey@customer.example.org>', 'A question');

        $this->result('Conversation/changeCustomer', [
            'id' => (string) $conversation->id, 'email' => 'robin@customer.example.org', 'firstName' => 'Robin', 'lastName' => 'Buyer',
        ]);

        $customer = Customer::getByEmail('robin@customer.example.org');
        $this->assertNotNull($customer);
        $this->assertSame('Robin', $customer->first_name);
        $this->assertSame('Buyer', $customer->last_name);
    }

    public function testCreateCustomerWithExistingEmailFails()
    {
        $this->createCustomer('robin@customer.example.org');
        $conversation = $this->receiveFrom('Casey <casey@customer.example.org>', 'A question');

        $refused = $this->jmap([['Conversation/changeCustomer', ['id' => (string) $conversation->id, 'email' => 'robin@customer.example.org', 'firstName' => 'Robin'], 'c']])['c'];

        $this->assertSame(['error', 'invalidArguments'], [$refused[0], $refused[1]['type']]);
        $this->assertStringContainsString('already been taken', $refused[1]['description']);
        $this->assertSame(1, Email::where('email', 'robin@customer.example.org')->count());
    }

    public function testProfileListsTheirConversations()
    {
        $robins = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Robin\'s question');
        $this->receiveFrom('Sam Other <sam@customer.example.org>', 'Sam\'s question');
        $customer = Customer::getByEmail('robin@customer.example.org');

        $data = $this->customerPage($this->actingAs($this->agent)->get('/customers/'.$customer->id));
        $this->assertSame([(string) $robins->id], $data['conversations']['ids']);
        $this->assertSame('Robin Buyer', $data['customer']['list'][0]['name']);
    }

    public function testProfileHidesConversationsFromInaccessibleMailboxes()
    {
        $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Robin\'s question');
        $customer = Customer::getByEmail('robin@customer.example.org');
        $outsider = $this->createUser();

        $this->assertSame([], $this->customerPage($this->actingAs($outsider)->get('/customers/'.$customer->id))['conversations']['ids']);
    }

    /**
     * Each of a customer's pages, for a customer there is.
     */
    public function testProfilePages()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        foreach (['/edit', '/merge', '/nostr', ''] as $path) {
            $data = $this->customerPage($this->actingAs($this->agent)->get('/customers/'.$customer->id.$path));
            $this->assertSame([(string) $customer->id, []], [$data['customer']['list'][0]['id'], $data['keys']['ids']], $path);
        }
        $this->actingAs($this->agent)->get('/customers/999999/edit')->assertNotFound();
        // The Nostr tab shows for customers without keys only with Nostr in a mailbox.
        $this->assertFalse(\App\Misc\BrowserApp::config($this->agent)['nostr_active']);
    }

    /**
     * What Edit Profile's lists offer (Customer/choices).
     */
    public function testProfileChoices()
    {
        $choices = $this->result('Customer/choices', []);

        $this->assertContains(['US', 'United States'], $choices['countries']);
        $this->assertSame([1, 'Work'], $choices['phoneTypes'][0]);
        $this->assertNotEmpty($choices['socialProfiles']);
    }

    public function testEditCustomer()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        $result = $this->result('Customer/set', ['update' => [(string) $customer->id => [
            'firstName' => 'Robin',
            'lastName'  => 'Buyer',
            'jobTitle'  => 'Purchaser',
            'emails'    => ['robin@customer.example.org', 'robin@work.example.org'],
        ]]]);

        $this->assertSame([(string) $customer->id => null], $result['updated']);
        $customer->refresh();
        $this->assertSame('Buyer', $customer->last_name);
        $this->assertSame('Purchaser', $customer->job_title);
        $this->assertEquals(
            ['robin@customer.example.org', 'robin@work.example.org'],
            $customer->emails()->orderBy('email')->pluck('email')->all()
        );

        // Mail from the added address now belongs to the same customer.
        $conversation = $this->receiveFrom('robin@work.example.org', 'From work');
        $this->assertEquals($customer->id, $conversation->customer_id);
    }

    public function testMergeCustomers()
    {
        $first = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'First address');
        $second = $this->receiveFrom('R. Buyer <robin@work.example.org>', 'Second address');
        $robin = Customer::find($first->customer_id);
        $duplicate = Customer::find($second->customer_id);
        $this->assertNotEquals($robin->id, $duplicate->id);

        $this->assertSame((string) $robin->id, $this->result('Customer/merge', ['id' => (string) $robin->id, 'otherId' => (string) $duplicate->id])['id']);

        $this->assertEquals($robin->id, $second->fresh()->customer_id);
        $this->assertEquals($robin->id, $second->threads()->first()->customer_id);
        $this->assertEquals(
            ['robin@customer.example.org', 'robin@work.example.org'],
            $robin->emails()->orderBy('email')->pluck('email')->all()
        );
        $this->assertNull(Customer::find($duplicate->id), 'The merged customer should be deleted.');
    }

    /**
     * What a customer's page asks for (js/app/customer.js): them, their keys and their conversations.
     */
    protected function customerPage($response)
    {
        $id = (string) $response->baseRequest->route('id');

        return $this->asks($response, [
            ['Customer/get', ['ids' => [$id]], 'customer'],
            ['NostrKey/query', ['filter' => ['customerId' => $id]], 'keys'],
            ['Conversation/query', ['filter' => ['customerId' => $id], 'sort' => [['property' => 'createdAt', 'isAscending' => false]], 'limit' => 50, 'calculateTotal' => true], 'conversations'],
        ]);
    }

    public function testSearchByNameAndEmail()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin', 'last_name' => 'Buyer']);
        $this->createCustomer('sam@customer.example.org', ['first_name' => 'Sam', 'last_name' => 'Other']);

        // Addresses (the composer's suggestions): an address is its own ID.
        $this->assertSame(['robin@customer.example.org'], $this->result('Address/query', ['filter' => ['text' => 'Robin Buy']])['ids']);
        $this->assertSame('Robin Buyer', $this->result('Address/get', ['ids' => ['robin@customer.example.org']])['list'][0]['name']);
        $this->assertSame(['robin@customer.example.org'], $this->result('Address/query', ['filter' => ['text' => 'robin@customer']])['ids']);

        // Customers (Change Customer, the search page).
        $this->assertSame([(string) $robin->id], $this->result('Customer/query', ['filter' => ['text' => 'Robin']])['ids']);
    }
}
