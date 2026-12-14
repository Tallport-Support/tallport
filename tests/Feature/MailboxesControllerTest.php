<?php

namespace Tests\Feature;

use App\Mailbox;
use App\MailboxAutoReply;
use App\User;
use Tests\FeatureTestCase;

/**
 * MailboxesController beyond MailboxesTest: who sees which mailboxes, the edges of the
 * settings, permissions and connection forms, the connection tests (against a local
 * IMAP server), and connecting a mailbox with oAuth.
 */
class MailboxesControllerTest extends FeatureTestCase
{
    protected $admin;

    /**
     * Local IMAP servers started by a test, stopped in tearDown().
     */
    protected $servers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin(['password' => \Hash::make('admin-password')]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->servers as $server) {
                proc_terminate($server);
                proc_close($server);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * One of MailboxEmail's methods (a test, the server's folders) as the user.
     */
    protected function emailCall($user, $method, array $arguments)
    {
        return $this->mailboxApi($user, 'MailboxEmail/'.$method, $arguments);
    }

    /**
     * A local IMAP server that takes several connections (the connection test opens the
     * port first, then logs in), with INBOX and its subfolder INBOX/Archive; or one that
     * refuses every login. Returns its port.
     */
    protected function startImapServer($refuse_login = false)
    {
        $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo explode(':', stream_socket_get_name($server, false))[1]."\n";
while ($client = @stream_socket_accept($server, 20)) {
    fwrite($client, "* OK [CAPABILITY IMAP4rev1] Test IMAP ready\r\n");
    while (($line = fgets($client)) !== false) {
        $parts = explode(' ', trim($line));
        $tag = $parts[0];
        $command = strtoupper($parts[1] ?? '');
        if ($command == 'UID') {
            $command .= ' '.strtoupper($parts[2] ?? '');
        }
        if ($command == 'LOGIN' && getenv('IMAP_REFUSE_LOGIN')) {
            fwrite($client, "$tag NO [AUTHENTICATIONFAILED] Invalid credentials\r\n");
            continue;
        }
        if ($command == 'LOGOUT') {
            fwrite($client, "* BYE Logging out\r\n$tag OK LOGOUT completed\r\n");
            break;
        }
        $responses = [
            'CAPABILITY' => "* CAPABILITY IMAP4rev1\r\n",
            'LIST'       => str_contains($line, 'INBOX/')
                ? "* LIST (\\HasNoChildren) \"/\" \"INBOX/Archive\"\r\n"
                : "* LIST (\\HasChildren) \"/\" \"INBOX\"\r\n",
            'SELECT'     => "* 0 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] UIDs valid\r\n* OK [UIDNEXT 1] Next UID\r\n",
            'EXAMINE'    => "* 0 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] UIDs valid\r\n* OK [UIDNEXT 1] Next UID\r\n",
            'SEARCH'     => "* SEARCH\r\n",
            'UID SEARCH' => "* SEARCH\r\n",
        ];
        fwrite($client, ($responses[$command] ?? '')."$tag OK $command completed\r\n");
    }
    fclose($client);
}
PHP;
        $server = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $refuse_login ? ['IMAP_REFUSE_LOGIN' => '1'] : null);
        $this->servers[] = $server;

        return (int) fgets($pipes[1]);
    }

    protected function imapMailbox($port, array $attributes = [])
    {
        config(['app.remote_host_white_list' => '127.0.0.1']);
        $mailbox = $this->createMailbox([], ['name' => 'Fetched']);
        $mailbox->fill(array_merge([
            'in_protocol'   => Mailbox::IN_PROTOCOL_IMAP,
            'in_server'     => '127.0.0.1',
            'in_port'       => $port,
            'in_username'   => 'support',
            'in_password'   => 'imap-secret',
            'in_encryption' => Mailbox::IN_ENCRYPTION_NONE,
        ], $attributes))->save();

        return $mailbox;
    }

    // Lists and pages.

    /**
     * Settings › Mailboxes is admins': a row per mailbox leading to its settings, in the mailbox, with
     * a menu (its settings, the mailbox, Delete Mailbox with the password), and New Mailbox. Others
     * reach a mailbox's settings from its menu in the sidebar.
     */
    public function testTheMailboxesList()
    {
        $agent = $this->createUser();
        $managed = $this->createMailbox([$agent], ['name' => 'Managed Box']);
        $managed->users()->updateExistingPivot($agent->id, ['access' => json_encode([Mailbox::ACCESS_PERM_EDIT])]);
        $worked = $this->createMailbox([], ['name' => 'Worked Box']);
        $worked->state = Mailbox::STATE_ARCHIVED;
        $worked->save();

        $this->actingAs($agent)->get(route('mailboxes'))->assertForbidden();
        $this->actingAs($agent)->get(route('own.profile'))->assertOk()->assertDontSee('href="'.route('mailboxes').'"', false);

        // Drawn in the browser (js/app/mailboxsettings.js).
        $response = $this->actingAs($this->admin)->get(route('mailboxes'))->assertOk()->assertSee('<title>Manage Mailboxes', false)->assertSee('data-app-routes', false);
        // No Danger Zone (the words, among the settings pages' labels, aside).
        $this->assertStringNotContainsString('Danger Zone', preg_replace('#<script type="application/json".*?</script>#s', '', $response->getContent()));
        $data = $this->mailboxesPage($response, 'app-mailboxes-data');
        $mailboxes = collect($data['mailboxes']['list'])->keyBy('name');
        $this->assertSame(['managed-box', $managed->email, false], [$mailboxes['Managed Box']['slug'], $mailboxes['Managed Box']['email'], $mailboxes['Managed Box']['isArchived']]);
        $this->assertTrue($mailboxes['Worked Box']['isArchived']);
        $urls = \App\Misc\BrowserApp::config($this->admin)['urls'];
        $this->assertSame(route('mailboxes.update', ['id' => 'managed-box']), str_replace(':id', 'managed-box', $urls['mailbox_settings']));
        $this->assertSame(route('mailboxes.view', ['id' => 'managed-box']), str_replace(':id', 'managed-box', $urls['mailbox']));
        $this->assertSame('A mailbox’s address, signature, connection and people are in its own settings, in the mailbox.', $this->words('mailboxes')['list_footer']);
        $this->assertSame('Delete the :mailbox_name mailbox?', $this->words('mailboxes')['delete_title']);
        // Deleting asks for the password.
        $this->assertTrue(\App\Misc\BrowserApp::config($this->admin)['has_own_password']);

        // The older New Mailbox address: the list with the dialog open (?new, js/app/mailboxsettings.js).
        $this->actingAs($this->admin)->get(route('mailboxes.create'))->assertRedirect(route('mailboxes', ['new' => 1]));
        $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes', ['new' => 1])), 'app-mailboxes-data');
    }

    /**
     * Someone with no access to a mailbox's settings pages is refused, rather than sent
     * somewhere; someone who manages only its auto reply is sent there.
     */
    public function testSettingsPageForSomeoneWhoMayNotEditIt()
    {
        $outsider = $this->createUser();
        $replier = $this->createUser();
        $mailbox = $this->createMailbox([$replier]);
        $mailbox->users()->updateExistingPivot($replier->id, ['access' => json_encode([Mailbox::ACCESS_PERM_AUTO_REPLIES])]);

        $this->actingAs($outsider)->get(route('mailboxes.update', ['id' => $mailbox->id]))->assertStatus(403);
        $this->actingAs($replier)->get(route('mailboxes.update', ['id' => $mailbox->id]))
            ->assertRedirect(route('mailboxes.auto_reply', ['id' => $mailbox->id]));
    }

    /**
     * Email's form refuses a user's email address; General saves the Chat option (a reply to a
     * closed chat starts a new conversation).
     */
    public function testSettingsRefuseAUsersEmailAndSaveTheChatOption()
    {
        $user = $this->createUser();
        $mailbox = $this->createMailbox([], ['name' => 'Support']);

        $this->assertSame(['email'], $this->changeEmail($this->admin, $mailbox, ['email' => $user->email])['properties']);
        $this->assertSame($mailbox->email, $mailbox->fresh()->email);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['chatStartNew' => true]));
        $this->assertTrue($mailbox->fresh()->meta['chat_start_new'] ?? null);
        $this->assertSame(['chatStartNew'], $this->changeMailbox($this->admin, $mailbox, ['chatStartNew' => 'yes'])['properties']);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['chatStartNew' => false]));
        $this->assertArrayNotHasKey('chat_start_new', (array) $mailbox->fresh()->meta);
    }

    /**
     * Undo Send: 15 seconds until changed on General, one of its choices (Off sends at once).
     */
    public function testUndoSendIsTheMailboxsChoice()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);
        $this->assertSame(\App\Conversation::UNDO_TIMOUT, $mailbox->undoSeconds());
        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $mailbox->id])));
        $this->assertSame(15, $data['settings']['undoSeconds']);
        $this->assertSame(Mailbox::UNDO_CHOICES, $data['settingsChoices']['undoSeconds']);
        $this->assertSame('Undo Send', $this->words('mailboxes')['undo_send']);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['undoSeconds' => 5]));
        $this->assertSame(5, $mailbox->fresh()->undoSeconds());
        $this->assertSame(['undoSeconds'], $this->changeMailbox($this->admin, $mailbox, ['undoSeconds' => 7])['properties']);
        $this->assertSame(5, $mailbox->fresh()->undoSeconds());
        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['accent' => 'red']));
        $this->assertSame(5, $mailbox->fresh()->undoSeconds());
        $this->assertNull($this->changeMailbox($this->admin, $mailbox, ['undoSeconds' => 0]));
        $this->assertSame(0, $mailbox->fresh()->undoSeconds());
    }

    /**
     * A mailbox's image: uploaded (jmap.upload) and saved with the settings as a square JPEG,
     * replaced (the old file goes), refused when it isn't an image, removed, and gone with the
     * mailbox. Every channel shows it: Nostr's public profile is announced again when it changes.
     */
    public function testTheMailboxsImage()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Support']);
        $upload = fn ($contents, $type) => $this->actingAs($this->admin)->call('POST', route('jmap.upload', ['accountId' => \App\Jmap\Session::ACCOUNT_ID]), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $contents)
            ->assertCreated()->json('blobId');
        $image = function ($name, $width, $height) {
            // Kept while it's read: its temporary file goes with it.
            $file = \Illuminate\Http\UploadedFile::fake()->image($name, $width, $height);

            return file_get_contents($file->getRealPath());
        };
        $save = fn ($blob) => $this->changeMailbox($this->admin, $mailbox, ['photoBlobId' => $blob]);
        $nostr = \App\Nostr\NostrMailbox::forMailbox($mailbox->id);
        $nostr->enabled = true;
        $nostr->pubkey = str_repeat('a', 64);
        $nostr->save();
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\NostrTask::class]);

        $blob = $upload($image('logo.png', 600, 400), 'image/png');
        $this->assertNull($save($blob));
        $this->assertNull(\App\Jmap\Blobs::get($this->admin, $blob), 'The upload is used up.');
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\NostrTask::class, fn ($job) => $job->task === 'announce' && $job->params === [$nostr->id]);
        $first = $mailbox->fresh()->photo_url;
        \Storage::disk('local')->assertExists(Mailbox::PHOTO_DIRECTORY.'/'.$first);
        $this->assertSame([Mailbox::PHOTO_SIZE, Mailbox::PHOTO_SIZE, IMAGETYPE_JPEG], array_slice(getimagesize(\Storage::disk('local')->path(Mailbox::PHOTO_DIRECTORY.'/'.$first)), 0, 3));
        $this->assertSame($mailbox->fresh()->getPhotoUrl(), $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $mailbox->id])))['settings']['photoUrl']);

        $this->assertNull($save($upload($image('logo.jpg', 300, 300), 'image/jpeg')));
        $second = $mailbox->fresh()->photo_url;
        $this->assertNotSame($first, $second);
        \Storage::disk('local')->assertMissing(Mailbox::PHOTO_DIRECTORY.'/'.$first);

        $this->assertSame(['photoBlobId'], $save($upload('not an image', 'text/plain'))['properties']);
        $this->assertSame(['photoBlobId'], $save($upload('GIF89a', 'image/gif'))['properties']);
        $this->assertSame(['photoBlobId'], $save('unknown')['properties']);
        $this->assertSame($second, $mailbox->fresh()->photo_url);

        $this->assertNull($save(null));
        $this->assertNull($mailbox->fresh()->photo_url);
        \Storage::disk('local')->assertMissing(Mailbox::PHOTO_DIRECTORY.'/'.$second);

        $this->assertNull($save($upload($image('logo.gif', 100, 100), 'image/gif')));
        $third = $mailbox->fresh()->photo_url;
        $mailbox->fresh()->deleteMailbox();
        \Storage::disk('local')->assertMissing(Mailbox::PHOTO_DIRECTORY.'/'.$third);
    }

    public function testOnlyAdminsSaveAMailboxsAiSettings()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $mailbox->users()->updateExistingPivot($agent->id, ['access' => json_encode([Mailbox::ACCESS_PERM_EDIT])]);

        $this->assertSame('notFound', $this->changeAi($agent, $mailbox, ['glossary' => 'Hijacked'])['type']);
        $this->assertEmpty(\Option::get('aiassistant.translation_glossary'));
    }

    /**
     * Saving the people who may use a mailbox keeps the admins' own settings for it
     * (muted), only setting whether it's hidden for them.
     */
    public function testPermissionsKeepAdminsOwnSettings()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$this->admin, $agent]);
        $mailbox->users()->updateExistingPivot($this->admin->id, ['mute' => 1]);

        $this->assertNull($this->changeMailbox($this->admin, $mailbox, [
            'access' => [(string) $agent->id],
            'people' => [['id' => (string) $this->admin->id, 'hideFromAssign' => true, 'permissions' => []]],
        ]));

        $row = \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $this->admin->id])->first();
        $this->assertEquals(1, $row->mute);
        $this->assertEquals(1, $row->hide);
        $this->assertTrue($mailbox->userHasAccess($agent->id));
    }

    // Connection settings.

    /**
     * Sending by SMTP needs a server, port and encryption; a saved masked password keeps
     * the real one, and the test address is remembered.
     */
    public function testOutgoingSmtpSettings()
    {
        config(['app.remote_host_white_list' => '127.0.0.1']);
        $mailbox = $this->createMailbox();

        $this->assertSame(['smtpPort'], $this->changeEmail($this->admin, $mailbox, ['sendingMethod' => 'smtp', 'smtpPort' => 'abc'])['properties']);
        $this->assertSame(['smtpServer', 'smtpPort'], $this->changeEmail($this->admin, $mailbox, ['sendingMethod' => 'smtp'])['properties']);
        $this->assertEquals(Mailbox::OUT_METHOD_PHP_MAIL, $mailbox->fresh()->out_method);

        $smtp = ['sendingMethod' => 'smtp', 'smtpServer' => '127.0.0.1', 'smtpPort' => 587, 'smtpUsername' => 'support', 'smtpEncryption' => 'none'];
        $this->assertNull($this->changeEmail($this->admin, $mailbox, $smtp + ['smtpPassword' => 'smtp-secret']));
        $mailbox->refresh();
        $this->assertSame('127.0.0.1', $mailbox->out_server);
        $this->assertEquals(587, $mailbox->out_port);
        $this->assertSame('smtp-secret', $mailbox->out_password);
        $this->assertEquals(Mailbox::OUT_ENCRYPTION_NONE, $mailbox->out_encryption);

        $this->assertNull($this->changeEmail($this->admin, $mailbox, $smtp + ['smtpPassword' => '*****']));
        $this->assertSame('smtp-secret', $mailbox->fresh()->out_password);
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection', ['id' => $mailbox->id])))['email'];
        $this->assertSame(['smtp', '127.0.0.1', 587, 'support', '***********', 'none'], [
            $email['sendingMethod'], $email['smtpServer'], $email['smtpPort'], $email['smtpUsername'], $email['smtpPassword'], $email['smtpEncryption'],
        ]);
    }

    /**
     * A mailbox that sends by SMTP without a server says that it can't send yet (its pages say it,
     * with a way to set it up); its Sending tab needs attention. Sending is TLS until first saved.
     */
    public function testMailboxThatCantSendSaysSo()
    {
        $mailbox = $this->createMailbox([], ['out_method' => Mailbox::OUT_METHOD_SMTP]);

        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.email', ['id' => $mailbox->id]))->assertOk());
        $this->assertFalse($data['email']['canSend']);
        $this->assertTrue($data['email']['tabs'][1]['needsAttention']);
        $this->assertSame(route('mailboxes.connection', ['id' => $mailbox->getSlug()]), $data['email']['tabs'][1]['url']);
        $this->assertSame('Set Up Sending', $this->words('mailboxes')['set_up_sending']);
        $email = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection', ['id' => $mailbox->id])))['email'];
        $this->assertSame('tls', $email['smtpEncryption']);
    }

    /**
     * Viewing a mailbox's settings changes nothing: an admin isn't attached to the
     * mailbox, which would keep their access if they stopped being an admin (M7).
     */
    public function testViewingSettingsDoesNotAttachAnAdmin()
    {
        $mailbox = $this->createMailbox();

        $this->actingAs($this->admin)->get(route('mailboxes.update', ['id' => $mailbox->id]))->assertOk();

        $this->assertFalse(\DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $this->admin->id])->exists());
    }

    /**
     * The IMAP folders to fetch are saved in the order given.
     */
    public function testIncomingSettingsSaveTheFoldersToFetch()
    {
        config(['app.remote_host_white_list' => '127.0.0.1']);
        $mailbox = $this->createMailbox();

        $this->assertNull($this->changeEmail($this->admin, $mailbox, [
            'fetchingProtocol' => 'imap', 'fetchingServer' => '127.0.0.1', 'fetchingPort' => 143, 'fetchingUsername' => 'support',
            'fetchingPassword' => 'imap-secret', 'fetchingEncryption' => 'none', 'imapFolders' => ['INBOX', ' Support/Billing ', ''],
        ]));
        $this->assertSame(['INBOX', 'Support/Billing'], $mailbox->fresh()->getInImapFolders());
        $this->assertSame(['imapFolders'], $this->changeEmail($this->admin, $mailbox, ['imapFolders' => [['nested']]])['properties']);
        $this->assertSame(['imapFolders'], $this->changeEmail($this->admin, $mailbox, ['imapFolders' => 'INBOX'])['properties']);
    }

    // Team chat.

    public function testTeamChatWithoutAMailboxIsRefused()
    {
        $this->actingAs($this->createUser())->get(route('team_chat'))->assertStatus(403);
    }

    // Auto reply.

    /**
     * Versions in languages Tallport doesn't know are ignored.
     */
    public function testAutoReplyIgnoresUnknownLanguages()
    {
        $mailbox = $this->createMailbox();

        $this->assertNull($this->changeAutomaticMessages($this->admin, $mailbox, ['autoReply' => ['isEnabled' => true, 'texts' => [
            'default' => ['subject' => 'We got it', 'message' => '<p>Thanks!</p>'],
            'tlh'     => ['subject' => 'Qapla', 'message' => 'Qapla'],
            'de'      => ['subject' => 'Danke', 'message' => '<p>Danke!</p>'],
        ]]]));

        $this->assertSame(['de'], MailboxAutoReply::where('mailbox_id', $mailbox->id)->pluck('language')->all());
    }

    // Sending and fetching tests.

    public function testSendTestRefusals()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);

        $this->assertSame(['error' => 'invalidArguments'], $this->emailCall($this->admin, 'testSending', ['mailboxId' => '0', 'to' => 'me@example.org']));
        $this->assertSame(['error' => 'forbidden'], $this->emailCall($agent, 'testSending', ['mailboxId' => (string) $mailbox->id, 'to' => 'me@example.org']));
        $nobody = $this->emailCall($this->admin, 'testSending', ['mailboxId' => (string) $mailbox->id]);
        $this->assertSame([false, 'Please specify recipient of the test email'], [$nobody['sent'], $nobody['message']]);
        $this->assertCount(0, $this->sentEmailsTo('me@example.org'));
    }

    /**
     * Before sending by SMTP the port is checked: an internal server is refused, a closed
     * port named. Nothing is sent; the address is remembered.
     */
    public function testSendTestChecksTheSmtpPort()
    {
        $mailbox = $this->createMailbox([], ['out_method' => Mailbox::OUT_METHOD_SMTP]);
        $mailbox->fill(['out_server' => '127.0.0.1', 'out_port' => 1])->save();

        $test = ['mailboxId' => (string) $mailbox->id, 'to' => 'me@example.org'];
        $internal = $this->emailCall($this->admin, 'testSending', $test);
        $this->assertFalse($internal['sent']);
        $this->assertNotEmpty($internal['message']);
        $this->assertStringNotContainsString('is not available', $internal['message']);

        config(['app.remote_host_white_list' => '127.0.0.1']);
        $closed = $this->emailCall($this->admin, 'testSending', $test);
        $this->assertFalse($closed['sent']);
        $this->assertStringStartsWith('127.0.0.1 is not available on 1 port.', $closed['message']);

        $this->assertCount(0, $this->sentEmailsTo('me@example.org'));
        $this->assertSame('me@example.org', \Option::get('send_test_to'));
    }

    /**
     * Test Connection logs in to the IMAP server and opens INBOX.
     */
    public function testFetchTestAgainstAServer()
    {
        $mailbox = $this->imapMailbox($this->startImapServer());

        $response = $this->emailCall($this->admin, 'testFetching', ['mailboxId' => (string) $mailbox->id]);

        $this->assertTrue($response['connected'], json_encode($response));
        $this->assertSame('', $response['message']);
    }

    /**
     * A server that refuses the login: its answer is shown.
     */
    public function testFetchTestShowsTheServersError()
    {
        $mailbox = $this->imapMailbox($this->startImapServer(true));

        $response = $this->emailCall($this->admin, 'testFetching', ['mailboxId' => (string) $mailbox->id]);

        $this->assertFalse($response['connected']);
        $this->assertStringContainsString('Invalid credentials', $response['message'].$response['log']);
        $this->assertNotSame('Error occurred connecting to the server', $response['message']);
    }

    public function testFetchTestRefusesAnInternalServer()
    {
        $mailbox = $this->createMailbox();
        $mailbox->fill(['in_protocol' => Mailbox::IN_PROTOCOL_IMAP, 'in_server' => '10.0.0.1', 'in_port' => 993, 'in_username' => 'u', 'in_password' => 'p'])->save();

        $response = $this->emailCall($this->admin, 'testFetching', ['mailboxId' => (string) $mailbox->id]);

        $this->assertFalse($response['connected']);
        $this->assertNotEmpty($response['message']);
        $this->assertStringNotContainsString('is not available', $response['message']);
        $this->assertSame(['error' => 'invalidArguments'], $this->emailCall($this->admin, 'testFetching', ['mailboxId' => '0']));
    }

    /**
     * A module may test the connection itself (mailbox.fetch_test, e.g. for another
     * protocol): its answer is returned and the server isn't contacted.
     */
    public function testFetchTestByAModule()
    {
        $mailbox = $this->createMailbox();
        $mailbox->fill(['in_server' => '10.0.0.1', 'in_port' => 1])->save();

        \Eventy::addFilter('mailbox.fetch_test', function ($response, $mailbox) {
            return array_merge($response, ['tested' => true, 'status' => 'success', 'msg_success' => 'Tested by the module']);
        }, 20, 2);
        $tested = $this->emailCall($this->admin, 'testFetching', ['mailboxId' => (string) $mailbox->id]);
        \Eventy::removeAllFilters('mailbox.fetch_test');

        $this->assertTrue($tested['connected']);
        $this->assertSame('Tested by the module', $tested['message']);

        // A module that tested without saying how it went: an error, never a silent success.
        \Eventy::addFilter('mailbox.fetch_test', function ($response) {
            return array_merge($response, ['tested' => true]);
        }, 20, 1);
        $silent = $this->emailCall($this->admin, 'testFetching', ['mailboxId' => (string) $mailbox->id]);
        \Eventy::removeAllFilters('mailbox.fetch_test');

        $this->assertFalse($silent['connected']);
        $this->assertSame('Error occurred connecting to the server', $silent['message']);
    }

    /**
     * Get IMAP Folders lists the server's folders, subfolders by their full path.
     */
    public function testImapFoldersFromAServer()
    {
        $agent = $this->createUser();
        $mailbox = $this->imapMailbox($this->startImapServer());
        $mailbox->users()->sync([$agent->id]);

        $response = $this->emailCall($this->admin, 'imapFolders', ['mailboxId' => (string) $mailbox->id]);

        $this->assertTrue($response['connected'], json_encode($response));
        $this->assertSame(['INBOX', 'INBOX/Archive'], $response['folders']);

        $this->assertSame(['error' => 'invalidArguments'], $this->emailCall($this->admin, 'imapFolders', ['mailboxId' => '0']));
        $this->assertSame(['error' => 'forbidden'], $this->emailCall($agent, 'imapFolders', ['mailboxId' => (string) $mailbox->id]));
    }

    // Muting and deleting.

    public function testMuteAndDeleteEdges()
    {
        $outsider = $this->createUser();
        $mailbox = $this->createMailbox();

        $mute = fn ($user, $id, $patch = ['isMuted' => true]) => $this->mailboxApi($user, 'Mailbox/set', ['update' => [(string) $id => $patch]]);
        $this->assertSame('notFound', $mute($outsider, 999999)['notUpdated']['999999']['type']);
        $this->assertSame('notFound', $mute($outsider, $mailbox->id)['notUpdated'][(string) $mailbox->id]['type']);
        // Only muting: its settings are changed with MailboxSettings/set.
        $this->assertSame('forbidden', $mute($this->admin, $mailbox->id, ['name' => 'Renamed'])['notUpdated'][(string) $mailbox->id]['type']);
        $this->assertSame('forbidden', $mute($this->admin, $mailbox->id, ['isMuted' => 1])['notUpdated'][(string) $mailbox->id]['type']);
        $this->assertSame(['error' => 'invalidArguments'], $this->mailboxApi($this->admin, 'Mailbox/set', ['update' => [['isMuted' => true]]]));

        // An admin not yet connected to the mailbox is connected, muted.
        $this->assertSame([(string) $mailbox->id => null], $mute($this->admin, $mailbox->id)['updated']);
        $this->assertEquals(1, \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $this->admin->id])->value('mute'));
        $mute($this->admin, $mailbox->id, ['isMuted' => false]);
        $this->assertEquals(0, \DB::table('mailbox_user')->where(['mailbox_id' => $mailbox->id, 'user_id' => $this->admin->id])->value('mute'));

        $this->assertSame('notFound', $this->mailboxApi($this->admin, 'Mailbox/set', ['destroy' => ['0'], 'password' => 'admin-password'])['notDestroyed']['0']['type']);
    }

    // oAuth.

    protected function oauthMailbox()
    {
        $mailbox = $this->createMailbox();
        $mailbox->fill([
            'in_protocol'  => Mailbox::IN_PROTOCOL_IMAP,
            'in_server'    => 'outlook.office365.com',
            'in_port'      => 993,
            'in_username'  => 'support@example.org:in-client-id',
            'in_password'  => 'in-client-secret',
            'out_username' => 'out-client-id',
            'out_password' => 'out-client-secret',
        ])->save();

        return $mailbox;
    }

    /**
     * Connecting starts at the provider's sign-in page with the mailbox's Client ID (its
     * username after a colon) and a state kept in the session.
     */
    public function testOauthStartsAtTheProvider()
    {
        $mailbox = $this->oauthMailbox();

        $response = $this->actingAs($this->admin)->get(route('mailboxes.oauth', ['id' => $mailbox->id, 'in_out' => 'in', 'provider' => \MailHelper::OAUTH_PROVIDER_MICROSOFT]));

        $location = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('in-client-id', $query['client_id']);
        $this->assertSame(route('mailboxes.oauth_callback'), $query['redirect_uri']);
        $state = ['provider' => 'ms', 'mailbox_id' => (string) $mailbox->id, 'in_out' => 'in', 'state' => crc32('in-client-id'.'in-client-secret')];
        $this->assertSame($state, json_decode($query['state'], true));
        $this->assertSame($state, session('mailbox_oauth_ms_'.$mailbox->id));

        // Sending: the outgoing Client ID, at Google.
        $location = $this->actingAs($this->admin)->get(route('mailboxes.oauth', ['id' => $mailbox->id, 'in_out' => 'out', 'provider' => \MailHelper::OAUTH_PROVIDER_GOOGLE]))
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        $this->assertStringContainsString('client_id=out-client-id', $location);
    }

    /**
     * A provider Tallport doesn't know: said so, rather than an error page.
     */
    public function testOauthWithAnUnknownProvider()
    {
        $mailbox = $this->oauthMailbox();

        $this->actingAs($this->admin)->get(route('mailboxes.oauth', ['id' => $mailbox->id, 'in_out' => 'in', 'provider' => 'unknown-provider']))
            ->assertOk()->assertSee('Could not generate authorization URL');
        $this->assertNull(session('mailbox_oauth_unknown-provider_'.$mailbox->id));
    }

    public function testOauthNeedsAClientIdAndSecret()
    {
        $mailbox = $this->createMailbox();
        $url = route('mailboxes.oauth', ['id' => $mailbox->id, 'in_out' => 'in', 'provider' => 'ms']);

        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Enter oAuth Client ID as Username and save mailbox settings');
        $mailbox->fill(['in_username' => 'client-id'])->save();
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Enter oAuth Client Secret as Password and save mailbox settings');

        $this->actingAs($this->admin)->get(route('mailboxes.oauth_callback'))->assertOk()->assertSee('Invalid oAuth Provider');
        $this->actingAs($this->admin)->get(route('mailboxes.oauth_callback', ['error' => 'invalid_request', 'error_description' => '<b>Bad request</b>']))
            ->assertOk()->assertSee('&lt;b&gt;Bad request&lt;/b&gt;', false);

        $agent = $this->createUser();
        $mailbox->users()->sync([$agent->id]);
        $this->actingAs($agent)->get($url)->assertStatus(403);
    }

    /**
     * The provider's answer must carry the state the session kept, or it's refused (CSRF);
     * with it, the code is exchanged and the user returns to the connection settings.
     * (Exchanging the code with Microsoft or Google itself goes over the network: not tested.)
     */
    public function testOauthCallbackChecksTheState()
    {
        $mailbox = $this->oauthMailbox();
        $state = ['provider' => 'unknown-provider', 'mailbox_id' => $mailbox->id, 'in_out' => 'in', 'state' => 12345];
        $session_key = 'mailbox_oauth_unknown-provider_'.$mailbox->id;

        $this->actingAs($this->admin)->withSession([$session_key => $state])
            ->get(route('mailboxes.oauth_callback', ['code' => 'auth-code', 'state' => json_encode(['state' => 99999] + $state)]))
            ->assertOk()->assertSee('Invalid oAuth state');
        $this->assertNull(session($session_key));

        $this->actingAs($this->admin)->withSession([$session_key => $state])
            ->get(route('mailboxes.oauth_callback', ['code' => 'auth-code', 'state' => json_encode($state)]))
            ->assertRedirect(route('mailboxes.connection.incoming', ['id' => $mailbox->id]));
        $this->assertFalse($mailbox->fresh()->oauthEnabled());

        // Sending: back to the outgoing settings.
        $state['in_out'] = 'out';
        $this->actingAs($this->admin)->withSession([$session_key => $state])
            ->get(route('mailboxes.oauth_callback', ['code' => 'auth-code', 'state' => json_encode($state)]))
            ->assertRedirect(route('mailboxes.connection', ['id' => $mailbox->id]));
    }

    /**
     * Before connecting, each tab offers the providers' sign-in (its Client ID and secret as
     * username and password); connected, the provider and Disconnect, which forgets the tokens and
     * signs out at Microsoft (Google needs nothing).
     */
    public function testOauthConnectAndDisconnect()
    {
        $mailbox = $this->oauthMailbox();
        $email = fn () => $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.connection.incoming', ['id' => $mailbox->id])))['email'];
        $this->assertSame([
            'provider'    => null,
            'connectUrls' => [
                'microsoft' => route('mailboxes.oauth', ['id' => $mailbox->id, 'provider' => 'ms', 'in_out' => 'in']),
                'google'    => route('mailboxes.oauth', ['id' => $mailbox->id, 'provider' => 'gw', 'in_out' => 'in']),
            ],
        ], $email()['fetchingOauth']);

        $mailbox->setMetaParam('oauth', ['provider' => 'ms', 'a_token' => 'access', 'r_token' => 'refresh'], true);
        $this->assertSame(['provider' => 'microsoft', 'connectUrls' => null], $email()['fetchingOauth']);
        $disconnect = fn ($user, $from) => $this->mailboxApi($user, 'MailboxEmail/disconnect', ['mailboxId' => (string) $mailbox->id, 'from' => $from]);

        $this->assertSame(['error' => 'forbidden'], $disconnect($this->createUser(), 'fetching'));
        $this->assertSame(['error' => 'invalidArguments'], $disconnect($this->admin, 'elsewhere'));
        $this->assertTrue($mailbox->fresh()->oauthEnabled());

        $this->assertSame(
            'https://login.microsoftonline.com/common/oauth2/v2.0/logout?post_logout_redirect_uri='.urlencode(route('mailboxes.connection.incoming', ['id' => $mailbox->getSlug()])),
            $disconnect($this->admin, 'fetching')['logoutUrl']
        );
        $this->assertFalse($mailbox->fresh()->oauthEnabled());

        $mailbox->refresh()->setMetaParam('oauth', ['provider' => 'gw'], true);
        $this->assertNull($disconnect($this->admin, 'sending')['logoutUrl']);
        $this->assertFalse($mailbox->fresh()->oauthEnabled());
    }
}
