<?php

namespace Tests\Feature;

use App\Misc\BrowserApp;
use App\Option;
use App\User;
use Tests\FeatureTestCase;

/**
 * What only the highest-ranking administrator changes (the Gate "operate", HOSTING.md): every
 * admin without an operator, only the operator with one.
 */
class OperatorTest extends FeatureTestCase
{
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
    }

    protected function makeOperator()
    {
        $operator = $this->createAdmin(['email' => 'host@example.org']);
        $operator->operator = true;
        $operator->save();

        return $operator;
    }

    protected function postForm($user, $uri, array $data = [])
    {
        \Session::start();

        return $this->actingAs($user)->post($uri, array_merge(['_token' => csrf_token()], $data));
    }

    public function testWithoutAnOperatorEveryAdminOperates()
    {
        $this->assertTrue($this->admin->can('operate'));
        $this->assertFalse($this->createUser()->can('operate'));

        // A deleted operator doesn't count.
        $operator = $this->makeOperator();
        $operator->status = User::STATUS_DELETED;
        $operator->save();
        $this->assertTrue($this->admin->fresh()->can('operate'));
    }

    public function testTheOperatorsPagesAreRefusedToOtherAdmins()
    {
        $operator = $this->makeOperator();
        $this->assertFalse($this->admin->can('operate'));
        $this->assertTrue($operator->can('operate'));

        foreach ([route('modules'), route('modules.module', ['alias' => 'none']), route('system'), route('system.updates'), route('system.tools'), route('logs.app')] as $url) {
            $this->actingAs($this->admin)->get($url)->assertForbidden();
        }
        $this->postForm($this->admin, route('system.ajax'), ['action' => 'clear_cache'])->assertForbidden();
        foreach (['Module/get' => [], 'Module/checkUpdates' => [], 'Module/set' => ['destroy' => ['none']], 'Module/upgrade' => ['ids' => ['none']]] as $method => $arguments) {
            $this->assertSame(['error' => 'forbidden'], $this->moduleApi($this->admin, $method, $arguments), $method);
        }
        $this->assertSame(['error' => 'forbidden'], $this->systemStatus($this->admin));
        foreach (array_keys(\App\Jmap\Types\SystemStatus::RUNS) as $action) {
            $this->assertSame(['error' => 'forbidden'], $this->systemRun($this->admin, $action), $action);
        }
        // The application's log files too; the other logs stay theirs.
        $this->assertSame(['error' => 'forbidden'], $this->logApi($this->admin, 'Log/query', ['name' => 'app']));
        $this->assertSame(['error' => 'forbidden'], $this->logApi($this->admin, 'Log/clear', ['name' => 'app', 'all' => true]));
        $this->assertSame('ai', $this->logApi($this->admin, 'Log/query', ['name' => 'ai'])['name']);

        $this->actingAs($operator)->get(route('system'))->assertOk();
        $this->actingAs($operator)->get(route('modules'))->assertOk();

        // Not in their sidebar or the logs (Log/get).
        $rows = $this->settingsSidebarRows($this->settingsSidebarData($this->actingAs($this->admin)->get(route('logs'))->assertOk()));
        $this->assertArrayNotHasKey(route('modules'), $rows);
        $this->assertArrayNotHasKey(route('system'), $rows);
        $this->assertArrayNotHasKey(route('system.updates'), $rows);
        $this->assertSame(['error' => 'forbidden'], $this->asks($this->get(route('own.preferences')), [['System/updates', [], 'u']])['u']);
        $this->assertNotContains('app', array_column($this->logApi($this->admin, 'Log/get', [])['list'], 'id'));
        $rows = $this->settingsSidebarRows($this->settingsSidebarData($this->actingAs($operator)->get(route('logs'))->assertOk()));
        $this->assertArrayHasKey(route('modules'), $rows);
        $this->assertContains('app', array_column($this->logApi($operator, 'Log/get', [])['list'], 'id'));
    }

    /**
     * The system's mail and fetching, and "Powered by", are the operator's; the no-reply addresses aren't.
     */
    public function testOperatorsSettings()
    {
        $operator = $this->makeOperator();
        Option::set('mail_host', 'smtp.host.example.org');

        $settings = $this->appSettings($this->admin);
        $this->assertNull($settings['smtpServer']);
        $this->assertSame([], $settings['choices']['services']);
        $refused = $this->changeAppSettings($this->admin, ['sendingMethod' => 'smtp', 'smtpServer' => 'smtp.customer.example.org', 'noreplyAddresses' => 'robot']);
        $this->assertSame(['forbidden', ['sendingMethod', 'smtpServer']], [$refused['type'], $refused['properties']]);
        $this->assertNull($this->changeAppSettings($this->admin, ['noreplyAddresses' => 'robot']));
        Option::$cache = [];
        $this->assertSame('smtp.host.example.org', Option::get('mail_host'));
        $this->assertSame(['robot'], \App\Misc\Noreply::customPatterns());
        $this->assertSame(['error' => 'forbidden'], $this->appSettingsApi($this->admin, 'testSending', ['to' => 'someone@example.org']));
        // The page shows them only the no-reply addresses.
        $this->assertFalse(BrowserApp::config($this->admin)['is_operator']);

        $this->assertSame('smtp.host.example.org', $this->appSettings($operator)['smtpServer']);
        $this->assertTrue(BrowserApp::config($operator)['is_operator']);

        // "Powered by" in widgets: the operator's.
        $this->assertNull($this->appSettings($this->admin)['widgetPoweredBy']);
        $this->assertSame('forbidden', $this->changeAppSettings($this->admin, ['widgetPoweredBy' => false])['type']);
        $this->assertTrue($this->appSettings($operator)['widgetPoweredBy']);
        $this->assertNull($this->changeAppSettings($operator, ['widgetPoweredBy' => false]));
        Option::$cache = [];
        $this->assertFalse((bool) Option::get('branding.widget_powered_by', true));
    }
}
