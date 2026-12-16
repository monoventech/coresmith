<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseIsolation;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineWatch;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\FakeSSHTransport;

function isolatedServer(): Server
{
    return Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
}

function isolatedDatabase(Server $server, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->postgres()->for($server)->for($server->team)->create(['name' => $name, 'db_user' => "{$name}_app", 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

test("a new PostgreSQL database turns every other database's user away before its own gets in", function () {
    $server = isolatedServer();
    $transport = new FakeSSHTransport;
    $postgres = app(PostgresDriver::class);

    app(DatabaseManager::class)->create((new SSHConnection($server, $transport))->connect(), isolatedDatabase($server, 'shop'), 'secret');

    expect(array_slice($transport->commands(), -3))->toBe([
        $postgres->command($postgres->createDatabase('shop', 'shop_app')),
        $postgres->command('REVOKE CONNECT, TEMPORARY ON DATABASE "shop" FROM PUBLIC;'),
        $postgres->command($postgres->grant('shop', 'shop_app', PrivilegeLevel::Standard), 'shop'),
    ])->and($postgres->grant('shop', 'shop_app', PrivilegeLevel::Standard))->toStartWith('REVOKE CREATE ON SCHEMA public FROM PUBLIC;');
});

test("databases from before are closed in one go, leaving out other people's and Coresmith's own", function () {
    $server = isolatedServer();
    $server->forceFill(['runs_coresmith' => true])->save();
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    foreach (['blog' => [], 'shop' => [], 'legacy' => ['is_external' => true], 'half' => ['status' => ManagedDatabase::CREATING], 'words' => ['type' => DatabaseType::Mysql], 'coresmith' => ['db_user' => 'coresmith']] as $name => $attributes) {
        $databases[$name] = isolatedDatabase($server, $name, $attributes);
    }

    app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']));
    app(DatabaseIsolation::class)->putUp($connection);

    expect($transport->commands())->toHaveCount(1)
        ->and($transport->commands()[0])->toEndWith("'isolate' 'blog_app,shop_app' 'blog' 'blog_app' 'shop' 'shop_app'")
        ->and($transport->inputFor("'isolate'"))->toContain("format('REVOKE CONNECT, TEMPORARY ON DATABASE %I FROM PUBLIC'", '\gexec');
});

test('a server without databases of its own is left alone', function () {
    $server = isolatedServer();
    isolatedDatabase($server, 'legacy', ['is_external' => true]);
    $transport = new FakeSSHTransport;

    app(DatabaseIsolation::class)->putUp((new SSHConnection($server, $transport))->connect());

    expect($transport->commands())->toBe([]);
});

test('each engine is gone through once, and one database that refuses is reported without holding up the rest', function () {
    Exceptions::fake();
    $server = isolatedServer();
    isolatedDatabase($server, 'shop');
    DatabaseEngine::factory()->for($server)->create(['restarts_itself' => true]);
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', "engine postgresql up 3 100\n")->respondTo('isolate', "ERROR:  permission denied\ncoresmith-isolation-failed shop\n");
    $connection = (new SSHConnection($server, $transport))->connect();

    app(EngineWatch::class)->check($connection);
    app(EngineWatch::class)->check($connection);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, "'isolate'")))->toHaveCount(1)
        ->and(DatabaseEngine::query()->sole()->isolated)->toBeTrue();
    Exceptions::assertReported(fn(RuntimeException $e): bool => str_starts_with($e->getMessage(), "Other databases' users can still connect to shop on forge-01"));
});
