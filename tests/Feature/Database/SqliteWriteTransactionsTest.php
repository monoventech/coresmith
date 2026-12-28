<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test("a write landing between a transaction's read and its write can't fail it, because Coresmith's SQLite transactions take the write lock first", function () {
    $file = tempnam(sys_get_temp_dir(), 'coresmith-sqlite-');
    $sqlite = config('database.connections.sqlite');
    config(['database.connections.locks-a' => [...$sqlite, 'database' => $file], 'database.connections.locks-b' => [...$sqlite, 'database' => $file, 'busy_timeout' => 100]]);
    $first = DB::connection('locks-a');
    $second = DB::connection('locks-b');
    $first->statement('PRAGMA journal_mode = WAL');
    $first->statement('CREATE TABLE settings (id INTEGER PRIMARY KEY, value TEXT)');
    $first->table('settings')->insert(['id' => 1, 'value' => 'running']);
    $between = null;

    try {
        $first->transaction(function () use ($first, $second, &$between): void {
            $first->table('settings')->where('id', 1)->value('value');

            try {
                $second->table('settings')->insert(['id' => 2, 'value' => 'another deploy']);
            } catch (QueryException $refused) {
                $between = $refused->getMessage();
            }

            $first->table('settings')->where('id', 1)->update(['value' => 'started']);
        });

        expect($first->table('settings')->where('id', 1)->value('value'))->toBe('started')
            ->and($between)->toContain('database is locked');
    } finally {
        DB::purge('locks-a');
        DB::purge('locks-b');
        @unlink($file);
        @unlink("{$file}-wal");
        @unlink("{$file}-shm");
    }
});
