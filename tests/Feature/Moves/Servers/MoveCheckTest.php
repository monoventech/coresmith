<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Services\Moves\Servers\MoveCheck;
use App\Services\Moves\Servers\MoveData;
use App\Services\SSH\SSHConnectionManager;
use Tests\Support\FakeSSHTransport;

function moveCheckApp(array $attributes = []): Application
{
    $server = Server::factory()->active()->create(['name' => 'forge-01', 'ip_address' => '203.0.113.7']);

    return Application::factory()->for($server->team)->for($server)->create([
        'name' => 'atlas',
        'slug' => 'atlas',
        'current_release' => '20261130-090000',
        'env_variables' => "APP_ENV=production\nDB_CONNECTION=pgsql\nDB_HOST=db.example.invalid\nDB_DATABASE=atlas",
        ...$attributes,
    ]);
}

function moveCheckRead(Application $application, FakeSSHTransport $transport): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return app(MoveCheck::class)->read($application)->toArray();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

test('the check counts kept files and names SQLite files, leaving out caches, sessions, compiled views and logs', function () {
    $script = MoveCheck::script(moveCheckApp());

    expect($script)->toContain("-path './storage/framework/cache/data' -o -path './storage/framework/sessions' -o -path './storage/framework/views' -o -path './storage/logs'")
        ->and($script)->toContain("! -name '.gitignore' ! -name '.gitkeep'")
        ->and($script)->toContain('/shared');

    expect(MoveCheck::parse("sqlite database/database.sqlite\nsqlite storage/app/cache db.sqlite3\nfiles 12 48213\n")->toArray())->toMatchArray([
        'read' => true,
        'files' => 12,
        'bytes' => 48213,
        'sqlite' => ['database/database.sqlite', 'storage/app/cache db.sqlite3'],
        'holds_data' => true,
    ]);
});

test('an app whose data lives elsewhere holds nothing to copy', function () {
    $result = moveCheckRead(moveCheckApp(), (new FakeSSHTransport)->respondTo('find .', "files 0 0\n"));

    expect($result)->toMatchArray(['read' => true, 'files' => 0, 'services' => [], 'databases' => [], 'unmanaged' => [], 'holds_data' => false]);
});

test('variables that point a database or Redis at the server, and databases on it, count as data', function () {
    $application = moveCheckApp(['env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=atlas\nREDIS_HOST=203.0.113.7\nREDIS_PORT=6380\nQUEUE_CONNECTION=redis"]);
    $database = ManagedDatabase::factory()->for($application->team)->for($application->server)->create(['name' => 'atlas_production', 'type' => DatabaseType::Postgresql]);
    $application->databases()->attach($database);
    ManagedDatabase::factory()->for($application->team)->create(['name' => 'elsewhere_db']);

    $result = moveCheckRead($application, (new FakeSSHTransport)->respondTo('find .', "files 0 0\n"));

    expect($result)->toMatchArray([
        'services' => ['postgresql', 'redis'],
        'databases' => [['id' => $database->id, 'name' => 'atlas_production', 'type' => 'postgresql', 'shared' => false]],
        'unmanaged' => ['redis'],
        'holds_data' => true,
    ]);
});

test('files that cannot be counted in time are all copied', function () {
    $application = moveCheckApp();
    $transport = (new FakeSSHTransport)->timeOutOn('find .');
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $check = app(MoveCheck::class)->read($application);
    SSHConnectionManager::createTransportUsing(null);

    expect($check->toArray())->toMatchArray(['read' => false, 'away' => false, 'holds_data' => true, 'error' => "Coresmith couldn't count the files atlas keeps on forge-01, so it copies all of them."])
        ->and(MoveData::steps($check))->toBe(['shared'])
        ->and(MoveData::summary($application->server, $check))->toBe(['The files it keeps on the server'])
        ->and(MoveData::refusal($application, $application->server, $check))->toBeNull();
});

test('a server that is away is not asked, and its SQL databases have to be restored elsewhere first', function () {
    $application = moveCheckApp();
    $application->server->forceFill(['unreachable_since' => now()])->save();
    $transport = new FakeSSHTransport;
    $redis = ManagedDatabase::factory()->for($application->team)->for($application->server)->create(['name' => 'atlas_redis', 'type' => DatabaseType::Redis, 'port' => 6390]);
    $application->databases()->attach($redis);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $check = app(MoveCheck::class)->read($application);

    expect($transport->commands())->toBe([])
        ->and($check->toArray())->toMatchArray(['read' => false, 'away' => true, 'error' => "forge-01 isn't answering, so any files atlas kept there stay behind."])
        ->and(MoveData::steps($check))->toBe(['fresh:' . $redis->id])
        ->and(MoveData::summary($application->server, $check))->toBe(["Its own Redis, atlas_redis, starts empty, since forge-01 isn't answering. Cached data, sessions and queued jobs in it don't come along."])
        ->and(MoveData::refusal($application, $application->server, $check))->toBeNull();

    $application->databases()->attach(ManagedDatabase::factory()->postgres()->for($application->team)->for($application->server)->create(['name' => 'atlas_production']));
    expect(MoveData::refusal($application, $application->server, app(MoveCheck::class)->read($application)))->toBe("forge-01 isn't answering, so Coresmith can't copy atlas_production from it. Restore it on another server and switch atlas over, then move it.");
    SSHConnectionManager::createTransportUsing(null);
});

test('an app that keeps its data in SQLite is told what happens to it when its server is away', function (array $attributes, string $said) {
    $application = moveCheckApp();
    $application->server->forceFill(['unreachable_since' => now()])->save();
    SqliteDatabase::factory()->for($application->team)->for($application->server)->create(['application_id' => $application->id, 'name' => 'atlas.sqlite', ...$attributes]);

    expect(app(MoveCheck::class)->read($application)->error)->toBe("forge-01 isn't answering, so {$said}");
})->with([
    'with a backup in S3' => [['last_offsite_at' => now()], "atlas's SQLite data and any other files stay behind. After the move, restore the newest backup in S3 on atlas.sqlite's page."],
    'without one' => [['last_offsite_at' => null], "atlas's SQLite data and any other files stay behind. None of it is in S3, so it starts with an empty database."],
    'with its files gone' => [['last_offsite_at' => null, 'files' => []], 'any files atlas kept there stay behind.'],
]);

test('an app that was never deployed has nothing on its server to check', function () {
    $transport = new FakeSSHTransport;

    $result = moveCheckRead(moveCheckApp(['current_release' => null]), $transport);

    expect($result)->toMatchArray(['read' => true, 'files' => 0, 'holds_data' => false])
        ->and($transport->commands())->toBe([]);
});
