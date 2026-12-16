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
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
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
    app(DatabaseIsolation::class)->putUp($connection, DatabaseType::Postgresql);

    expect($transport->commands())->toHaveCount(1)
        ->and($transport->commands()[0])->toEndWith("'isolate' 'blog_app,shop_app' 'blog' 'blog_app' 'shop' 'shop_app'")
        ->and($transport->inputFor("'isolate'"))->toContain("format('REVOKE CONNECT, TEMPORARY ON DATABASE %I FROM PUBLIC'", '\gexec');
});

test("a MySQL user's grant names its database exactly, so an underscore matches nothing else", function () {
    $mysql = new MysqlDriver;

    expect($mysql->grant('shop_1', 'shop', PrivilegeLevel::Standard))->toContain('ON `shop\\_1`.* TO')
        ->and($mysql->revokeAll('shop_1', 'shop'))->toContain('ON `shop\\_1`.* FROM')
        ->and($mysql->lend('shop_1', 'shop'))->toContain('ON `shop\\_1`.* TO')
        ->and($mysql->createDatabase('shop_1'))->toContain('`shop_1`');
});

/**
 * @return array{0: string, 1: string}
 */
function isolatedGrants(string $grants): array
{
    $root = realpath(sys_get_temp_dir()) . '/csi-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($root);
    File::put("{$root}/grants", $grants);
    File::put("{$root}/mysql", "#!/bin/bash\ncase \"\$*\" in *'SHOW GRANTS'*) cat {$root}/grants ;; *) cat >> {$root}/ran ;; esac\n");
    chmod("{$root}/mysql", 0755);

    $server = isolatedServer();
    foreach (['shop_1' => 'shop_user', 'plain' => 'plain_user'] as $name => $user) {
        isolatedDatabase($server, $name, ['type' => DatabaseType::Mysql, 'db_user' => $user]);
    }
    $transport = new FakeSSHTransport;
    app(DatabaseIsolation::class)->putUp((new SSHConnection($server, $transport))->connect(), DatabaseType::Mysql);

    $process = new Process(['bash', '-c', $transport->commands()[0]], null, ['PATH' => "{$root}:" . getenv('PATH')]);
    $process->mustRun();
    $ran = File::exists("{$root}/ran") ? File::get("{$root}/ran") : '';
    File::deleteDirectory($root);

    return [$ran, $transport->commands()[0]];
}

test('a grant from before is given again for that one database, with the same privileges, and the loose one is taken back', function () {
    [$ran, $command] = isolatedGrants("GRANT USAGE ON *.* TO `shop_user`@`localhost`\nGRANT SELECT, INSERT, CREATE ROUTINE ON `shop_1`.* TO `shop_user`@`localhost`\n");

    expect($ran)->toBe("GRANT SELECT, INSERT, CREATE ROUTINE ON `shop\\_1`.* TO `shop_user`@`localhost`;\nREVOKE ALL PRIVILEGES ON `shop_1`.* FROM 'shop_user'@'localhost';\nFLUSH PRIVILEGES;\n")
        ->and($command)->not->toContain('plain');
});

test('a grant that already names one database is left as it is', function () {
    expect(isolatedGrants("GRANT USAGE ON *.* TO `shop_user`@`localhost`\nGRANT SELECT ON `shop\\_1`.* TO `shop_user`@`localhost`\n")[0])->toBe('');
});

test('a server without databases of its own is left alone', function () {
    $server = isolatedServer();
    isolatedDatabase($server, 'legacy', ['is_external' => true]);
    $transport = new FakeSSHTransport;

    app(DatabaseIsolation::class)->putUp((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql);

    expect($transport->commands())->toBe([]);
});

test('each engine is gone through once, and one database that refuses is reported without holding up the rest', function () {
    Exceptions::fake();
    $server = isolatedServer();
    isolatedDatabase($server, 'shop');
    isolatedDatabase($server, 'words_1', ['type' => DatabaseType::Mysql]);
    DatabaseEngine::factory()->for($server)->create(['restarts_itself' => true]);
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', "engine postgresql up 3 100\nengine mysql up 2 151\n")->respondTo('isolate', "ERROR:  permission denied\ncoresmith-isolation-failed shop\n");
    $connection = (new SSHConnection($server, $transport))->connect();

    app(EngineWatch::class)->check($connection);
    app(EngineWatch::class)->check($connection);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, "'isolate'")))->toHaveCount(2)
        ->and(DatabaseEngine::query()->pluck('isolated')->all())->toBe([true, true]);
    Exceptions::assertReported(fn(RuntimeException $e): bool => str_starts_with($e->getMessage(), "Other databases' users can still reach shop on forge-01"));
});
