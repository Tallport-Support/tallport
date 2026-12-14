<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Tests\FeatureTestCase;

/**
 * Manage » Logs » App Logs (Log/query and Log/clear, App\Jmap\Types\Logs; downloads from
 * App\Http\Controllers\AppLogsController): only files in the log folder can be read,
 * downloaded or deleted.
 */
class AppLogsTest extends FeatureTestCase
{
    protected $dir;
    protected $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tallport-logs-'.uniqid();
        mkdir($this->dir.'/logs', 0777, true);
        file_put_contents($this->dir.'/logs/laravel.log', "[2026-10-01 10:00:00] production.ERROR: Something broke\n");
        file_put_contents($this->dir.'/logs/other.log', "[2026-10-01 11:00:00] production.INFO: Other entry\n");
        file_put_contents($this->dir.'/secret.txt', 'secret');
        config(['logviewer.storage_path' => $this->dir.'/logs']);
        $this->admin = $this->createAdmin();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->dir);
        parent::tearDown();
    }

    protected function logsPage(array $query)
    {
        return $this->actingAs($this->admin)->get('/app-logs/app?'.http_build_query($query));
    }

    public function testViewAndDownloadLog()
    {
        // A log beside the Logs (drawn in the browser).
        $page = $this->logsPage(['file' => 'laravel.log'])->assertSee('<title>Logs - App Logs', false);
        $this->logPage($page)->assertSee('Something broke');
        $log = $this->logAnswer($page);
        $this->assertEqualsCanonicalizing(['laravel.log', 'other.log'], array_column($log['filters'][0]['options'], 0));
        $this->assertSame('laravel.log', $log['file']['name']);
        $this->assertTrue($log['file']['others']);
        $this->assertSame('/app-logs/app', parse_url($log['file']['download'], PHP_URL_PATH));

        $response = $this->logsPage(['dl' => Crypt::encrypt('other.log')]);
        $response->assertStatus(200);
        $this->assertSame($this->dir.'/logs/other.log', $response->baseResponse->getFile()->getPathname());
    }

    public function testOnlyFilesInTheLogFolder()
    {
        foreach (['../secret.txt', $this->dir.'/secret.txt', 'missing.log'] as $name) {
            $this->logsPage(['dl' => Crypt::encrypt($name)])->assertStatus(404);
            $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/clear', ['name' => 'app', 'file' => $name]));
            $this->assertSame(['error' => 'invalidArguments'], $this->logApi($this->admin, 'Log/query', ['name' => 'app', 'filter' => ['file' => $name]]));
        }
        $this->logsPage(['dl' => 'not-encrypted'])->assertStatus(404);

        $this->assertFileExists($this->dir.'/secret.txt');
    }

    public function testDeleteAndDeleteAll()
    {
        $this->logApi($this->admin, 'Log/clear', ['name' => 'app', 'file' => 'other.log']);
        $this->assertFileDoesNotExist($this->dir.'/logs/other.log');
        $this->assertFileExists($this->dir.'/logs/laravel.log');

        $this->logApi($this->admin, 'Log/clear', ['name' => 'app', 'all' => true]);
        $this->assertFileDoesNotExist($this->dir.'/logs/laravel.log');
        $this->assertFileExists($this->dir.'/secret.txt');
    }

    /**
     * Records are filtered by level and text, and paged by the server.
     */
    public function testFilterAndPages()
    {
        $lines = '';
        for ($i = 1; $i <= 60; $i++) {
            $lines .= '[2026-10-01 10:'.sprintf('%02d', $i % 60).':00] production.INFO: Routine entry '.sprintf('%03d', $i)."\n";
        }
        $lines .= "[2026-10-01 12:00:00] production.ERROR: Mailbox fetch failed\n";
        file_put_contents($this->dir.'/logs/laravel.log', $lines);
        $file = 'laravel.log';

        $this->logPage($this->logsPage(['file' => $file, 'level' => 'error']))
            ->assertSee('Mailbox fetch failed')->assertDontSee('Routine entry');
        $this->logPage($this->logsPage(['file' => $file, 'q' => 'entry 007']))->assertSee('Routine entry 007')->assertDontSee('Routine entry 008')->assertDontSee('Mailbox fetch failed');

        // 61 records: the newest 50, then the rest on page 2.
        $this->logPage($this->logsPage(['file' => $file]))->assertSee('Mailbox fetch failed')->assertSee('Routine entry 012')->assertDontSee('Routine entry 011');
        $this->logPage($this->logsPage(['file' => $file, 'page' => 2]))->assertSee('Routine entry 001')->assertSee('Routine entry 011')->assertDontSee('Mailbox fetch failed');
        $second = $this->logApi($this->admin, 'Log/query', ['name' => 'app', 'filter' => ['file' => $file], 'position' => 50]);
        $this->assertSame([50, 50, 61, 11], [$second['position'], $second['limit'], $second['total'], count($second['entries'])]);
        $this->assertSame(['level' => [['text' => 'Info', 'badge' => 'neutral']], 'date' => '2026-10-01 10:11:00', 'message' => [['text' => 'production', 'muted' => true], ['text' => 'Routine entry 011']]],
            $second['entries'][0]['cells']);
    }

    public function testEmptyAndPlainFiles()
    {
        file_put_contents($this->dir.'/logs/queue-jobs.log', '');
        $empty = $this->logApi($this->admin, 'Log/query', ['name' => 'app', 'filter' => ['file' => 'queue-jobs.log']]);
        $this->assertSame([0, []], [$empty['total'], $empty['entries']]);

        // A file in another format is shown line by line, newest first, without its blank lines.
        file_put_contents($this->dir.'/logs/queue-jobs.log', "Worker started\n\nWorker STOPPED\n");
        $plain = $this->logApi($this->admin, 'Log/query', ['name' => 'app', 'filter' => ['file' => 'queue-jobs.log']]);
        $this->assertSame(['date', 'message'], array_column($plain['columns'], 'id'));
        $this->assertSame([['date' => '3', 'message' => [['text' => 'Worker STOPPED']]], ['date' => '1', 'message' => [['text' => 'Worker started']]]],
            array_column($plain['entries'], 'cells'));
    }
}
