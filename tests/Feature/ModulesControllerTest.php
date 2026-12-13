<?php

namespace Tests\Feature;

use App\Modules\Repository;
use Illuminate\Filesystem\Filesystem;
use Tests\FeatureTestCase;

/**
 * Settings › Modules (ModulesController) and activating, deactivating and updating modules
 * (App\Jmap\Types\Modules) on a module in a temporary folder; updates download from a local
 * web server.
 */
class ModulesControllerTest extends FeatureTestCase
{
    protected $admin;
    protected $dir;

    /**
     * Local web servers started by a test, stopped in tearDown().
     */
    protected $servers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->dir = sys_get_temp_dir().'/tallport-modules-'.uniqid();
        mkdir($this->dir);
        config(['modules.cache.enabled' => false]);
        Repository::$active_cache = [];
        \App\Module::$modules = null;
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->servers as $server) {
                proc_terminate($server);
                proc_close($server);
            }
            @chmod($this->dir, 0777);
            (new Filesystem())->deleteDirectory($this->dir);
            Repository::$active_cache = [];
            \App\Module::$modules = null;
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Module TpModule (alias tpmodule) in $folder, used as the installation's modules.
     */
    protected function makeModule($folder = 'TpModule', array $json = [])
    {
        mkdir($this->dir.'/'.$folder);
        file_put_contents($this->dir.'/'.$folder.'/module.json', json_encode(array_merge([
            'name' => 'TpModule', 'alias' => 'tpmodule', 'description' => 'Test module', 'version' => '1.0.0',
            'active' => 0, 'order' => 0, 'providers' => ['Modules\\TpModule\\Providers\\TpModuleServiceProvider'],
            'aliases' => new \stdClass(), 'files' => [], 'requires' => [],
        ], $json)));
        $this->useModules();
    }

    protected function useModules()
    {
        $this->app->instance('modules', new Repository($this->app, $this->dir));
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('modules');
        \App\Module::$modules = null;
    }

    /**
     * Module/set with the module's active state: the module's part of the answer.
     */
    protected function setActive($alias, $active)
    {
        $answer = $this->moduleApi($this->admin, 'Module/set', ['update' => [$alias => ['active' => $active]]]);

        return [
            'updated'    => array_key_exists($alias, $answer['updated'] ?? []),
            'notUpdated' => $answer['notUpdated'][$alias] ?? null,
            'report'     => $answer['reports'][$alias] ?? null,
        ];
    }

    protected function upgrade(array $aliases)
    {
        return $this->moduleApi($this->admin, 'Module/upgrade', ['ids' => $aliases])['reports'];
    }

    /**
     * Replaces a stubbed command with one that also prints $output.
     */
    protected function commandPrinting($name, $output)
    {
        $command = new class($name, $output) extends \Tests\Support\StubCommand {
            protected $printed;

            public function __construct($name, $printed)
            {
                $this->printed = $printed;
                parent::__construct($name);
            }

            public function handle()
            {
                parent::handle();
                $this->line($this->printed);
            }
        };
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand($command);
    }

    protected function isActive($alias)
    {
        return (bool) \App\Module::where('alias', $alias)->value('active');
    }

    protected function calledCommands()
    {
        return array_column(\Tests\Support\StubCommand::$calls, 'name');
    }

    /**
     * A web server on 127.0.0.1 serving $files ([path => contents]). Returns its address.
     */
    protected function startWebServer(array $files)
    {
        $root = $this->dir.'/.www';
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root.'/'.$path), 0777, true);
            file_put_contents($root.'/'.$path, $contents);
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);
        $this->servers[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(20000);
        }
        config(['app.remote_host_white_list' => '127.0.0.1']);
        return 'http://127.0.0.1:'.$port;
    }

    /**
     * TpModule 2.0.0 as a ZIP archive.
     */
    protected function moduleZip()
    {
        $zip_path = $this->dir.'/build.zip';
        $zip = new \ZipArchive();
        $zip->open($zip_path, \ZipArchive::CREATE);
        $zip->addFromString('TpModule/module.json', json_encode([
            'name' => 'TpModule', 'alias' => 'tpmodule', 'description' => 'Test module', 'version' => '2.0.0',
            'active' => 0, 'order' => 0, 'providers' => [], 'aliases' => new \stdClass(), 'files' => [], 'requires' => [],
        ]));
        $zip->close();
        $contents = file_get_contents($zip_path);
        unlink($zip_path);

        return $contents;
    }

    // The page.

    /**
     * Settings › Modules: the installed modules with their state, brought with the page; a module
     * opens beside them; one that isn't there is a 404.
     */
    public function testModulesAndAModuleAsLevels()
    {
        $this->makeModule('TpModule', ['author' => 'Someone', 'authorUrl' => 'https://example.org', 'img' => 'https://example.org/logo.png']);

        $page = $this->modulesPage($this->actingAs($this->admin)->get(route('modules'))->assertSee('>Modules</h2>', false));
        $this->assertNull($page['alias']);
        $this->assertSame([[
            'id' => 'tpmodule', 'name' => 'TpModule', 'description' => 'Test module', 'version' => '1.0.0', 'author' => 'Someone',
            'authorUrl' => 'https://example.org', 'detailsUrl' => null, 'img' => 'https://example.org/logo.png', 'active' => false,
            'runs' => true, 'needs' => [],
        ]], $page['answer']['list']);

        $page = $this->modulesPage($this->actingAs($this->admin)->get(route('modules.module', ['alias' => 'tpmodule']))
            ->assertSeeInOrder(['>Modules</h2>', '>TpModule</h2>'], false));
        $this->assertSame('tpmodule', $page['alias']);

        $this->actingAs($this->admin)->get(route('modules.module', ['alias' => 'nothing']))->assertNotFound();
        $this->actingAs($this->createUser())->get(route('modules.module', ['alias' => 'tpmodule']))->assertStatus(403);
    }

    /**
     * What a module needs that's missing; a newer Tallport or a PHP extension stops it from running.
     */
    public function testWhatAModuleNeeds()
    {
        $this->makeModule('TpModule', ['requiredAppVersion' => '99.0.0', 'requiredPhpExtensions' => 'json, nosuchextension', 'requiredModules' => ['othermodule' => '1.2.0']]);

        $module = $this->moduleApi($this->admin, 'Module/get', ['ids' => ['tpmodule', 'nothing']]);

        $this->assertSame(['nothing'], $module['notFound']);
        $this->assertFalse($module['list'][0]['runs']);
        $this->assertSame([
            ['Required '.config('app.name').' version', '99.0.0'],
            ['Required PHP extensions', 'nosuchextension'],
            ['Required Modules', 'othermodule (1.2.0)'],
        ], $module['list'][0]['needs']);
    }

    /**
     * With no modules, the list is empty (CI has none; installations usually have some); the page
     * says so (js/app/modules.js).
     */
    public function testNoModulesInstalled()
    {
        $this->useModules();

        $answer = $this->modulesPage($this->actingAs($this->admin)->get(route('modules')))['answer'];
        $this->assertSame([], $answer['list']);
        $this->assertSame([], $answer['brokenLinks']);
        // For links Tallport couldn't make: the command that does, not FreeScout's wiki.
        $this->assertSame('sudo -u www-data php '.base_path().'/artisan tallport:module-install', $answer['installCommand']);
    }

    // Activating.

    /**
     * Activating renames the module's folder to the name its provider expects, activates
     * it, installs it, migrates, and reports success when the install cached the config.
     */
    public function testActivate()
    {
        mkdir($this->dir.'/Other');
        file_put_contents($this->dir.'/Other/module.json', json_encode(['name' => 'Other', 'alias' => 'other', 'providers' => []]));
        $this->makeModule('tpmodule-main');
        $this->commandPrinting('tallport:module-install', 'Configuration cached successfully.');

        $result = $this->setActive('tpmodule', true);

        $this->assertTrue($result['updated'], json_encode($result));
        $this->assertSame(['ok' => true, 'message' => '"TpModule" module successfully activated!', 'output' => 'Configuration cached successfully.'], $result['report']);
        $this->assertDirectoryDoesNotExist($this->dir.'/tpmodule-main');
        $this->assertFileExists($this->dir.'/TpModule/module.json');
        $this->assertFileExists($this->dir.'/Other/module.json', 'Other modules stay where they are.');
        $this->assertTrue($this->isActive('tpmodule'));
        $this->assertContains('migrate', $this->calledCommands());
    }

    /**
     * An install that didn't finish leaves the module inactive, with an error (S6). (A module
     * without providers keeps its folder name.)
     */
    public function testActivateThatFailsDeactivatesAgain()
    {
        $this->makeModule('tpmodule-main', ['providers' => []]);

        $result = $this->setActive('tpmodule', true);

        $this->assertFalse($result['updated']);
        $this->assertSame(['type' => 'serverFail', 'description' => 'Error occurred activating "TpModule" module'], $result['notUpdated']);
        $this->assertFalse($result['report']['ok']);
        $this->assertFileExists($this->dir.'/tpmodule-main/module.json');
        $this->assertFalse($this->isActive('tpmodule'));
        $this->assertContains('tallport:clear-cache', $this->calledCommands());
        $this->assertNotContains('migrate', $this->calledCommands());
    }

    /**
     * Errors the module reported while loading (modules.register_error) are shown.
     */
    public function testActivateShowsTheModulesErrors()
    {
        $this->makeModule();
        $this->commandPrinting('tallport:module-install', 'Configuration cached successfully.');
        session(['flashes_floating' => [['text' => 'Needs the Telegram module.'], ['text' => 'Run composer.']]]);

        $result = $this->setActive('tpmodule', true);

        $this->assertSame(['ok' => false, 'message' => 'Needs the Telegram module. Run composer.', 'output' => 'Configuration cached successfully.'], $result['report']);
        $this->assertNotContains('migrate', $this->calledCommands());
    }

    /**
     * A module with public files needs its link in public/modules; without it, it's
     * deactivated again.
     */
    public function testActivateNeedsThePublicLink()
    {
        $this->makeModule();
        mkdir($this->dir.'/TpModule/Public');
        $this->commandPrinting('tallport:module-install', 'Configuration cached successfully.');

        $result = $this->setActive('tpmodule', true);

        $this->assertFalse($result['updated']);
        $this->assertSame('Error occurred creating a module symlink ('.public_path().'/modules/tpmodule). Please check folder permissions.', $result['report']['message']);
        $this->assertFalse($this->isActive('tpmodule'));
        $this->assertNotContains('migrate', $this->calledCommands());
    }

    /**
     * A folder that can't be renamed: the admin is told how to rename it, nothing is activated.
     */
    public function testActivateAsksToRenameTheFolder()
    {
        $this->makeModule('tpmodule-main');
        chmod($this->dir, 0555);

        $result = $this->setActive('tpmodule', true);

        $this->assertSame('Rename "/Modules/tpmodule-main" into "/Modules/TpModule"', $result['notUpdated']['description']);
        $this->assertFalse($this->isActive('tpmodule'));
        $this->assertSame([], $this->calledCommands());
    }

    /**
     * Deactivating reports success when the cache was rebuilt.
     */
    public function testDeactivate()
    {
        $this->makeModule();
        \App\Module::setActive('tpmodule', true);
        $this->commandPrinting('tallport:clear-cache', 'Configuration cached successfully.');

        $result = $this->setActive('tpmodule', false);

        $this->assertTrue($result['updated']);
        $this->assertSame('"TpModule" module successfully Deactivated!', $result['report']['message']);
        $this->assertTrue($result['report']['ok']);
        $this->assertFalse($this->isActive('tpmodule'));
    }

    /**
     * Module/set takes an active state and IDs to delete, nothing else.
     */
    public function testSetTakesActiveOnly()
    {
        foreach ([['update' => ['tpmodule' => ['active' => 'yes']]], ['update' => ['tpmodule' => ['version' => '2.0.0']]], ['update' => [['active' => true]]], ['destroy' => 'tpmodule']] as $arguments) {
            $this->assertSame(['error' => 'invalidArguments'], $this->moduleApi($this->admin, 'Module/set', $arguments), json_encode($arguments));
        }
        $this->assertSame(['error' => 'requestTooLarge'], $this->moduleApi($this->admin, 'Module/upgrade'));
    }

    // Updating.

    /**
     * A module without a download address can't be updated: said so.
     */
    public function testUpdateWithoutADownloadAddress()
    {
        $this->makeModule();

        $report = $this->upgrade(['tpmodule'])['tpmodule'];

        $this->assertFalse($report['ok']);
        $this->assertSame([['text' => 'Error occurred: module not available for download']], $report['message']);
    }

    /**
     * A download that fails: where to download it by hand and where to extract it, no empty message.
     */
    public function testUpdateWhoseDownloadFails()
    {
        $this->makeModule('TpModule', ['latestVersionZipUrl' => 'http://127.0.0.1:1/tpmodule.zip']);

        $report = $this->upgrade(['tpmodule'])['tpmodule'];

        $this->assertFalse($report['ok']);
        $this->assertSame([
            ['text' => 'Error occurred downloading the module. Please', 'break' => false],
            ['text' => 'download', 'url' => 'http://127.0.0.1:1/tpmodule.zip', 'newTab' => true],
            ['text' => 'module manually and extract into '.$this->dir],
        ], array_slice($report['message'], -3));
        $this->assertNotContains('', array_column($report['message'], 'text'));
        $this->assertFileExists($this->dir.'/TpModule/module.json', 'The installed version is kept.');
    }

    /**
     * Updating downloads the module's ZIP, extracts it over the module and installs it.
     */
    public function testUpdate()
    {
        $url = $this->startWebServer(['tpmodule.zip' => $this->moduleZip()]);
        $this->makeModule('TpModule', ['latestVersionZipUrl' => $url.'/tpmodule.zip']);
        $this->commandPrinting('tallport:module-install', 'Configuration cached successfully.');

        $report = $this->upgrade(['tpmodule'])['tpmodule'];

        $this->assertSame(['ok' => true, 'name' => 'TpModule', 'message' => [['text' => '"TpModule" module successfully updated!']], 'output' => 'Configuration cached successfully.'], $report);
        $this->assertSame('2.0.0', json_decode(file_get_contents($this->dir.'/TpModule/module.json'), true)['version']);
    }

    /**
     * Update All reports on each module.
     */
    public function testUpdateAll()
    {
        $url = $this->startWebServer(['tpmodule.zip' => $this->moduleZip()]);
        $this->makeModule('TpModule', ['latestVersionZipUrl' => $url.'/tpmodule.zip']);
        mkdir($this->dir.'/Other');
        file_put_contents($this->dir.'/Other/module.json', json_encode([
            'name' => 'Other', 'alias' => 'other', 'description' => 'Other module', 'version' => '1.0.0', 'active' => 0, 'order' => 0,
            'providers' => [], 'aliases' => new \stdClass(), 'files' => [], 'requires' => [], 'latestVersionZipUrl' => 'http://127.0.0.1:1/other.zip',
        ]));
        $this->useModules();
        $this->commandPrinting('tallport:module-install', 'Configuration cached successfully.');

        $reports = $this->upgrade(['tpmodule', 'other']);

        $this->assertSame([true, false], array_column($reports, 'ok'));
        $this->assertSame(['TpModule', 'Other'], array_column($reports, 'name'));
        $this->assertStringStartsWith('Error occurred downloading the module.', $reports['other']['message'][0]['text'] ?? '');
    }
}
