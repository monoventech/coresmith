<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\ApplyEngineSettings;
use App\Jobs\ReadQueryStats;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\QueryPresenter;
use App\Services\Database\QueryStats;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const QUERIES_POSTGRES = <<<'JSON'
    {"total" : 5000, "queries" : [{"id":"-77","sql":"SELECT *\nFROM orders WHERE customer_id = $1","calls":1000,"total":4000.5,"rows":12000}, 
     {"id":"12","sql":"UPDATE carts SET seen = $1","calls":2,"total":999.5,"rows":2}]}
    JSON;

function queriesDatabase(DatabaseType $type = DatabaseType::Postgresql, array $attributes = [], string $os = 'ubuntu'): ManagedDatabase
{
    $server = Server::factory()->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => $os, 'meta' => ['memory_mb' => 3819]]);

    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function queriesUser(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $database->team_id])->save();

    return $user->fresh();
}

function queriesRead(ManagedDatabase $database, FakeSSHTransport $transport): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return app(QueryStats::class)->refresh($database);
}

/**
 * @param  list<array<string, mixed>>  $queries
 */
function queriesKnown(ManagedDatabase $database, array $queries = [], string $state = 'read'): void
{
    $queries = array_map(fn(array $query): array => ['id' => '1', 'sql' => 'SELECT 1', 'calls' => 1, 'total' => 1.0, 'rows' => 1, 'examined' => null, 'scans' => null, ...$query], $queries);

    Cache::put('database-queries:' . $database->getKey(), ['state' => $state, 'since' => 1796860800, 'total' => (float) array_sum(array_column($queries, 'total')), 'queries' => $queries], 120);
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('PostgreSQL says which queries took the most time, without looking anything up in the database itself', function () {
    $transport = (new FakeSSHTransport)->respondTo('json_build_object', "could not change directory to \"/root\": Permission denied\n" . QUERIES_POSTGRES . "\n")->respondTo('stats_reset', "since 1796860800\n")->respondTo('shared_preload_libraries', "keeps true coresmith\n");
    $reading = queriesRead(queriesDatabase(), $transport);

    expect($reading)->toBe(['state' => 'read', 'since' => 1796860800, 'total' => 5000.0, 'queries' => [
        ['id' => '-77', 'sql' => "SELECT *\nFROM orders WHERE customer_id = \$1", 'calls' => 1000, 'total' => 4000.5, 'rows' => 12000, 'examined' => null, 'scans' => null],
        ['id' => '12', 'sql' => 'UPDATE carts SET seen = $1', 'calls' => 2, 'total' => 999.5, 'rows' => 2, 'examined' => null, 'scans' => null],
    ]])->and(collect($transport->commands())->reject(fn(string $command): bool => str_contains($command, "env PGOPTIONS='-c search_path=pg_catalog' psql -X -v ON_ERROR_STOP=1 -d 'postgres'")))->toBeEmpty()
        ->and(implode("\n", $transport->commands()))->toContain('FROM coresmith.pg_stat_statements')->not->toContain('CREATE EXTENSION');
});

test('the view PostgreSQL keeps them in is only made on an engine Coresmith set up', function (string $keeps, bool $external, string $state, bool $makes) {
    $transport = (new FakeSSHTransport)->respondTo('json_build_object', QUERIES_POSTGRES)->respondTo('shared_preload_libraries', "{$keeps}\n");
    $reading = queriesRead(queriesDatabase(attributes: ['is_external' => $external]), $transport);

    expect($reading['state'])->toBe($state)
        ->and(str_contains(implode("\n", $transport->commands()), 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements SCHEMA coresmith'))->toBe($makes);
})->with([
    'ready' => ['keeps true "My Schema"', false, 'read', false],
    'not made yet' => ['keeps true ', false, 'read', true],
    "somebody else's, not made" => ['keeps true ', true, 'off', false],
    "somebody else's, ready" => ['keeps true public', true, 'read', false],
    'not loaded' => ['keeps false ', false, 'off', false],
]);

test('MySQL and MariaDB say how many rows each query read, and leave the backups out', function () {
    $transport = (new FakeSSHTransport)->respondTo('performance_schema', implode("\n", [
        "on\t1",
        "all\t9000.5000\t1796860800",
        "query\tabc123\t40\t8000.2500\t80\t4800000\t40\tSELECT `id` , `note` FROM `shop` . `orders` WHERE `note` IN ( ? , ... ) LIMIT ?",
        "query\tdef456\t10\t1000.2500\t10\t10\t0\tUPDATE `carts` SET `seen` = ?",
    ]) . "\n");
    $database = queriesDatabase(DatabaseType::Mysql);
    $reading = queriesRead($database, $transport);

    expect($reading['state'])->toBe('read')
        ->and($reading['total'])->toBe(9000.5)
        ->and($reading['queries'][0])->toBe(['id' => 'abc123', 'sql' => 'SELECT `id`, `note` FROM `shop`.`orders` WHERE `note` IN (?, ...) LIMIT ?', 'calls' => 40, 'total' => 8000.25, 'rows' => 80, 'examined' => 4800000, 'scans' => 40])
        ->and(implode("\n", $transport->commands()))->toMatch('/SCHEMA_NAME = \W+shop\W/')->toMatch('/NOT REGEXP \W+SELECT \(SQL_NO_CACHE\|@@\)/')->toContain('information\_schema');

    $card = app(QueryPresenter::class)->card(queriesUser($database), $database->server, $database, $reading);

    expect(array_column($card['rows'], 'hint'))->toBe(['Reads 120,000 rows to return 2, without an index.', null])
        ->and($card['rows'][0])->toMatchArray(['calls' => '40', 'average' => "200\u{00A0}ms", 'total' => "8.0\u{00A0}s", 'share' => 89, 'rows' => '2']);
});

test('an engine that keeps no numbers, and a server out of reach, are told apart', function (FakeSSHTransport $transport, string $state) {
    expect(queriesRead(queriesDatabase(DatabaseType::Mysql), $transport)['state'])->toBe($state);
})->with([
    'off' => [fn() => (new FakeSSHTransport)->respondTo('performance_schema', "on\t0\n"), 'off'],
    'out of reach' => [fn() => (new FakeSSHTransport)->refuseConnections(), 'unread'],
]);

test('times read the way people say them', function (float $ms, string $said) {
    expect(QueryPresenter::time($ms))->toBe(str_replace('_', "\u{00A0}", $said));
})->with([[0.004, '0.01_ms'], [0.42, '0.42_ms'], [3.21, '3.2_ms'], [412.4, '412_ms'], [2400, '2.4_s'], [185000, '3m 05s'], [12900000, '3h 35m']]);

test('the database page shows the three that took the most, and reads them when it has none', function () {
    Queue::fake();
    $database = queriesDatabase();
    $owner = queriesUser($database);

    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('queries.state', 'reading')->where('queries.rows', []));
    Queue::assertPushed(ReadQueryStats::class, fn(ReadQueryStats $job): bool => $job->database->is($database));

    queriesKnown($database, array_map(fn(int $id): array => ['id' => (string) $id, 'total' => 100.0 - $id], range(1, 5)));
    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('queries.state', 'read')->where('queries.count', 5)->has('queries.rows', 3)->where('queries.rows.0.id', '1'));
});

test('the page lists them twenty at a time, sorted as asked', function (string $query, string $first, int $rows) {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00'));
    $database = queriesDatabase();
    queriesKnown($database, array_map(fn(int $id): array => ['id' => (string) $id, 'calls' => $id * 10, 'total' => $id === 3 ? 5000.0 : 100.0 - $id], range(1, 25)));

    $this->actingAs(queriesUser($database))->get(route('servers.databases.queries.index', [$database->server, $database]) . $query)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->component('databases/Queries')->where('queries.rows.0.id', $first)->has('queries.rows', $rows)->where('queries.pages.total', 25)->where('queries.count', 25)->where('can.start_again', true));
})->with([
    'by time' => ['', '3', 20],
    'by average' => ['?sort=average', '3', 20],
    'by runs' => ['?sort=calls', '25', 20],
    'an order nobody knows' => ['?sort=secrets', '3', 20],
    'the second page' => ['?sort=calls&page=2', '5', 5],
    'past the end' => ['?page=9', '21', 5],
]);

test('only PostgreSQL and MySQL have the page, to people who see the database', function () {
    $redis = queriesDatabase(DatabaseType::Redis, ['port' => 6380]);
    $this->actingAs(queriesUser($redis))->get(route('servers.databases.queries.index', [$redis->server, $redis]))->assertNotFound();

    $database = queriesDatabase();
    $stranger = queriesUser(queriesDatabase(attributes: ['name' => 'other']));
    $this->actingAs($stranger)->get(route('servers.databases.queries.index', [$database->server, $database]))->assertNotFound();
});

test('turning it on restarts the engine with the settings it has', function () {
    Queue::fake();
    $database = queriesDatabase(DatabaseType::Mysql, os: 'debian');
    queriesKnown($database, state: 'off');
    Cache::put("database-engine:{$database->server_id}:mysql", [256, 180], 300);
    $owner = queriesUser($database);

    $this->actingAs($owner)->get(route('servers.databases.queries.index', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('queries.state', 'off')->where('queries.can_turn_on', true)->where('queries.engine', 'MariaDB'));
    $this->actingAs($owner)->post(route('servers.databases.queries.on', [$database->server, $database]))->assertSessionHas('success', 'MariaDB restarts, then starts keeping track of its queries.');

    expect(DatabaseEngine::query()->sole()->wanted)->toBeInAnyKeyOrder(['memory_mb' => 256, 'max_connections' => 180, 'suggested' => true])
        ->and(app(QueryStats::class)->cached($database))->toBeNull()
        ->and(Activity::query()->where('description', 'query_stats_turned_on')->sole()->causer_id)->toBe($owner->id);
    Queue::assertPushed(ApplyEngineSettings::class, 1);

    $this->actingAs($owner)->post(route('servers.databases.queries.on', [$database->server, $database]))->assertSessionHas('error', 'MariaDB is still taking the last change. Try again in a moment.');
});

test('nobody restarts an engine they may not, or one Coresmith did not set up', function (TeamRole $role, array $attributes, int $status) {
    Queue::fake();
    $database = queriesDatabase(attributes: $attributes);
    queriesKnown($database, state: 'off');

    $this->actingAs(queriesUser($database, $role))->post(route('servers.databases.queries.on', [$database->server, $database]))->assertStatus($status);
    Queue::assertNotPushed(ApplyEngineSettings::class);
})->with([
    'a member' => [TeamRole::Member, [], 403],
    "somebody else's engine" => [TeamRole::Owner, ['is_external' => true], 404],
]);

test('starting again clears the numbers where the engine keeps them', function (DatabaseType $type, FakeSSHTransport $transport, string $command) {
    $database = queriesDatabase($type);
    queriesKnown($database, [['id' => '1']]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    $this->actingAs(queriesUser($database))->post(route('servers.databases.queries.again', [$database->server, $database]))->assertSessionHas('success', 'Started again. New numbers come in as apps use the database.');

    expect(implode("\n", $transport->commands()))->toContain($command)
        ->and(app(QueryStats::class)->cached($database))->toBeNull();
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, fn() => (new FakeSSHTransport)->respondTo('shared_preload_libraries', "keeps true coresmith\n"), 'SELECT coresmith.pg_stat_statements_reset(0, (SELECT oid FROM pg_database WHERE datname'],
    'PostgreSQL that nobody has read yet' => [DatabaseType::Postgresql, fn() => (new FakeSSHTransport)->respondTo('shared_preload_libraries', "keeps true \n"), 'SELECT coresmith.pg_stat_statements_reset(0,'],
    'MySQL' => [DatabaseType::Mysql, fn() => new FakeSSHTransport, 'TRUNCATE TABLE performance_schema.events_statements_summary_by_digest'],
]);

test('starting again says so when the server is out of reach, and keeps what it had', function () {
    $database = queriesDatabase();
    queriesKnown($database, [['id' => '1']]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());

    $this->actingAs(queriesUser($database))->post(route('servers.databases.queries.again', [$database->server, $database]))->assertSessionHas('error', "Coresmith couldn't reach forge-01, so the numbers are as they were. Try again.");

    expect(app(QueryStats::class)->cached($database))->not->toBeNull();
    $this->actingAs(queriesUser($database, TeamRole::Member))->post(route('servers.databases.queries.again', [$database->server, $database]))->assertForbidden();
});
