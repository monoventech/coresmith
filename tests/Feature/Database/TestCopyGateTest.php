<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\TestCopies\TestCopyGate;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

function gateCopy(DatabaseType $type): array
{
    $server = Server::factory()->active()->create(['name' => 'forge-01']);
    $copy = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop_test', 'db_user' => 'shop_test', 'db_password' => 'St0redPassw0rd', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    DatabaseUser::factory()->create(['database_id' => $copy->id, 'name' => 'reports']);
    $transport = (new FakeSSHTransport)->respondTo('test -f', '');

    return [$copy->fresh(), $transport, (new SSHConnection($server, $transport))->connect()];
}

test('while a test copy fills, its own user has a password only the job knows and its other users are locked, and both come back after', function (DatabaseType $type, array $locked, array $unlocked, string $ended) {
    [$copy, $transport, $connection] = gateCopy($type);
    $gate = app(TestCopyGate::class);

    $temporary = $gate->close($connection, $copy);
    $gate->open($connection, $copy);

    $sent = implode("\n", array_column($transport->sent(), 1));
    expect($temporary)->not->toBe('St0redPassw0rd')->toHaveLength(strlen(DatabaseManager::generatePassword()))
        ->and($sent)->toContain($temporary, 'St0redPassw0rd', ...$locked, ...$unlocked)
        ->and(strpos($sent, $temporary))->toBeLessThan(strpos($sent, 'St0redPassw0rd'))
        ->and(implode("\n", $transport->commands()))->not->toContain($temporary)->not->toContain('St0redPassw0rd')->toContain($ended);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, ['ALTER ROLE "reports" NOLOGIN;'], ['ALTER ROLE "reports" LOGIN;'], "pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '\\''shop_test'\\''"],
    'MySQL' => [DatabaseType::Mysql, ["ALTER USER 'reports'@'localhost' ACCOUNT LOCK;"], ["ALTER USER 'reports'@'localhost' ACCOUNT UNLOCK;"], "OR USER IN ('\\''shop_test'\\'', '\\''reports'\\''))"],
]);

test('opening a copy gives back the password it has now, not the one it had when the fill began', function () {
    [$copy, $transport, $connection] = gateCopy(DatabaseType::Postgresql);
    $gate = app(TestCopyGate::class);

    $gate->close($connection, $copy);
    ManagedDatabase::query()->find($copy->id)->forceFill(['db_password' => 'R0tatedPassw0rd'])->save();
    $gate->open($connection, $copy);

    $sent = implode("\n", array_column($transport->sent(), 1));
    expect($sent)->toContain("WITH PASSWORD 'R0tatedPassw0rd'")->not->toContain('St0redPassw0rd');
});

test('a restore given the job password loads with it instead of the stored one', function (DatabaseType $type) {
    [$copy, $transport, $connection] = gateCopy($type);

    rescue(fn() => app(DatabaseManager::class)->restore($connection, $copy, '/var/coresmith/backups/shop/shop-20261218023100.sql.gz', anotherOwner: true, password: 'J0bOnlyPassw0rd'), report: false);

    $credentials = implode("\n", $transport->uploads());
    expect($credentials)->toContain('J0bOnlyPassw0rd')->not->toContain('St0redPassw0rd');
})->with(['PostgreSQL' => [DatabaseType::Postgresql], 'MySQL' => [DatabaseType::Mysql]]);
