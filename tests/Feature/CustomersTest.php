<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Email;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Customer profiles: creating, viewing, editing, merging and searching. Their pages are drawn by the
 * browser (js/app/customer.js) from the API's answers given with them (BrowserApp::customerData()).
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

    public function testCreateCustomer()
    {
        $response = $this->postAjax($this->agent, '/customers/ajax', [
            'action'     => 'create',
            'first_name' => 'Robin',
            'last_name'  => 'Buyer',
            'email'      => 'robin@customer.example.org',
        ]);

        $this->assertSame('success', $response->json()['status'], json_encode($response->json()));
        $customer = Customer::getByEmail('robin@customer.example.org');
        $this->assertNotNull($customer);
        $this->assertSame('Robin', $customer->first_name);
        $this->assertSame('Buyer', $customer->last_name);
    }

    public function testCreateCustomerWithExistingEmailFails()
    {
        $this->createCustomer('robin@customer.example.org');

        $response = $this->postAjax($this->agent, '/customers/ajax', [
            'action'     => 'create',
            'first_name' => 'Robin',
            'email'      => 'robin@customer.example.org',
        ]);

        $this->assertSame('error', $response->json()['status']);
        $this->assertStringContainsString('already been taken', $response->json()['msg']);
        $this->assertSame(1, Email::where('email', 'robin@customer.example.org')->count());
    }

    public function testProfileListsTheirConversations()
    {
        $robins = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Robin\'s question');
        $this->receiveFrom('Sam Other <sam@customer.example.org>', 'Sam\'s question');
        $customer = Customer::getByEmail('robin@customer.example.org');

        $response = $this->actingAs($this->agent)->get('/customers/'.$customer->id);

        $response->assertStatus(200)->assertSee('Robin Buyer - ', false)->assertSee('data-app-customer-card', false);
        $data = $this->pageData($response);
        $this->assertSame('conversations', $data['tab']);
        $this->assertSame([(string) $robins->id], $this->response($data, 'query')['ids']);
        $this->assertSame('Robin Buyer', $this->response($data, 'customer')['list'][0]['name']);
        $this->assertSame([(string) $robins->id], $this->result('Conversation/query', ['filter' => ['customerId' => (string) $customer->id], 'sort' => [['property' => 'createdAt', 'isAscending' => false]]])['ids']);
    }

    public function testProfileHidesConversationsFromInaccessibleMailboxes()
    {
        $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Robin\'s question');
        $customer = Customer::getByEmail('robin@customer.example.org');
        $outsider = $this->createUser();

        $response = $this->actingAs($outsider)->get('/customers/'.$customer->id)->assertStatus(200);

        $this->assertSame([], $this->response($this->pageData($response), 'query')['ids']);
    }

    /**
     * Each of a customer's pages: its tab, with what it shows.
     */
    public function testProfilePages()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        foreach (['edit' => '/edit', 'merge' => '/merge', 'nostr' => '/nostr', 'conversations' => ''] as $tab => $path) {
            $data = $this->pageData($this->actingAs($this->agent)->get('/customers/'.$customer->id.$path)->assertOk());
            $this->assertSame($tab, $data['tab']);
            $this->assertSame([], $this->response($data, 'keys')['list']);
            $this->assertSame($tab == 'edit', !empty($data['options']['countries']), $tab);
        }
        $this->actingAs($this->agent)->get('/customers/999999/edit')->assertNotFound();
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
     * The page's data (BrowserApp::customerData()).
     */
    protected function pageData($response)
    {
        $this->assertSame(1, preg_match('#<script type="application/json" class="app-customer-data">(.*?)</script>#s', $response->getContent(), $match));

        return json_decode($match[1], true);
    }

    /**
     * One of the page's API answers.
     */
    protected function response(array $data, $id)
    {
        $found = collect($data['methodResponses'])->firstWhere(2, $id);
        $this->assertNotNull($found, $id);

        return $found[1];
    }

    public function testSearchByNameAndEmail()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin', 'last_name' => 'Buyer']);
        $this->createCustomer('sam@customer.example.org', ['first_name' => 'Sam', 'last_name' => 'Other']);

        // Results feed recipient fields, so their id is the email address.
        $by_name = $this->actingAs($this->agent)->get('/customers/ajax-search?search_by=all&q=Robin+Buy')->json();
        $this->assertSame([['id' => 'robin@customer.example.org', 'text' => 'Robin Buyer <robin@customer.example.org>']], $by_name['results']);

        $by_email = $this->actingAs($this->agent)->get('/customers/ajax-search?search_by=email&q=robin@customer')->json();
        $this->assertSame(['robin@customer.example.org'], array_column($by_email['results'], 'id'));

        // use_id asks for customer ids instead (e.g. when picking a customer to merge).
        $by_id = $this->actingAs($this->agent)->get('/customers/ajax-search?search_by=all&q=Robin&use_id=1')->json();
        $this->assertSame([$robin->id], array_column($by_id['results'], 'id'));
    }
}
