<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\PoolMode;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\CopyMovedData;
use App\Jobs\MoveApplication;
use App\Jobs\StartApplication;
use App\Jobs\SweepApplicationMoves;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Queue::fake());

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function copyDataMove(array $steps, ?ManagedDatabase &$database = null, array $databaseAttributes = []): ApplicationMove
{
    $team = Team::factory()->create();
    $from = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    $to = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $application = Application::factory()->for($team)->for($from)->create(['name' => 'atlas', 'slug' => 'atlas', 'system_user' => 'coresmith-app-atlas', 'base_port' => 8100, 'current_release' => '20261130-090000', 'power_state' => PowerState::Active]);

    if ($databaseAttributes !== []) {
        $database = ManagedDatabase::factory()->for($team)->for($from)->create(['name' => 'atlas_production', 'db_user' => 'atlas_production', 'db_password' => 'kept-secret', ...$databaseAttributes]);
        $application->databases()->attach($database);
        $steps = array_map(fn(string $step): string => $step === 'database' ? 'database:' . $database->id : $step, $steps);
    }

    $snapshot = MoveSnapshot::take($application->fresh());
    $application->forceFill(['server_id' => $to->id, 'slug' => 'atlas-new', 'system_user' => 'coresmith-app-atlas-new', 'base_port' => 8000, 'current_release' => null])->save();

    return ApplicationMove::factory()->for($application)->create(['team_id' => $team->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'snapshot' => $snapshot, 'state' => ApplicationMove::COPYING, 'notes' => ['steps' => $steps]]);
}

function copyDataTransport(?FakeSSHTransport $transport = null): FakeSSHTransport
{
    $transport = ($transport ?? new FakeSSHTransport)->respondTo('coresmith-upload', "/tmp/coresmith-upload.AbCdEfGhIj\n")->respondTo('mktemp', "/tmp/tmp.MoVe123\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function copyDataRun(ApplicationMove $move): void
{
    app()->call([new CopyMovedData($move), 'handle']);
}

test('the first step pauses the old copy and carries its files over, and the last one hands over to the deploy', function () {
    $move = copyDataMove(['shared']);
    $transport = copyDataTransport();

    copyDataRun($move);

    $commands = implode("\n", $transport->commands());

    expect($move->fresh()->notes)->toMatchArray(['paused' => true, 'done' => ['shared']])
        ->and($commands)->toContain('systemctl stop')
        ->and($commands)->toContain('-czf')
        ->and($commands)->toContain('tar -xzf')
        ->and($commands)->toContain("chown -R 'coresmith-app-atlas-new':'coresmith-app-atlas-new'")
        ->and($transport->downloads())->toBe(['/var/tmp/coresmith-moves/' . $move->id . '/shared.tgz'])
        ->and($transport->uploads())->toHaveKey('/var/tmp/coresmith-moves/' . $move->id . '/shared.tgz');

    Queue::assertPushed(CopyMovedData::class);

    copyDataRun($move->fresh());

    expect($move->fresh()->state)->toBe(ApplicationMove::DEPLOYING);

    Queue::assertPushed(MoveApplication::class);
});

test('a database is copied under its own name, user and password, and the app switches to the copy', function (DatabaseType $type, int $port, string $dump, string $load) {
    $move = copyDataMove(['database'], $database, ['type' => $type, 'port' => $port]);
    $transport = copyDataTransport();

    copyDataRun($move);

    $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->sole();
    $application = $move->application->fresh();
    $commands = implode("\n", $transport->commands());

    expect($copy)->toMatchArray(['name' => 'atlas_production', 'db_user' => 'atlas_production', 'status' => ManagedDatabase::READY])
        ->and($copy->type)->toBe($type)
        ->and($copy->db_password)->toBe('kept-secret')
        ->and($commands)->toContain($dump)
        ->and($commands)->toContain($load)
        ->and($commands)->not->toContain('kept-secret')
        ->and($application->databases()->pluck('databases.id')->all())->toBe([$copy->id])
        ->and($move->fresh()->notes['created'])->toEqual([['copy' => $copy->id, 'source' => $database->id]])
        ->and($database->fresh()->server_id)->toBe($move->from_server_id);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, 5432, 'pg_dump --no-owner', 'PGPASSFILE='],
    'MySQL' => [DatabaseType::Mysql, 3306, 'mysqldump --loose-set-gtid-purged=OFF --single-transaction', 'mysql --defaults-file='],
]);

test('connection pooling is set up on the new server before the app connects, and a pool that fails never stops the move', function (?string $refusal, string $state, string $port) {
    $move = copyDataMove(['database'], $database, ['type' => DatabaseType::Postgresql, 'port' => 5432]);
    DatabasePool::factory()->for($database, 'database')->create(['mode' => PoolMode::Transaction, 'size' => 12, 'switched_at' => now()->subWeek()]);
    $transport = copyDataTransport($refusal === null ? null : (new FakeSSHTransport)->respondTo('password_of(wanted text)', $refusal, 3));

    copyDataRun($move);

    $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->sole();

    expect($copy->pool->only(['mode', 'size', 'state']))->toBe(['mode' => PoolMode::Transaction, 'size' => 12, 'state' => $state])
        ->and($copy->pool->error === null)->toBe($refusal === null)
        ->and($move->application->fresh()->databases()->pluck('databases.id')->all())->toBe([$copy->id])
        ->and($move->application->fresh()->env_variables)->toContain("DB_PORT=\"{$port}\"")
        ->and($database->pool->fresh()->state)->toBe('on')
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, "'atlas_production 5432 transaction 12'")))->toBeTrue();
})->with([
    'it starts' => [null, 'on', '6432'],
    'it does not' => ["coresmith-pool: port\n", 'failed', '5432'],
]);

test("a database's other users and saved queries come along, with the same names, passwords and access, before its data loads", function () {
    $move = copyDataMove(['database'], $database, ['type' => DatabaseType::Postgresql, 'port' => 5432]);
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics', 'access' => DatabaseAccess::Read, 'password' => 'analytics-kept']);
    SavedQuery::factory()->for($database, 'database')->create(['name' => 'Orders']);
    $transport = copyDataTransport();

    copyDataRun($move);

    $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->sole();
    $commands = $transport->commands();
    $admitted = array_keys(array_filter($commands, fn(string $command): bool => str_contains($command, "'user=analytics'")));

    expect($copy->extraUsers->map->only(['name', 'access', 'password'])->all())->toBe([['name' => 'analytics', 'access' => DatabaseAccess::Read, 'password' => 'analytics-kept']])
        ->and($copy->savedQueries->map->only(['name', 'sql'])->all())->toBe([['name' => 'Orders', 'sql' => 'SELECT 1;']])
        ->and($database->extraUsers()->count())->toBe(1)
        ->and(collect($transport->sent())->contains(fn(array $sent): bool => str_contains($sent[1], 'CREATE ROLE "analytics" LOGIN PASSWORD \'analytics-kept\'')))->toBeTrue()
        ->and($admitted)->toHaveCount(2)
        ->and(max($admitted))->toBeLessThan(array_key_first(array_filter($commands, fn(string $command): bool => str_contains($command, 'PGPASSFILE='))))
        ->and(implode("\n", $commands))->not->toContain('analytics-kept');
});

test('a server without PostgreSQL gets the version the database came from', function (?string $runs, ?int $starts) {
    $move = copyDataMove(['database'], $database, ['type' => DatabaseType::Postgresql, 'port' => 5432]);
    $move->toServer->forceFill(['os_name' => 'ubuntu', 'os_version' => '24.04'])->save();
    DatabaseEngine::of($database->server, DatabaseType::Postgresql)->forceFill(['version' => $runs])->save();
    copyDataTransport();

    copyDataRun($move);

    expect(DatabaseEngine::query()->where('server_id', $move->to_server_id)->value('starts_on'))->toBe($starts);
})->with([
    'newer than the system ships' => ['18.7', 18],
    'the one the system ships' => ['16.11', null],
    'not read yet' => [null, null],
]);

test("an app's own Redis comes with its data, sent on standard input, and the shared Redis starts empty", function () {
    $move = copyDataMove(['database'], $database, ['type' => DatabaseType::Redis, 'port' => 6380, 'name' => 'atlas_cache', 'max_memory_mb' => 64]);
    $transport = copyDataTransport()->respondTo('ping', "PONG\n")->respondTo('INFO memory', "used_memory:104857600\r\n")->respondTo('INFO persistence', "aof_enabled:1\r\naof_rewrite_in_progress:0\r\naof_rewrite_scheduled:0\r\naof_last_bgrewrite_status:ok\r\n");
    $loading = null;
    $transport->onCommand('systemctl stop coresmith-redis-6380', function () use ($transport, &$loading): void {
        $loading = $transport->uploads()['/etc/coresmith-redis/6380.conf'];
    });

    copyDataRun($move);

    $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->sole();

    expect(implode("\n", $transport->commands()))->toContain('redis-cli -p 6380 SAVE')
        ->and(implode("\n", $transport->commands()))->not->toContain('kept-secret')
        ->and($transport->inputFor('redis-cli -p 6380 SAVE'))->toBe("kept-secret\n")
        ->and($copy->port)->toBe(6380)
        ->and($copy->status)->toBe(ManagedDatabase::READY)
        ->and($loading)->toContain("appendonly no\n")
        ->and(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'CONFIG SET')))->toContain('CONFIG SET appendonly "yes"')
        ->and($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("maxmemory 150mb\nmaxmemory-policy volatile-lru\nappendonly yes\n")
        ->and($copy->max_memory_mb)->toBe(150);

    $shared = copyDataMove(['database'], $sharedRedis, ['type' => DatabaseType::Redis, 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'name' => 'ledger_cache', 'db_password' => null]);
    $transport = copyDataTransport();

    copyDataRun($shared);

    expect(implode("\n", $transport->commands()))->not->toContain('SAVE')
        ->and(ManagedDatabase::query()->where('server_id', $shared->to_server_id)->sole()->port)->toBe(ManagedDatabase::SHARED_REDIS_PORT);
});

test('an app leaves a server that is away with a new, empty Redis under the same name and password', function () {
    $move = copyDataMove([], $redis, ['type' => DatabaseType::Redis, 'name' => 'atlas_redis', 'port' => 6390]);
    $move->forceFill(['notes' => ['steps' => ['fresh:' . $redis->id]]])->save();
    $move->fromServer->forceFill(['unreachable_since' => now()])->save();
    $asked = [];
    $transport = copyDataTransport()->respondTo('ping', "PONG\n");
    SSHConnectionManager::createTransportUsing(function (Server $server) use (&$asked, $transport): FakeSSHTransport {
        $asked[] = $server->name;

        return $transport;
    });

    copyDataRun($move);
    $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->sole();
    copyDataRun($move->fresh());

    expect(array_unique($asked))->toBe(['forge-02'])
        ->and($copy)->toMatchArray(['name' => 'atlas_redis', 'port' => 6390, 'status' => ManagedDatabase::READY])
        ->and($copy->db_password)->toBe('kept-secret')
        ->and(implode("\n", $transport->commands()))->not->toContain('dump.rdb')
        ->and($move->application->fresh()->databases()->pluck('databases.id')->all())->toBe([$copy->id])
        ->and($move->fresh()->notes)->toMatchArray(['created' => [['copy' => $copy->id, 'source' => $redis->id]]])
        ->and($move->fresh()->state)->toBe(ApplicationMove::DEPLOYING);
});

test('a step that fails puts the app back on the old server, starts it again and gives it its databases back', function () {
    $move = copyDataMove(['shared', 'database'], $database, ['type' => DatabaseType::Postgresql, 'port' => 5432]);
    $move->forceFill(['notes' => [...$move->notes, 'paused' => true, 'done' => ['shared']]])->save();
    copyDataTransport()->respondTo('pg_dump', 'pg_dump: error: connection to server failed', 1);

    copyDataRun($move->fresh());

    $application = $move->application->fresh();

    expect($move->fresh()->state)->toBe(ApplicationMove::FAILED)
        ->and($move->fresh()->failure)->toStartWith("Coresmith couldn't copy atlas's data to forge-02, so it stays on forge-01.")
        ->and($application->server_id)->toBe($move->from_server_id)
        ->and($application->slug)->toBe('atlas')
        ->and($application->databases()->pluck('databases.id')->all())->toBe([$database->id]);

    Queue::assertPushed(StartApplication::class);
});

test('cancelling waits for a running step, and with none running it stops at once', function () {
    $owner = User::factory()->create();
    $busy = copyDataMove(['shared']);
    $busy->application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $lock = Cache::lock(CopyMovedData::lock($busy), 60);
    $lock->get();

    expect(app(AppMoves::class)->cancel($busy, $owner))->toBeNull()
        ->and($busy->fresh()->state)->toBe(ApplicationMove::COPYING)
        ->and($busy->fresh()->notes['cancel'])->toBeTrue();

    $lock->release();
    copyDataTransport();
    copyDataRun($busy->fresh());

    expect($busy->fresh()->state)->toBe(ApplicationMove::CANCELLED);

    $idle = copyDataMove(['shared']);

    expect(app(AppMoves::class)->cancel($idle, $owner))->toBeNull()
        ->and($idle->fresh()->state)->toBe(ApplicationMove::CANCELLED)
        ->and($idle->application->fresh()->server_id)->toBe($idle->from_server_id);
});

test('a step that keeps stopping partway gives up after three tries', function () {
    $move = copyDataMove(['shared']);
    $move->forceFill(['notes' => [...$move->notes, 'paused' => true, 'tries' => ['shared' => 3]]])->save();
    copyDataTransport();

    copyDataRun($move->fresh());

    expect($move->fresh()->state)->toBe(ApplicationMove::FAILED)
        ->and($move->fresh()->failure)->toBe("Copying atlas's data to forge-02 stopped partway 3 times, so atlas stays on forge-01. Check that both servers have room and answer, then move it again.");
});

test('the sweep picks a copy up again once it has been quiet for half an hour', function () {
    $quiet = copyDataMove(['shared']);
    $quiet->forceFill(['updated_at' => now()->subMinutes(31)])->saveQuietly();
    copyDataMove(['shared']);

    app()->call([new SweepApplicationMoves, 'handle']);

    Queue::assertPushed(CopyMovedData::class, 1);
    Queue::assertPushed(CopyMovedData::class, fn(CopyMovedData $job): bool => $job->move->is($quiet));
});

test('an app that was never deployed has its databases copied and then simply moves, with no deploy', function () {
    $move = copyDataMove(['database'], $database, ['type' => DatabaseType::Postgresql, 'port' => 5432]);
    $move->forceFill(['snapshot' => [...$move->snapshot, 'current_release' => null]])->save();
    copyDataTransport();

    copyDataRun($move->fresh());
    copyDataRun($move->fresh());

    expect($move->fresh()->state)->toBe(ApplicationMove::FINISHED)
        ->and($move->fresh()->finished_at)->not->toBeNull();

    Queue::assertNotPushed(MoveApplication::class);
});

test('pausing the old copy puts up its maintenance page, and leaves the app record alone', function () {
    $move = copyDataMove(['shared']);
    $move->forceFill(['snapshot' => [...$move->snapshot, 'domains' => ['atlas.example.com'], 'former_route_id' => 'app-leftover']])->save();
    $transport = copyDataTransport();

    copyDataRun($move->fresh());

    $application = $move->application->fresh();

    expect(implode("\n", $transport->commands()))->toContain('down for maintenance')
        ->and($application->server_id)->toBe($move->to_server_id)
        ->and($application->slug)->toBe('atlas-new')
        ->and($application->power_state)->toBe(PowerState::Active);
});
