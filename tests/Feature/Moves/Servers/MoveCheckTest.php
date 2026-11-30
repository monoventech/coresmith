<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Moves\Servers\MoveCheck;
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

test("a server that doesn't answer is named, and nothing is assumed about what the app keeps", function () {
    $result = moveCheckRead(moveCheckApp(), (new FakeSSHTransport)->refuseConnections());

    expect($result)->toMatchArray(['read' => false, 'error' => "forge-01 didn't answer, so Coresmith couldn't check what atlas keeps there."]);
});

test('an app that was never deployed has nothing on its server to check', function () {
    $transport = new FakeSSHTransport;

    $result = moveCheckRead(moveCheckApp(['current_release' => null]), $transport);

    expect($result)->toMatchArray(['read' => true, 'files' => 0, 'holds_data' => false])
        ->and($transport->commands())->toBe([]);
});
