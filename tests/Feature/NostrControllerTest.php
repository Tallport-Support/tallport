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
 * A mailbox's Nostr channel (MailboxNostr/*): importing and replacing its key, the settings'
 * checks, publishing to relays (offline: a closed port); and a customer's keys (NostrKey/get,
 * query and set).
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

    /**
     * One of MailboxNostr's methods for the mailbox, as the administrator: its answer.
     */
    protected function nostr($method, array $arguments = [], $mailbox = null)
    {
        return $this->result('MailboxNostr/'.$method, ['mailboxId' => (string) ($mailbox ?: $this->mailbox)->id] + $arguments, $this->admin);
    }

    protected function config($mailbox = null)
    {
        return NostrMailbox::forMailbox(($mailbox ?: $this->mailbox)->id, false);
    }

    /**
     * Saves the channel's settings (MailboxNostr/set): null, or why not (its SetError).
     */
    protected function saveSettings(array $patch)
    {
        $id = (string) $this->mailbox->id;
        $result = $this->result('MailboxNostr/set', ['update' => [$id => array_merge(['isEnabled' => true, 'inboxRelays' => [self::UNREACHABLE], 'announceRelays' => [],
            'profileName' => 'Support'], $patch)]], $this->admin);

        return $result['notUpdated'][$id] ?? null;
    }

    // The mailbox's key.

    public function testImportKey()
    {
        $this->assertSame(['error' => 'This is not a valid private key (nsec or hex).'], $this->nostr('importKey', ['nsec' => 'nsec1notakey']));
        $this->assertNull($this->config());

        $private = Keys::generatePrivateKey();
        $answer = $this->nostr('importKey', ['nsec' => Keys::nsec($private)]);
        $cfg = $this->config();
        $this->assertSame([$cfg->getNpub(), null], [$answer['npub'], $answer['error']]);
        $this->assertStringContainsString($cfg->getNpub(), $answer['message']);
        $this->assertSame(Keys::pubkeyFromPrivate($private), $cfg->pubkey);
        $this->assertSame($private, $cfg->getPrivateKey());
        $this->assertSame(['error' => 'This mailbox already has a key. Use "Replace the key" below, which asks for your password.'], $this->nostr('generateKey'));

        // The same key can't serve a second mailbox.
        $other = $this->createMailbox();
        $this->assertSame(['error' => 'This key is already used by a mailbox.'], $this->nostr('importKey', ['nsec' => $private], $other));
        $this->assertNull($this->config($other));
        // Nor is it shown to who may not change the mailbox.
        $this->assertSame('forbidden', $this->failure('MailboxNostr/importKey', ['mailboxId' => (string) $other->id, 'nsec' => $private], $this->agent));
        $this->assertSame([(string) $this->mailbox->id], $this->result('MailboxNostr/get', ['ids' => [(string) $this->mailbox->id]], $this->agent)['notFound']);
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
        $this->assertSame(['error' => 'This key is already used by a mailbox.'], $this->nostr('importKey', ['nsec' => $retired_private], $other));
        $this->assertNull($this->config($other));
    }

    public function testReplaceWithAnImportedKey()
    {
        Bus::fake([NostrTask::class]);

        $this->assertSame(['error' => 'There is no key to replace yet.'], $this->nostr('replaceKey', ['password' => 'correct horse', 'confirm' => 'REPLACE']));

        $this->nostr('generateKey');
        $this->assertNull($this->saveSettings([]));
        $first = $this->config()->pubkey;
        Bus::assertDispatched(NostrTask::class);

        $replace = ['password' => 'correct horse', 'confirm' => 'REPLACE'];
        $this->assertSame(['error' => 'Wrong password. Nothing was changed.'], $this->nostr('replaceKey', ['password' => 'wrong'] + $replace));
        $this->assertSame(['error' => 'Type REPLACE to confirm. Nothing was changed.'], $this->nostr('replaceKey', ['confirm' => 'DELETE'] + $replace));
        $this->assertSame(['error' => 'This is not a valid private key (nsec or hex).'], $this->nostr('replaceKey', $replace + ['nsec' => 'garbage']));
        $this->assertSame(['error' => 'This key is already used by a mailbox.'], $this->nostr('replaceKey', $replace + ['nsec' => $this->config()->getPrivateKey()]));
        $this->assertSame($first, $this->config()->pubkey);

        $new_private = Keys::generatePrivateKey();
        $answer = $this->nostr('replaceKey', $replace + ['nsec' => Keys::nsec($new_private)]);
        $this->assertNull($answer['error']);
        $this->assertStringContainsString('The key was replaced.', $answer['message']);
        $cfg = $this->config();
        $this->assertSame(Keys::pubkeyFromPrivate($new_private), $cfg->pubkey);
        $this->assertSame([$first], $cfg->getRetiredKeys()->pluck('pubkey')->all());
        $this->assertSame([$first], array_column($this->result('MailboxNostr/get', ['ids' => [(string) $this->mailbox->id]], $this->admin)['list'][0]['retiredKeys'], 'pubkey'));
        // Enabled with relays: the new key is announced.
        Bus::assertDispatchedTimes(NostrTask::class, 2);
    }

    public function testRevealAndCheckingRelaysNeedAKey()
    {
        $this->assertSame(['error' => 'Generate a key first.'], $this->nostr('revealKey', ['password' => 'correct horse']));
        $this->assertSame(['relays' => [], 'error' => 'Generate a key first.'], $this->nostr('checkRelays'));

        $this->nostr('generateKey');
        $this->assertSame(['error' => 'Wrong password. Nothing was changed.'], $this->nostr('revealKey', ['password' => 'wrong']));
        $this->assertSame(['nsec' => $this->config()->getNsec(), 'error' => null], $this->nostr('revealKey', ['password' => 'correct horse']));
    }

    public function testDeletingARetiredKey()
    {
        $this->nostr('generateKey');
        $delete = ['password' => 'correct horse', 'confirm' => 'DELETE'];

        $this->assertSame(['error' => 'Retired key not found.'], $this->nostr('deleteRetiredKey', $delete + ['keyId' => '999999']));
        $this->nostr('replaceKey', ['password' => 'correct horse', 'confirm' => 'REPLACE']);
        $key = $this->config()->getRetiredKeys()->first();
        $this->assertSame(['error' => 'Type DELETE to confirm. Nothing was changed.'], $this->nostr('deleteRetiredKey', ['confirm' => ''] + $delete + ['keyId' => (string) $key->id]));
        $answer = $this->nostr('deleteRetiredKey', $delete + ['keyId' => (string) $key->id]);
        $this->assertSame(['message' => 'The retired key '.$key->getShortNpub().' was deleted. Messages sent to it can no longer be read.', 'error' => null], $answer);
        $this->assertCount(0, $this->config()->getRetiredKeys());
    }

    public function testAnnounce()
    {
        $this->assertSame(['error' => 'Generate a key and configure relays first.'], $this->nostr('announce'));

        Bus::fake([NostrTask::class]);
        $this->nostr('generateKey');
        $this->saveSettings([]);

        // No relay can be reached.
        $this->assertSame(['error' => 'No relay accepted the events.'], $this->nostr('announce'));
        $this->assertNotNull($this->config()->last_announced_at);
    }

    // Settings.

    public function testSettingsChecks()
    {
        $refused = $this->saveSettings([]);
        $this->assertSame(['isEnabled' => 'Generate or import a key before enabling the channel.'], $refused['messages']);
        $this->assertNull($this->config());

        $this->nostr('generateKey');
        $refused = $this->saveSettings(['inboxRelays' => ['/no-host'], 'nip05' => 'not an address', 'profileName' => str_repeat('x', 256)]);
        $this->assertEqualsCanonicalizing(['inboxRelays', 'profileName', 'nip05'], $refused['properties']);
        $this->assertSame('At least one inbox relay is required.', $this->saveSettings(['inboxRelays' => []])['messages']['inboxRelays']);
        $this->assertSame(['isEnabled'], $this->result('MailboxNostr/set', ['update' => [(string) $this->mailbox->id => ['isEnabled' => 'maybe']]], $this->admin)['notUpdated'][$this->mailbox->id]['properties']);
        $this->assertSame(['enabled'], $this->result('MailboxNostr/set', ['update' => [(string) $this->mailbox->id => ['enabled' => true]]], $this->admin)['notUpdated'][$this->mailbox->id]['properties']);

        Bus::fake([NostrTask::class]);
        $this->mailbox->setMetaParam('chat_reopen_days', 14, true);
        $this->assertNull($this->saveSettings(['isEnabled' => false, 'inboxRelays' => [' wss://relay.example.org/ '], 'nip05' => ' Support@Example.org ', 'profileAbout' => str_repeat('a', 2000)]));
        $this->assertSame(14, $this->mailbox->fresh()->getMeta('chat_reopen_days'));
        $saved = $this->result('MailboxNostr/get', ['ids' => [(string) $this->mailbox->id]], $this->admin)['list'][0];
        $this->assertSame([false, ['wss://relay.example.org'], 'support@example.org'], [$saved['isEnabled'], $saved['inboxRelays'], $saved['nip05']]);
        // Its auto reply is on the Auto Reply page (App\AutoReply\ChannelMessages).
        $this->assertSame(route('mailboxes.auto_reply', ['id' => $this->mailbox->getSlug()]).'#auto-reply-nostr', last($saved['automaticMessages'])['url']);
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
