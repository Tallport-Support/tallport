<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Email;
use App\Thread;
use App\User;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * A customer's profile edited (Customer/set: legal hold, moving emails between customers) and
 * merged (Customer/merge), their photo (CustomersController::photo()), limited customer visibility,
 * the customer search and the ajax actions.
 */
class CustomersControllerTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $admin;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser();
        $this->admin = $this->createAdmin();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function receiveFrom($from, $subject, $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from'    => $from,
            'to'      => $mailbox->email,
            'subject' => $subject,
        ]));

        return Conversation::where('mailbox_id', $mailbox->id)->where('subject', $subject)->first();
    }

    /**
     * Their profile saved (Customer/set): what it says of them ([updated, notUpdated] for the customer).
     */
    protected function saveProfile($user, Customer $customer, array $patch)
    {
        $result = $this->result('Customer/set', ['update' => [(string) $customer->id => $patch]], $user);

        return [$result['updated'][(string) $customer->id] ?? null, $result['notUpdated'][(string) $customer->id] ?? null];
    }

    protected function sendPhoto($user, Customer $customer, $file)
    {
        \Session::start();

        return $this->actingAs($user)->post(route('customers.photo', ['id' => $customer->id]), ['_token' => csrf_token(), 'photo' => $file]);
    }

    // Saving the profile.

    public function testPhotoIsResizedAndSaved()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        $response = $this->sendPhoto($this->agent, $customer, UploadedFile::fake()->image('me.png', 300, 200))->assertOk();

        $customer->refresh();
        $this->assertSame(['status' => 'success', 'photoUrl' => $customer->getPhotoUrl()], $response->json());
        $this->assertStringEndsWith('.jpg', $customer->photo_url);
        $this->assertSame(Customer::PHOTO_TYPE_UKNOWN, (int) $customer->photo_type, 'Their own photo: not replaced by Gravatar.');
        \Storage::disk('local')->assertExists(Customer::PHOTO_DIRECTORY.'/'.$customer->photo_url);
        $this->assertSame($customer->getPhotoUrl(), $this->result('Customer/get', ['ids' => [(string) $customer->id], 'properties' => ['photoUrl']])['list'][0]['photoUrl']);
    }

    public function testBrokenImageIsRejected()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        // A GIF signature and nothing an image library can read.
        $response = $this->sendPhoto($this->agent, $customer, UploadedFile::fake()->createWithContent('me.gif', 'GIF89a'))->json();
        $this->assertSame('error', $response['status']);
        $this->assertNull($customer->fresh()->photo_url);

        $this->assertSame('error', $this->sendPhoto($this->agent, $customer, UploadedFile::fake()->create('notes.txt', 1, 'text/plain'))->json()['status']);
        $this->assertSame('error', $this->sendPhoto($this->agent, $customer, null)->json()['status']);
    }

    public function testInvalidEmailIsNotSaved()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        [, $refused] = $this->saveProfile($this->agent, $customer, ['firstName' => 'Robin', 'lastName' => 'Changed', 'emails' => ['not an email']]);

        $this->assertSame('invalidProperties', $refused['type']);
        $this->assertSame(['emails'], $refused['properties']);
        $this->assertSame(['robin@customer.example.org'], $customer->emails()->pluck('email')->all());
        $this->assertSame('Customer', $customer->fresh()->last_name, 'Nothing is saved.');
    }

    /**
     * What a patch may hold, and what it may not.
     */
    public function testRefusedChanges()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $refused = fn ($patch, $user = null) => $this->saveProfile($user ?: $this->agent, $customer, $patch)[1];

        // A channel can't be changed (nor anything not on the form).
        $this->assertSame('invalidProperties', $refused(['channel' => 90])['type']);
        $this->assertSame(['firstName', 'emails'], $refused(['firstName' => '', 'emails' => []])['properties'], 'A name or an email.');
        $this->assertSame(['country'], $refused(['country' => 'XX'])['properties']);
        $this->assertSame(['zip'], $refused(['zip' => str_repeat('1', 13)])['properties']);
        $this->assertSame(['phones'], $refused(['phones' => [['typeId' => 999, 'value' => '555']]])['properties']);
        $this->assertSame(['language'], $refused(['language' => 'xx'])['properties']);
        $this->assertSame('invalidPatch', $refused([])['type']);
        $this->assertSame('forbidden', $refused(['legalHold' => true])['type'], 'Administrators set the legal hold.');
        $this->assertNull($customer->fresh()->channel);

        $result = $this->result('Customer/set', ['create' => ['c' => ['firstName' => 'Kim']], 'destroy' => [(string) $customer->id], 'update' => ['999999' => ['firstName' => 'Kim']]]);
        $this->assertSame('forbidden', $result['notCreated']['c']['type']);
        $this->assertSame('forbidden', $result['notDestroyed'][(string) $customer->id]['type']);
        $this->assertSame('notFound', $result['notUpdated']['999999']['type']);
    }

    public function testWholeProfileSaved()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        [$updated] = $this->saveProfile($this->agent, $customer, [
            'firstName'      => ' Robin ', 'lastName' => 'Buyer', 'company' => 'Acme', 'jobTitle' => 'Purchaser', 'notes' => 'Prefers email.',
            'language'       => 'nl', 'languages' => ['en', 'en'], 'country' => 'NL', 'state' => 'NH', 'city' => 'Amsterdam', 'address' => 'Dam 1', 'zip' => '1012',
            'emails'         => ['robin@customer.example.org', ''],
            'phones'         => [['typeId' => array_key_first(Customer::$phone_types), 'value' => '+31 20 555 0199'], ['typeId' => array_key_first(Customer::$phone_types), 'value' => ' ']],
            'websites'       => ['https://acme.example.org'],
            'socialProfiles' => [['typeId' => array_key_first(Customer::$social_types), 'value' => 'robin']],
        ]);

        $this->assertNull($updated);
        $object = $this->result('Customer/get', ['ids' => [(string) $customer->id]])['list'][0];
        $this->assertSame(['Robin', 'Buyer', 'Acme', 'Purchaser', 'Prefers email.', 'nl', ['en'], 'NL', 'Amsterdam', 'Dam 1', '1012'], [
            $object['firstName'], $object['lastName'], $object['company'], $object['jobTitle'], $object['notes'], $object['language'], $object['languages'],
            $object['country'], $object['city'], $object['address'], $object['zip'],
        ]);
        $this->assertSame([['value' => '+31 20 555 0199', 'type' => null, 'typeId' => array_key_first(Customer::$phone_types)]], $object['phones']);
        $this->assertSame(['https://acme.example.org'], $object['websites']);
        $this->assertSame([array_key_first(Customer::$social_types), 'robin'], [$object['socialProfiles'][0]['typeId'], $object['socialProfiles'][0]['value']]);
    }

    public function testCustomerWithoutEmailCanBeEdited()
    {
        $customer = Customer::createWithoutEmail(['first_name' => 'Phone', 'last_name' => 'Caller']);

        $this->actingAs($this->agent)->get('/customers/'.$customer->id.'/edit')->assertStatus(200)->assertSee('Phone');

        [, $refused] = $this->saveProfile($this->agent, $customer, ['firstName' => 'Phone', 'lastName' => 'Person', 'emails' => []]);
        $this->assertNull($refused);
        $this->assertSame('Person', $customer->fresh()->last_name);
        $this->assertSame(0, $customer->emails()->count());
    }

    public function testAdminSetsAndLiftsLegalHold()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $hold = fn ($user) => $this->result('Customer/get', ['ids' => [(string) $customer->id], 'properties' => ['legalHold']], $user)['list'][0]['legalHold'];

        $this->saveProfile($this->admin, $customer, ['legalHold' => true]);
        $customer->refresh();
        $this->assertNotNull($customer->retention_hold_at);
        $this->assertSame($this->admin->id, (int) $customer->retention_hold_by);
        $this->assertSame($this->admin->getFullName(), $hold($this->admin)['by']);
        $this->assertNull($hold($this->agent), 'Administrators see it.');

        // An agent's save leaves the hold alone.
        $this->saveProfile($this->agent, $customer, ['firstName' => 'Robin']);
        $this->assertNotNull($customer->fresh()->retention_hold_at);

        $this->saveProfile($this->admin, $customer, ['legalHold' => false]);
        $customer->refresh();
        $this->assertNull($customer->retention_hold_at);
        $this->assertNull($customer->retention_hold_by);
    }

    public function testEmailMovedFromAnotherCustomerTakesItsConversations()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $conversation = $this->receiveFrom('sam@customer.example.org', 'Sam\'s question');
        $sam = Customer::find($conversation->customer_id);
        $sam->first_name = 'Sam';
        $sam->last_name = 'Other';
        $sam->save();
        // A phone conversation has no address: it goes along when Sam is left without one.
        $phone = $conversation->replicate();
        $phone->type = \App\Conversation::TYPE_PHONE;
        $phone->customer_email = null;
        $phone->number = $conversation->number + 1;
        $phone->save();

        [$updated] = $this->saveProfile($this->agent, $robin, ['emails' => ['robin@customer.example.org', 'sam@customer.example.org']]);

        $this->assertSame(['emailsMovedFrom' => [['email' => 'sam@customer.example.org', 'customerId' => (string) $sam->id, 'name' => 'Sam Other']]], $updated);
        $this->assertSame($robin->id, Email::where('email', 'sam@customer.example.org')->first()->customer_id);
        $conversation->refresh();
        $this->assertSame($robin->id, $conversation->customer_id);
        $this->assertSame('sam@customer.example.org', $conversation->customer_email);
        $this->assertSame($robin->id, $phone->fresh()->customer_id);
        $line_item = $conversation->threads()->where('type', Thread::TYPE_LINEITEM)->where('action_type', Thread::ACTION_TYPE_CUSTOMER_CHANGED)->first();
        $this->assertNotNull($line_item);
        $this->assertSame($this->agent->id, $line_item->created_by_user_id);
    }

    /**
     * The customer who loses their only email keeps a name: the one given on
     * the form, else the profile's, else the email's local part.
     */
    public function testCustomerLosingTheirOnlyEmailIsNamed()
    {
        $cases = [
            ['form' => 'Robin', 'profile' => 'Robin', 'expected' => 'Robin'],
            ['form' => '', 'profile' => 'Robbie', 'expected' => 'Robbie'],
            ['form' => '', 'profile' => null, 'expected' => 'Sam.other'],
        ];
        foreach ($cases as $i => $case) {
            $address = 'sam.OTHER'.$i.'@customer.example.org';
            $profile = $this->createCustomer('robin'.$i.'@customer.example.org', ['first_name' => $case['profile'], 'last_name' => null]);
            $nameless = $this->createCustomer($address, ['first_name' => null, 'last_name' => null]);

            [, $refused] = $this->saveProfile($this->agent, $profile, [
                'firstName' => $case['form'],
                'emails'    => ['robin'.$i.'@customer.example.org', strtolower($address)],
            ]);

            $this->assertNull($refused, 'Case '.$i);
            $expected = $case['expected'] === 'Sam.other' ? 'Sam.other'.$i : $case['expected'];
            $this->assertSame($expected, $nameless->fresh()->first_name, 'Case '.$i);
        }
    }

    public function testMovingOneEmailLeavesTheOtherCustomersOtherConversations()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $first = $this->receiveFrom('Sam Other <sam@customer.example.org>', 'From the first address');
        $sam = Customer::find($first->customer_id);
        $sam->addEmail('sam@work.example.org');
        $second = $this->receiveFrom('Sam Other <sam@work.example.org>', 'From the second address');
        $this->assertSame($sam->id, $second->customer_id);

        $this->saveProfile($this->agent, $robin, ['emails' => ['robin@customer.example.org', 'sam@customer.example.org']]);

        $this->assertSame($robin->id, $first->fresh()->customer_id);
        $second->refresh();
        $this->assertSame($sam->id, $second->customer_id, 'Sam still has this address.');
        $this->assertSame('sam@work.example.org', $second->customer_email, 'Replies still go to the address it came from.');
    }

    public function testRemovedEmailTakesItsConversationsToANewCustomer()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $robin->addEmail('robin@work.example.org');
        $conversation = $this->receiveFrom('robin@work.example.org', 'From work');
        $this->assertSame($robin->id, $conversation->customer_id);

        [, $refused] = $this->saveProfile($this->agent, $robin, ['emails' => ['robin@customer.example.org']]);

        $this->assertNull($refused);
        $email = Email::where('email', 'robin@work.example.org')->first();
        $this->assertNotSame($robin->id, $email->customer_id);
        $conversation->refresh();
        $this->assertSame($email->customer_id, $conversation->customer_id);
        $this->assertSame(1, $conversation->threads()->where('action_type', Thread::ACTION_TYPE_CUSTOMER_CHANGED)->count());
    }

    // Limited customer visibility (APP_LIMIT_USER_CUSTOMER_VISIBILITY).

    public function testLimitedVisibilityHidesCustomersOfOtherMailboxes()
    {
        config(['app.limit_user_customer_visibility' => true]);
        $robin = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Visible')->customer;
        $elsewhere = $this->createMailbox([], ['name' => 'Elsewhere']);
        $sam = $this->receiveFrom('Sam Other <sam@customer.example.org>', 'Hidden', $elsewhere)->customer;

        $this->actingAs($this->agent)->get('/customers/'.$robin->id.'/edit')->assertStatus(200);
        $this->actingAs($this->agent)->get('/customers/'.$sam->id.'/edit')->assertStatus(403);
        $this->actingAs($this->agent)->get('/customers/'.$sam->id)->assertStatus(403);
        $this->actingAs($this->agent)->get('/customers/'.$sam->id.'/merge')->assertStatus(403);
        $this->assertSame(403, $this->sendPhoto($this->agent, $sam, UploadedFile::fake()->image('me.png'))->status());
        $this->actingAs($this->admin)->get('/customers/'.$sam->id.'/edit')->assertStatus(200);
        $this->assertSame('notFound', $this->saveProfile($this->agent, $sam, ['firstName' => 'Hijacked'])[1]['type']);
        $this->assertSame('notFound', $this->failure('Customer/merge', ['id' => (string) $robin->id, 'otherId' => (string) $sam->id]));

        // An email of a hidden customer can't be pulled into a visible one.
        [, $refused] = $this->saveProfile($this->agent, $robin, ['emails' => ['robin@customer.example.org', 'sam@customer.example.org']]);
        $this->assertSame('forbidden', $refused['type']);
        $this->assertSame('The specified email belongs to a customer from an inaccessible mailbox.', $refused['description']);
        $this->assertSame($sam->id, Email::where('email', 'sam@customer.example.org')->first()->customer_id);

        // Search finds only customers with conversations in the agent's mailboxes.
        $results = $this->actingAs($this->agent)->get('/customers/ajax-search?search_by=all&q=customer.example.org')->json()['results'];
        $this->assertSame(['robin@customer.example.org'], array_column($results, 'id'));
        $results = $this->actingAs($this->admin)->get('/customers/ajax-search?search_by=all&q=customer.example.org')->json()['results'];
        $this->assertCount(2, $results);
        $this->assertSame([(string) $robin->id], $this->result('Customer/query', ['filter' => ['text' => 'customer.example.org']])['ids']);
        $this->assertCount(2, $this->result('Customer/query', ['filter' => ['text' => 'customer.example.org']], $this->admin)['ids']);

        // Creating a customer with a hidden customer's email is refused.
        $response = $this->postAjax($this->agent, '/customers/ajax', ['action' => 'create', 'first_name' => 'Sam', 'email' => 'sam@customer.example.org'])->json();
        $this->assertSame('error', $response['status']);
        $this->assertSame('The specified email belongs to a customer from an inaccessible mailbox.', $response['msg']);

        $response = $this->postAjax($this->agent, '/customers/ajax', ['action' => 'create', 'first_name' => 'Kim', 'email' => 'kim@customer.example.org'])->json();
        $this->assertSame('success', $response['status']);
        $this->assertSame('Kim', Customer::getByEmail('kim@customer.example.org')->first_name);
    }

    public function testAgentSeeingOnlyAssignedConversations()
    {
        $robin_first = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Assigned to me');
        $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Not assigned');
        $robin_first->user_id = $this->agent->id;
        $robin_first->save();
        $this->agent->permissions = [User::PERM_ONLY_ASSIGNED_TICKETS => true];
        $this->agent->save();

        $this->actingAs($this->agent)->get('/customers/'.$robin_first->customer_id)->assertStatus(200);
        $this->assertSame([(string) $robin_first->id], $this->result('Conversation/query', ['filter' => ['customerId' => (string) $robin_first->customer_id]])['ids']);
    }

    // Search.

    public function testSearchOptions()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin', 'last_name' => 'Buyer']);
        $robin->addEmail('robin@work.example.org');
        $robin->setPhones(['+1 (555) 123-4567']);
        $robin->save();
        $phone_only = Customer::createWithoutEmail(['first_name' => 'Robin', 'last_name' => 'Phone']);
        $phone_only->setPhones(['555-999']);
        $phone_only->save();

        $search = function ($query) {
            return $this->actingAs($this->agent)->get('/customers/ajax-search?'.http_build_query($query))->json()['results'];
        };

        // Excluding an address or a customer (e.g. the customer being merged).
        $this->assertSame(['robin@work.example.org'], array_column($search(['search_by' => 'email', 'q' => 'robin', 'exclude_email' => 'robin@customer.example.org']), 'id'));
        $this->assertSame([], $search(['search_by' => 'email', 'q' => 'robin', 'exclude_id' => $robin->id]));

        // Customers without an email only with allow_non_emails.
        $this->assertSame(['Robin Buyer'], array_unique(array_column($search(['search_by' => 'all', 'q' => 'Robin', 'show_fields' => 'name']), 'text')));
        $with_non_emails = $search(['search_by' => 'all', 'q' => 'Phone', 'show_fields' => 'name', 'allow_non_emails' => 1, 'use_id' => 1]);
        $this->assertSame([['id' => $phone_only->id, 'text' => 'Robin Phone']], $with_non_emails);

        // By phone: the matching number is the result.
        $this->assertSame([['id' => '+1 (555) 123-4567', 'text' => '+1 (555) 123-4567 — Robin Buyer']], $search(['search_by' => 'phone', 'q' => '555 123', 'show_fields' => 'phone']));
        $this->assertSame([], $search(['search_by' => 'phone', 'q' => 'abc', 'show_fields' => 'phone']));

        // show_fields=all: name and address.
        $this->assertSame(
            ['Robin Buyer <robin@customer.example.org>', 'Robin Buyer <robin@work.example.org>'],
            array_column($search(['search_by' => 'email', 'q' => 'robin@', 'show_fields' => 'all']), 'text')
        );
    }

    /**
     * Customer/query: every word somewhere (phones and Nostr keys too), in a mailbox, a page at a time.
     */
    public function testCustomerQuery()
    {
        $robin = $this->receiveFrom('Robin Buyer <robin@customer.example.org>', 'Hello')->customer;
        $robin->setPhones(['555 123 4567']);
        $robin->save();
        $sales = $this->createMailbox([$this->agent], ['name' => 'Sales']);
        $sam = $this->receiveFrom('Sam Buyer <sam@customer.example.org>', 'Hello', $sales)->customer;
        $query = fn ($filter, $more = []) => $this->result('Customer/query', ['filter' => $filter] + $more);

        $this->assertSame([(string) $robin->id, (string) $sam->id], $query(['text' => 'buyer'])['ids']);
        $this->assertSame([(string) $robin->id], $query(['text' => '555-123-4567'])['ids']);
        $this->assertSame([(string) $sam->id], $query(['text' => 'buyer', 'mailboxId' => (string) $sales->id])['ids']);
        $this->assertSame([], $query(['text' => 'buyer', 'mailboxId' => (string) $this->createMailbox()->id])['ids'], 'Not one of theirs.');
        $page = $query(['text' => 'buyer'], ['position' => 1, 'limit' => 1, 'calculateTotal' => true]);
        $this->assertSame([[(string) $sam->id], 2], [$page['ids'], $page['total']]);
        $this->assertSame('unsupportedFilter', $this->failure('Customer/query', ['filter' => ['name' => 'Robin']]));
        $this->assertSame('invalidArguments', $this->failure('Customer/query', ['filter' => ['text' => 'x'], 'limit' => -1]));
    }

    // Merge.

    public function testMergeRefusals()
    {
        $robin = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);

        $this->assertSame('invalidArguments', $this->failure('Customer/merge', ['id' => (string) $robin->id, 'otherId' => (string) $robin->id]));
        $this->assertSame('invalidArguments', $this->failure('Customer/merge', ['id' => (string) $robin->id]));
        $this->assertSame('notFound', $this->failure('Customer/merge', ['id' => (string) $robin->id, 'otherId' => '999999']));
        $this->assertNotNull(Customer::find($robin->id));
    }

    // Ajax.

    public function testUnknownAjaxAction()
    {
        $response = $this->postAjax($this->agent, '/customers/ajax', ['action' => 'nonsense'])->json();

        $this->assertSame(['status' => 'error', 'msg' => 'Unknown action'], $response);
    }

    public function testCreateNeedsANameAndValidEmail()
    {
        $response = $this->postAjax($this->agent, '/customers/ajax', ['action' => 'create', 'first_name' => '', 'email' => 'not an email'])->json();

        $this->assertSame('error', $response['status']);
        $this->assertStringContainsString('first name', strtolower($response['msg']));
        $this->assertStringContainsString('email', strtolower($response['msg']));
    }
}
