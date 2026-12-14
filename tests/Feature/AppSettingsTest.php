<?php

namespace Tests\Feature;

use App\Option;
use App\Subscription;
use Tests\FeatureTestCase;

/**
 * The installation's settings through the API (App\Jmap\Types\AppSettings), as Settings › General,
 * Mail Settings and Alerts save them: how they're kept, and what's refused, said at the property.
 * Saving them, and the operator's, are also in SettingsAndSystemTest, OperatorTest and
 * DatabaseSettingsTest.
 */
class AppSettingsTest extends FeatureTestCase
{
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        Option::$cache = [];
    }

    public function testHowTheyAreKept()
    {
        $mailbox = $this->createMailbox();
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => 'Hello']));
        \App\Conversation::where('mailbox_id', $mailbox->id)->update(['number' => 41]);

        // The next number is at least one past the highest.
        $this->assertSame(42, $this->appSettings($this->admin)['nextNumber']);
        $this->assertNull($this->changeAppSettings($this->admin, [
            'customNumber'       => true,
            'nextNumber'         => 500,
            'customerHistory'    => 'last',
            'userHistory'        => 'none',
            'attachmentReminder' => "invoice\nattached",
            'alertFetch'         => true,
            'alertFetchPeriod'   => 30,
            'alertLogs'          => true,
            'alertLogNames'      => [\App\ActivityLog::NAME_EMAILS_FETCHING],
            'alertLogsPeriod'    => 'week',
            'fetchErrorsThreshold' => 3,
            'fetchSchedule'      => 5,
            'smtpEncryption'     => 'none',
            'defaultNotifications' => ['email' => [Subscription::EVENT_NEW_CONVERSATION], 'browser' => []],
        ]));

        Option::$cache = [];
        // As FreeScout kept them (.env's "true", the subscriptions by medium).
        $this->assertSame(['true', '500', 'last', 'none', 'true', 'week', '5', ''], [
            Option::get('custom_number'), (string) Option::get('next_ticket'), Option::get('email_conv_history'), Option::get('email_user_history'),
            Option::get('alert_logs'), Option::get('alert_logs_period'), Option::get('fetch_schedule'), Option::get('mail_encryption'),
        ]);
        $this->assertEquals([Subscription::MEDIUM_EMAIL => [Subscription::EVENT_NEW_CONVERSATION], Subscription::MEDIUM_BROWSER => []], Option::get('subscription_defaults'));
        $this->assertTrue(config('app.custom_number'), 'Config at once.');
        $settings = $this->appSettings($this->admin);
        foreach ([
            'customNumber' => true, 'nextNumber' => 500, 'attachmentReminder' => "invoice\nattached", 'alertFetch' => true, 'alertFetchPeriod' => 30,
            'alertLogs' => true, 'alertLogNames' => [\App\ActivityLog::NAME_EMAILS_FETCHING], 'fetchErrorsThreshold' => 3, 'fetchSchedule' => 5,
            'smtpEncryption' => 'none', 'defaultNotifications' => ['email' => [Subscription::EVENT_NEW_CONVERSATION], 'browser' => []],
        ] as $property => $value) {
            $this->assertSame($value, $settings[$property], $property);
        }
        // Logs monitoring runs hourly when it had no frequency yet.
        $this->assertNull($this->changeAppSettings($this->admin, ['alertLogs' => false]));
        Option::set('alert_logs_period', '');
        config(['app.alert_logs_period' => '']);
        $this->assertNull($this->changeAppSettings($this->admin, ['alertLogs' => true]));
        $this->assertSame('hour', $this->appSettings($this->admin)['alertLogsPeriod']);
        $this->assertNull($this->changeAppSettings($this->admin, ['customNumber' => false, 'sendingMethod' => 'phpMail']));
        Option::$cache = [];
        $this->assertSame(['false', 'mail'], [Option::get('custom_number'), Option::get('mail_driver')]);
        $this->assertSame('phpMail', $this->appSettings($this->admin)['sendingMethod']);
    }

    public function testWhatIsRefused()
    {
        $refused = fn (array $patch) => $this->changeAppSettings($this->admin, $patch);

        $this->assertSame(['invalidProperties', ['noSuchSetting', 'locked']], array_values(array_intersect_key($refused(['noSuchSetting' => 1, 'locked' => [], 'companyName' => 'X']), array_flip(['type', 'properties']))));
        foreach ([
            ['companyName' => ''],
            ['companyName' => str_repeat('x', 61)],
            ['language' => 'xx'],
            ['timezone' => 'Mars/Olympus'],
            ['timeFormat' => 13],
            ['customNumber' => 'yes'],
            ['nextNumber' => 0],
            ['userPermissions' => [999]],
            ['customerHistory' => 'everything'],
            ['maxMessageSize' => 0],
            ['customerPhotoDefault' => 'unicorn'],
            ['mailFrom' => 'nobody'],
            ['sendingMethod' => 'pigeon'],
            ['smtpServer' => 'localhost'],
            ['smtpPort' => 70000],
            ['smtpEncryption' => 'rot13'],
            ['fetchSchedule' => 4],
            ['alertFetchPeriod' => 1],
            ['alertLogNames' => ['no_such_log']],
            ['alertLogsPeriod' => 'decade'],
            ['fetchErrorsThreshold' => 0],
            ['defaultNotifications' => ['email' => [999]]],
            ['defaultNotifications' => ['sms' => []]],
        ] as $patch) {
            $error = $refused($patch);
            $this->assertSame(['invalidProperties', array_keys($patch)], [$error['type'] ?? null, $error['properties'] ?? null], json_encode($patch));
            $this->assertArrayHasKey(array_key_first($patch), $error['messages']);
        }
        // Said as "The value …", at the field.
        $this->assertSame(__('validation.required', ['attribute' => __('value')]), $refused(['companyName' => ''])['messages']['companyName']);
        $this->assertNull(Option::where('name', 'company_name')->value('value'));

        // Only the one object, only updated.
        $result = $this->appSettingsApi($this->admin, 'set', ['update' => ['other' => ['companyName' => 'X']]]);
        $this->assertSame('notFound', $result['notUpdated']['other']['type']);
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'set', ['create' => ['x' => []]]));
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'set', ['destroy' => ['singleton']]));
    }

    /**
     * The page's data (BrowserApp::appSettingsData()): the section's settings and choices, its words,
     * with Notifications' (new users' defaults) and the app's name put in.
     */
    public function testPageData()
    {
        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('settings', ['section' => 'alerts'])), 'app-settings-data');

        $this->assertEqualsCanonicalizing(['id', ...\App\Jmap\Types\AppSettings::ALERTS, 'locked'], array_keys($data['settings']));
        $this->assertSame(\App\Jmap\Types\Preferences::EVENTS, $this->appSettings($this->admin)['choices']['events']);
        // Its words: the settings', with the notifications' (js/app/appsettings.js).
        $labels = array_merge($this->words('preferences'), $this->words('settings'));
        $this->assertSame('Default Subscriptions For New Users', $labels['default_subscriptions']);
        $this->assertSame('There is a new conversation', $labels['event_1']);
        $this->assertStringContainsString(config('app.name'), $labels['notify_user']);
        $this->assertStringNotContainsString(':app_name', $labels['spread_word_help']);
        $this->assertNotContains(\App\ActivityLog::NAME_APP_LOGS, array_column($this->appSettings($this->admin)['choices']['logs'], 0), 'Not monitored.');
    }

    /**
     * AppSettings/get and AiSettings/get with a section give its properties (a section's page asks
     * that way); an unknown section, or one with properties, is refused.
     */
    public function testSectionArgument()
    {
        $retention = $this->appSettingsApi($this->admin, 'get', ['section' => 'retention'])['list'][0];
        $this->assertEqualsCanonicalizing(['id', ...\App\Jmap\Types\AppSettings::SECTIONS['retention'], 'locked'], array_keys($retention));
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'get', ['section' => 'nope']));
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'get', ['section' => 'general', 'properties' => ['companyName']]));
        $this->assertSame(['error' => 'invalidArguments'], $this->appSettingsApi($this->admin, 'get', ['section' => ['general']]));

        $ai = $this->actingAs($this->admin)->postJson(route('jmap.api'), [
            'using'       => [\App\Jmap\Session::CORE, \App\Jmap\Session::TALLPORT],
            'methodCalls' => [
                ['AiSettings/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'section' => 'ai'], 'a'],
                ['AiSettings/get', ['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'section' => 'retention'], 'b'],
            ],
        ])->assertOk()->json('methodResponses');
        $this->assertEqualsCanonicalizing(\App\Jmap\Types\AiSettings::SECTIONS['ai'], array_keys($ai[0][1]['list'][0]));
        $this->assertSame(['error', 'invalidArguments'], [$ai[1][0], $ai[1][1]['type']]);
    }
}
