<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Models\DatabaseReading;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseNumbers;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:20', 'UTC'));
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->for($this->team)->active()->create(['name' => 'db-01', 'ssh_user' => 'root', 'host_key_fingerprint' => null]);
    $this->ssh = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $this->ssh);
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function numbersDatabase(DatabaseType $type, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for(test()->server)->for(test()->team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function numbersTake(): void
{
    app(DatabaseNumbers::class)->take(app(SSHConnectionManager::class)->for(test()->server));
}

function numbersOf(ManagedDatabase $database): array
{
    return DatabaseReading::query()->where('database_id', $database->id)->orderBy('at')->get()->map(fn(DatabaseReading $reading): array => $reading->only(['bytes', 'connections', 'keys', 'per_second', 'hits', 'misses']))->all();
}

function numbersPostgres(array $of): string
{
    return implode('', array_map(fn(string $name, array $row): string => 'numbers ' . json_encode(['name' => $name, ...array_combine(['bytes', 'open', 'count', 'hits', 'misses'], $row)]) . "\n", array_keys($of), $of));
}

function numbersProps(ManagedDatabase $database): array
{
    $owner = User::factory()->create(['current_team_id' => test()->team->id]);
    test()->team->members()->attach($owner, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);

    return test()->actingAs($owner->fresh())->get(route('servers.databases.show', [test()->server, $database]))->viewData('page')['props']['numbers'];
}

test('PostgreSQL is read once every five minutes, and rates come from the reading before', function () {
    $shop = numbersDatabase(DatabaseType::Postgresql, 'shop');
    $blog = numbersDatabase(DatabaseType::Postgresql, 'blog');
    $this->ssh->respondToSequence('pg_stat_database', [
        [numbersPostgres(['shop' => [1_000_000, 3, 5000, 900, 100], 'blog' => [500, 0, 10, 0, 0]]), 0],
        [numbersPostgres(['shop' => [1_500_000, 4, 5900, 1800, 200], 'blog' => [500, 0, 10, 0, 0]]), 0],
        [numbersPostgres(['shop' => [1_500_000, 1, 40, 10, 5], 'blog' => [500, 0, 40, 0, 0]]), 0],
    ]);

    numbersTake();
    $this->travel(1)->minutes();
    numbersTake();
    expect(numbersOf($shop))->toBe([['bytes' => 1_000_000, 'connections' => 3, 'keys' => null, 'per_second' => null, 'hits' => null, 'misses' => null]]);

    $this->travel(4)->minutes();
    numbersTake();
    expect(numbersOf($shop)[1])->toBe(['bytes' => 1_500_000, 'connections' => 4, 'keys' => null, 'per_second' => 3.0, 'hits' => 900, 'misses' => 100])
        ->and(numbersOf($blog)[1])->toBe(['bytes' => 500, 'connections' => 0, 'keys' => null, 'per_second' => 0.0, 'hits' => 0, 'misses' => 0]);

    $this->travel(5)->minutes();
    numbersTake();
    expect(numbersOf($shop)[2])->toBe(['bytes' => 1_500_000, 'connections' => 1, 'keys' => null, 'per_second' => null, 'hits' => null, 'misses' => null]);
});

test('MySQL counts queries for the whole engine, and is asked for sizes once an hour', function () {
    $shop = numbersDatabase(DatabaseType::Mysql, 'shop');
    $blog = numbersDatabase(DatabaseType::Mysql, 'blog');
    $status = fn(int $questions, int $asked, int $missed): string => "Innodb_buffer_pool_read_requests\t{$asked}\nInnodb_buffer_pool_reads\t{$missed}\nQuestions\t{$questions}\n";
    $this->ssh->respondToSequence('Innodb_buffer_pool_reads', [
        [$status(1000, 2000, 100) . "open\tshop\t7\nbytes\tshop\t4096\nread\tall\t1\n", 0],
        [$status(1600, 2500, 150) . "open\tshop\t2\n", 0],
        [$status(9000, 3000, 150) . "ERROR 3024 (HY000) at line 4: Query execution was interrupted\n", 1],
        [$status(9300, 3000, 150), 0],
    ]);

    numbersTake();
    $this->travel(5)->minutes();
    numbersTake();
    $this->travel(55)->minutes();
    numbersTake();
    $this->travel(5)->minutes();
    numbersTake();

    expect(numbersOf($shop))->toBe([
        ['bytes' => 4096, 'connections' => 7, 'keys' => null, 'per_second' => null, 'hits' => null, 'misses' => null],
        ['bytes' => 4096, 'connections' => 2, 'keys' => null, 'per_second' => 2.0, 'hits' => 450, 'misses' => 50],
        ['bytes' => null, 'connections' => 0, 'keys' => null, 'per_second' => null, 'hits' => null, 'misses' => null],
        ['bytes' => null, 'connections' => 0, 'keys' => null, 'per_second' => 1.0, 'hits' => 0, 'misses' => 0],
    ])->and(numbersOf($blog)[0]['bytes'])->toBe(0)
        ->and(array_map(fn(string $command): bool => str_contains($command, 'data_length'), $this->ssh->commands()))->toBe([true, false, true, false]);
});

test('each Redis is read with its password on stdin, and one that does not answer leaves nothing', function () {
    $cache = numbersDatabase(DatabaseType::Redis, 'cache', ['port' => 6380, 'db_password' => 'first-secret']);
    $queue = numbersDatabase(DatabaseType::Redis, 'queue', ['port' => 6381, 'db_password' => 'second-secret']);
    $shared = numbersDatabase(DatabaseType::Redis, 'shared', ['port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]);
    $info = fn(int $port, int $count, int $hits, int $misses): string => "numbers {$port} used_memory 2097152\nnumbers {$port} connected_clients 5\nnumbers {$port} total_commands_processed {$count}\nnumbers {$port} keyspace_hits {$hits}\nnumbers {$port} keyspace_misses {$misses}\nnumbers {$port} keys 42\n";
    $this->ssh->respondToSequence('redis-cli', [[$info(6380, 100, 80, 20) . "numbers 6381 keys 0\n" . $info(6379, 10, 0, 0), 0], [$info(6380, 700, 155, 45) . "numbers 6381 keys 0\n" . $info(6379, 10, 0, 0), 0]]);

    numbersTake();
    $this->travel(5)->minutes();
    numbersTake();

    expect(numbersOf($cache)[1])->toBe(['bytes' => 2_097_152, 'connections' => 4, 'keys' => 42, 'per_second' => 2.0, 'hits' => 75, 'misses' => 25])
        ->and(numbersOf($queue))->toBe([])
        ->and(numbersOf($shared))->toHaveCount(2)
        ->and($this->ssh->sent()[0][1])->toBe("6380 first-secret\n6381 second-secret\n6379 \n")
        ->and(implode("\n", $this->ssh->commands()))->not->toContain('secret');
});

test('an engine that does not answer in time does not stop the others', function () {
    numbersDatabase(DatabaseType::Postgresql, 'shop');
    $cache = numbersDatabase(DatabaseType::Redis, 'cache', ['port' => 6380, 'db_password' => 'secret']);
    $this->ssh->timeOutOn('pg_stat_database')->respondTo('redis-cli', "numbers 6380 used_memory 10\nnumbers 6380 total_commands_processed 1\nnumbers 6380 keys 0\n");

    numbersTake();

    expect(numbersOf($cache))->toHaveCount(1)->and(DatabaseReading::query()->count())->toBe(1);
});

test('a server leaves one mark in the cache, however long it is read', function () {
    numbersDatabase(DatabaseType::Postgresql, 'shop');
    $keys = [];
    Event::listen(KeyWritten::class, function (KeyWritten $written) use (&$keys): void {
        $keys[$written->key] = ($keys[$written->key] ?? 0) + 1;
    });

    foreach (range(1, 4) as $slot) {
        numbersTake();
        numbersTake();
        $this->travel(5)->minutes();
    }

    expect($keys)->toBe(["database-numbers:{$this->server->id}" => 4])->and($this->ssh->commands())->toHaveCount(4);
});

test('the page gets a day in five-minute steps and a week by the hour', function () {
    $shop = numbersDatabase(DatabaseType::Mysql, 'shop');
    $other = numbersDatabase(DatabaseType::Mysql, 'blog');
    $read = fn(ManagedDatabase $database, string $at, array $numbers) => DatabaseReading::query()->insert(['database_id' => $database->id, 'at' => $at, ...$numbers]);
    $read($shop, '2026-12-16 11:00:10', ['bytes' => 100, 'connections' => 9, 'per_second' => 1.0, 'hits' => 200, 'misses' => 0]);
    $read($shop, '2026-12-16 11:05:10', ['bytes' => 300, 'connections' => 2, 'per_second' => 2.0, 'hits' => 1800, 'misses' => 2000]);
    $read($shop, '2026-12-16 12:00:10', ['bytes' => 400, 'connections' => 1, 'per_second' => 4.0, 'hits' => 995, 'misses' => 5]);
    $read($shop, '2026-12-01 12:00:10', ['bytes' => 1, 'connections' => 1, 'per_second' => 1.0, 'hits' => 1, 'misses' => 1]);
    $read($other, '2026-12-16 12:00:10', ['bytes' => 7777, 'connections' => 77, 'per_second' => 7.0, 'hits' => 7, 'misses' => 7]);

    $numbers = numbersProps($shop);
    $day = $numbers['day'];
    $week = $numbers['week'];

    expect($numbers['whole_engine'])->toBeTrue()->and($numbers['shared'])->toBeFalse()
        ->and($day['values']['bytes'])->toHaveCount(288)->and($day['step'])->toBe(300)
        ->and(array_slice($day['values']['bytes'], -13, 3))->toBe([100, 300, null])->and(end($day['values']['bytes']))->toBe(400)
        ->and($day['from'] + 287 * 300)->toBe(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC')->getTimestamp())
        ->and($week['values']['bytes'])->toHaveCount(168)->and($week['step'])->toBe(3600)
        ->and(array_slice($week['values']['bytes'], -2))->toBe([300, 400])
        ->and(array_slice($week['values']['connections'], -2))->toBe([9, 1])
        ->and(array_slice($week['values']['per_second'], -2))->toEqual([1.5, 4.0])
        ->and(array_slice($week['values']['hits'], -2))->toBe([2000, 995])
        ->and(array_slice($week['values']['misses'], -2))->toBe([2000, 5]);
});

test('a database that is not ready has no numbers, and old readings go', function () {
    $making = numbersDatabase(DatabaseType::Postgresql, 'making', ['status' => ManagedDatabase::CREATING]);
    $shop = numbersDatabase(DatabaseType::Postgresql, 'shop');
    DatabaseReading::query()->insert([['database_id' => $shop->id, 'at' => '2026-12-09 12:00:00', 'bytes' => 1], ['database_id' => $shop->id, 'at' => '2026-12-09 12:01:00', 'bytes' => 2]]);
    $this->actingAs(User::factory()->create());

    expect(numbersProps($shop)['engine'])->toBe('PostgreSQL');
    $this->get(route('servers.databases.show', [$this->server, $making]))->assertInertia(fn(AssertableInertia $page) => $page->where('numbers', null)->etc());

    expect(app(DatabaseNumbers::class)->prune())->toBe(1)->and(DatabaseReading::query()->sole()->bytes)->toBe(2);
    Cache::flush();
});
