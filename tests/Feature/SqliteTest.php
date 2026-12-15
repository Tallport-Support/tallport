<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Tests\FeatureTestCase;

/**
 * An installation on SQLite (config/database.php): its requests and background commands write to
 * one file, at the same time.
 */
class SqliteTest extends FeatureTestCase
{
    protected $file;

    protected function tearDown(): void
    {
        \DB::purge('one');
        \DB::purge('two');
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file.$suffix);
        }

        parent::tearDown();
    }

    /**
     * SQLite refuses a transaction that read first its writes once another wrote meanwhile, without
     * waiting (a reply sent as the conversation was marked read: "database is locked").
     */
    public function testATransactionThatReadCanWrite()
    {
        $this->file = tempnam(sys_get_temp_dir(), 'tallport-sqlite');
        $sqlite = ['database' => $this->file] + config('database.connections.sqlite');
        config(['database.connections.one' => $sqlite, 'database.connections.two' => ['busy_timeout' => 1] + $sqlite]);
        $one = \DB::connection('one');
        $two = \DB::connection('two');
        $one->statement('create table items (name text)');

        $one->beginTransaction();
        $this->assertSame(0, $one->table('items')->count());
        try {
            $two->table('items')->insert(['name' => 'two']);
        } catch (QueryException $e) {
            // Waits its turn (here, not for long).
            $this->assertStringContainsString('database is locked', $e->getMessage());
        }
        $one->table('items')->insert(['name' => 'one']);
        $one->commit();
        $two->table('items')->insert(['name' => 'two']);

        $this->assertSame(['one', 'two'], $one->table('items')->orderBy('name')->pluck('name')->all());
    }
}
