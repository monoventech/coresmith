<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\Replica\ReplicaPlaces;
use App\Services\Database\RestorePlaces;
use Illuminate\Support\Facades\DB;

function placesQueriesTeam(int $others): array
{
    $team = Team::factory()->owned()->create();
    $server = fn(string $name): Server => Server::factory()->for($team)->active()->create(['name' => $name, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'public_addresses' => ['ipv4' => '203.0.113.1', 'ipv6' => []]]);
    $home = $server('home');
    $database = ManagedDatabase::factory()->for($team)->for($home)->create(['type' => DatabaseType::Postgresql]);

    collect(range(1, $others))->each(function (int $n) use ($team, $server) {
        $other = $server("other-{$n}");
        ManagedDatabase::factory()->for($team)->for($other)->create(['type' => DatabaseType::Postgresql]);
        DatabaseReplica::factory()->create(['server_id' => $server("primary-{$n}")->id, 'replica_server_id' => $other->id, 'type' => DatabaseType::Postgresql]);
        ManagedDatabase::factory()->for($team)->for($server("holder-{$n}"))->create(['type' => DatabaseType::Postgresql]);
        $server("plain-{$n}");
    });

    return [$team->owner->fresh(), $home->fresh(), $database->fresh()];
}

function placesQueriesCount(Closure $read): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('the places a replica can go cost the same queries for one other server or five', function () {
    $queries = function (int $others): int {
        [$owner, $home] = placesQueriesTeam($others);

        return placesQueriesCount(fn() => app(ReplicaPlaces::class)->for($owner, $home, DatabaseType::Postgresql));
    };

    expect($queries(5))->toBe($queries(1));
});

test('the places a database can be restored to cost the same queries for one other server or five', function () {
    $queries = function (int $others): int {
        [$owner, , $database] = placesQueriesTeam($others);

        return placesQueriesCount(fn() => app(RestorePlaces::class)->for($owner, $database));
    };

    expect($queries(5))->toBe($queries(1));
});

test('a replica place still says why each server is out', function () {
    [$owner, $home] = placesQueriesTeam(1);

    $reasons = collect(app(ReplicaPlaces::class)->for($owner, $home, DatabaseType::Postgresql))->pluck('reason', 'name');

    expect($reasons['other-1'])->toBe('It ' . DatabaseReplica::query()->where('replica_server_id', Server::query()->where('name', 'other-1')->value('id'))->firstOrFail()->holding() . '.')
        ->and($reasons['primary-1'])->toBe('It has a replica of its own.')
        ->and($reasons['holder-1'])->toBe('It has PostgreSQL databases of its own.')
        ->and($reasons['plain-1'])->toBeNull();
});

test('a restore target that already holds PostgreSQL databases is not refused a version only a fresh server would lack', function () {
    [$owner, , $database] = placesQueriesTeam(1);
    $rocky = Server::factory()->for($database->team)->active()->create(['name' => 'rocky', 'os_name' => 'rocky', 'os_version' => '9.5', 'meta' => [], 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv6' => []]]);
    $places = fn(): ?string => collect(app(RestorePlaces::class)->for($owner, $database, [15]))->firstWhere('name', 'rocky')['reason'];

    expect($places())->toBe("can't have PostgreSQL 15, which this needs");

    ManagedDatabase::factory()->for($database->team)->for($rocky)->create(['type' => DatabaseType::Postgresql, 'is_external' => true]);

    expect($places())->toBeNull();
});

test('a server whose system is not known yet is named as one, without a warning', function () {
    [$owner, $home] = placesQueriesTeam(1);
    $plain = fn(string $name, ?string $os, ?string $version): Server => Server::factory()->for($home->team)->active()->create(['name' => $name, 'os_name' => $os, 'os_version' => $version, 'public_addresses' => ['ipv4' => '203.0.113.9', 'ipv6' => []]]);
    $plain('known', 'ubuntu', '24.04');
    $plain('unknown', null, null);
    $this->withoutDeprecationHandling();
    $reasons = fn(): array => collect(app(ReplicaPlaces::class)->for($owner, $home->fresh(), DatabaseType::Postgresql))->pluck('reason', 'name')->only(['known', 'unknown'])->all();

    expect($reasons())->toBe(['known' => null, 'unknown' => "Coresmith doesn't know yet which system it runs."]);

    $home->forceFill(['os_name' => null, 'os_version' => null])->save();

    expect($reasons())->toBe(['known' => "Coresmith doesn't know yet which system home runs.", 'unknown' => "Coresmith doesn't know yet which system it runs."]);
});
