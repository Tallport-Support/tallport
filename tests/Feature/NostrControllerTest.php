<?php

namespace Tests\Feature;

use App\Customer;
use App\Jobs\NostrTask;
use App\Nostr\CustomerKey;
use App\Nostr\Keys;
use App\Nostr\MailboxKey;
use App\Nostr\NostrMailbox;
use Illuminate\Support\Facades\Bus;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * NostrController: importing and replacing a mailbox's key, the settings
 * form's checks, publishing to relays (offline: a closed port) and a
 * customer's keys (NostrKey/get, query and set).
 */
class NostrControllerTest extends FeatureTestCase
{
    use CallsJmap;

    const UNREACHABLE = 'ws://127.0.0.1:1';

    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['password' => \Hash::make('correct horse')]);
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function postForm($user, $uri, array $data)
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    protected function settings(array $data, $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->mailbox;

        return $this->postForm($this->admin, '/mailbox/'.$mailbox->id.'/settings/nostr', $data);
    }

    protected function config($mailbox = null)
    {
        return NostrMailbox::forMailbox(($mailbox ?: $this->mailbox)->id, false);
    }

    protected function saveSettings(array $data)
    {
        return $this->settings(array_merge([
            'action' => 'save', 'enabled' => '1', 'inbox_relays' => self::UNREACHABLE, 'announce_relays' => '',
            'profile_name' => 'Support', 'auto_reply_enabled' => '0', 'auto_reply_text' => '',
        ], $data));
    }

    // The mailbox's key.

    public function testImportKey()
    {
        $this->settings(['action' => 'import', 'nsec' => 'nsec1notakey'])
            ->assertSessionHas('flash_error_floating', 'This is not a valid private key (nsec or hex).');
        $this->assertNull($this->config());

        $private = Keys::generatePrivateKey();
        $this->settings(['action' => 'import', 'nsec' => Keys::nsec($private)])
            ->assertRedirect(route('mailboxes.nostr', ['id' => $this->mailbox->id]))
            ->assertSessionHas('flash_success_floating');
        $cfg = $this->config();
        $this->assertSame(Keys::pubkeyFromPrivate($private), $cfg->pubkey);
        $this->assertSame($private, $cfg->getPrivateKey());

        // The same key can't serve a second mailbox.
        $other = $this->createMailbox();
        $this->settings(['action' => 'import', 'nsec' => $private], $other)
            ->assertSessionHas('flash_error_floating', 'This key is already used by a mailbox.');
        $this->assertNull($this->config($other));
    }

    public function testImportedKeyCantBeAnotherMailboxsRetiredKey()
    {
        $retired_private = Keys::generatePrivateKey();
        $retired = new MailboxKey();
        $retired->mailbox_id = $this->mailbox->id;
        $retired->pubkey = Keys::pubkeyFromPrivate($retired_private);
        $retired->private_key = encrypt($retired_private);
        $retired->retired_at = now();
        $retired->save();

        $other = $this->createMailbox();
        $this->settings(['action' => 'import', 'nsec' => $retired_private], $other)
            ->assertSessionHas('flash_error_floating', 'This key is already used by a mailbox.');
        $this->assertNull($this->config($other));
    }

    public function testReplaceWithAnImportedKey()
    {
        Bus::fake([NostrTask::class]);

        $this->settings(['action' => 'replace', 'password' => 'correct horse', 'confirm' => 'REPLACE'])
            ->assertSessionHas('flash_error_floating', 'There is no key to replace yet.');

        $this->settings(['action' => 'generate']);
        $this->saveSettings([]);
        $first = $this->config()->pubkey;
        Bus::assertDispatched(NostrTask::class);

        $replace = ['action' => 'replace', 'password' => 'correct horse', 'confirm' => 'REPLACE', 'replace_mode' => 'import'];
        $this->settings(array_merge($replace, ['nsec' => 'garbage']))
            ->assertSessionHas('flash_error_floating', 'This is not a valid private key (nsec or hex).');
        $this->settings(array_merge($replace, ['nsec' => $this->config()->getPrivateKey()]))
            ->assertSessionHas('flash_error_floating', 'This key is already used by a mailbox.');
        $this->assertSame($first, $this->config()->pubkey);

        $new_private = Keys::generatePrivateKey();
        $this->settings(array_merge($replace, ['nsec' => Keys::nsec($new_private)]))->assertSessionHas('flash_success_floating');
        $cfg = $this->config();
        $this->assertSame(Keys::pubkeyFromPrivate($new_private), $cfg->pubkey);
        $this->assertSame([$first], $cfg->getRetiredKeys()->pluck('pubkey')->all());
        // Enabled with relays: the new key is announced.
        Bus::assertDispatchedTimes(NostrTask::class, 2);
    }

    public function testRevealAndDiagnoseNeedAKey()
    {
        $this->settings(['action' => 'reveal', 'password' => 'correct horse'])
            ->assertRedirect(route('mailboxes.nostr', ['id' => $this->mailbox->id]))
            ->assertSessionMissing('nostr_reveal_nsec');

        $this->settings(['action' => 'diagnose'])
            ->assertSessionHas('flash_error_floating', 'Generate a key first.')
            ->assertSessionMissing('nostr_diagnose');
    }

    public function testDeletingAnUnknownRetiredKey()
    {
        $this->settings(['action' => 'generate']);

        $this->settings(['action' => 'delete_key', 'key_id' => 999999, 'password' => 'correct horse', 'confirm' => 'DELETE'])
            ->assertSessionHas('flash_error_floating', 'Retired key not found.');
    }

    public function testAnnounce()
    {
        $this->settings(['action' => 'announce'])
            ->assertSessionHas('flash_error_floating', 'Generate a key and configure relays first.');

        Bus::fake([NostrTask::class]);
        $this->settings(['action' => 'generate']);
        $this->saveSettings([]);

        // No relay can be reached.
        $this->settings(['action' => 'announce'])
            ->assertRedirect(route('mailboxes.nostr', ['id' => $this->mailbox->id]))
            ->assertSessionHas('flash_error_floating', 'No relay accepted the events.');
        $this->assertNotNull($this->config()->last_announced_at);
    }

    // Settings form.

    public function testSettingsChecks()
    {
        $this->saveSettings([])->assertSessionHasErrors('enabled');
        $this->assertNull($this->config());

        $this->settings(['action' => 'generate']);
        Bus::fake([NostrTask::class]);
        $this->mailbox->setMetaParam('chat_reopen_days', 14, true);
        $this->saveSettings(['enabled' => '0', 'reopen_days' => '7'])->assertSessionHasNoErrors();
        $this->assertSame(14, $this->mailbox->fresh()->getMeta('chat_reopen_days'));
        // Its auto reply is on the Auto Reply page now (App\AutoReply\ChannelMessages).
        $this->actingAs($this->admin)->get(route('mailboxes.nostr', ['id' => $this->mailbox->id]))
            ->assertOk()->assertDontSee('name="reopen_days"', false)->assertDontSee('name="auto_reply_text"', false)
            ->assertSee(route('mailboxes.auto_reply', ['id' => $this->mailbox->getSlug()]).'#auto-reply-nostr', false);
        Bus::assertNotDispatched(NostrTask::class, 'Disabled: nothing is announced.');
    }

    // A customer's keys.

    public function testCustomerKeys()
    {
        $customer = $this->createCustomer('robin@customer.example.org', ['first_name' => 'Robin']);
        $add = fn ($customer, $pubkey, $label = null) => $this->result('NostrKey/set', ['create' => ['k' => ['customerId' => (string) $customer->id, 'pubkey' => $pubkey, 'label' => $label]]]);

        $refused = $add($customer, 'npub1nonsense')['notCreated']['k'];
        $this->assertSame(['invalidProperties', 'This is not a valid public key. Use an npub, nprofile or hex key.'], [$refused['type'], $refused['description']]);
        $this->assertCount(0, CustomerKey::forCustomer($customer->id));

        $pubkey = Keys::pubkeyFromPrivate(Keys::generatePrivateKey());
        $created = $add($customer, $pubkey, 'Phone')['created']['k'];
        $key = CustomerKey::byPubkey($pubkey);
        $this->assertSame($customer->id, $key->customer_id);
        $this->assertSame(['id' => (string) $key->id, 'customerId' => (string) $customer->id, 'pubkey' => $pubkey, 'npub' => Keys::npub($pubkey), 'label' => 'Phone'], array_intersect_key($created, array_flip(['id', 'customerId', 'pubkey', 'npub', 'label'])));
        $this->assertSame([(string) $key->id], $this->result('NostrKey/query', ['filter' => ['customerId' => (string) $customer->id]])['ids']);
        $this->assertSame('Phone', $this->result('NostrKey/get', ['ids' => [(string) $key->id]])['list'][0]['label']);

        $this->result('NostrKey/set', ['update' => [(string) $key->id => ['label' => '  Old phone  ']]]);
        $this->assertSame('Old phone', $key->fresh()->label);
        $this->result('NostrKey/set', ['update' => [(string) $key->id => ['label' => '']]]);
        $this->assertNull($key->fresh()->label);
        $this->assertSame('invalidProperties', $this->result('NostrKey/set', ['update' => [(string) $key->id => ['customerId' => '1']]])['notUpdated'][(string) $key->id]['type']);

        // Another customer's key: not moved, their name instead.
        $sam = $this->createCustomer('sam@customer.example.org', ['first_name' => 'Sam', 'last_name' => 'Other']);
        $refused = $add($sam, Keys::npub($pubkey))['notCreated']['k'];
        $this->assertSame(['alreadyExists', 'This key already belongs to Robin Customer. Merge the two customers if they are the same person.'], [$refused['type'], $refused['description']]);
        $this->assertSame($customer->id, $key->fresh()->customer_id);

        $this->assertSame([(string) $key->id], $this->result('NostrKey/set', ['destroy' => [(string) $key->id]])['destroyed']);
        $this->assertNull(CustomerKey::byPubkey($pubkey));
        $this->assertSame('notFound', $this->result('NostrKey/set', ['destroy' => [(string) $key->id]])['notDestroyed'][(string) $key->id]['type']);
        $this->assertSame('unsupportedFilter', $this->failure('NostrKey/query', ['filter' => []]));
    }

    public function testCustomerKeysFollowLimitedVisibility()
    {
        config(['app.limit_user_customer_visibility' => true]);
        $elsewhere = $this->createMailbox([], ['name' => 'Elsewhere']);
        $this->receiveEmail($elsewhere, $this->makeEmail(['from' => 'sam@customer.example.org', 'to' => $elsewhere->email]));
        $sam = Customer::getByEmail('sam@customer.example.org');
        $this->actingAs($this->agent)->get('/customers/'.$sam->id.'/edit')->assertStatus(403);

        $this->actingAs($this->agent)->get('/customers/'.$sam->id.'/nostr')->assertStatus(403);
        $pubkey = Keys::pubkeyFromPrivate(Keys::generatePrivateKey());
        $result = $this->result('NostrKey/set', ['create' => ['k' => ['customerId' => (string) $sam->id, 'pubkey' => $pubkey]]]);
        $this->assertSame('notFound', $result['notCreated']['k']['type']);
        $this->assertNull(CustomerKey::byPubkey($pubkey));

        // Theirs, linked by someone who sees them: not shown, labeled or removed here.
        $key = CustomerKey::link($sam, $pubkey, CustomerKey::SOURCE_MANUAL, 'Phone');
        $this->assertSame([(string) $key->id], $this->result('NostrKey/get', ['ids' => [(string) $key->id]])['notFound']);
        $this->assertSame([], $this->result('NostrKey/query', ['filter' => ['customerId' => (string) $sam->id]])['ids']);
        $this->assertSame('notFound', $this->result('NostrKey/set', ['update' => [(string) $key->id => ['label' => 'Hijacked']]])['notUpdated'][(string) $key->id]['type']);
        $this->assertSame('notFound', $this->result('NostrKey/set', ['destroy' => [(string) $key->id]])['notDestroyed'][(string) $key->id]['type']);
        $this->assertSame('Phone', $key->fresh()->label);
    }
}
