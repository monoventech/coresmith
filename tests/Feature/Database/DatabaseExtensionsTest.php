<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\ChangeExtension;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\ExtensionChange;
use App\Services\Database\PostgresExtensions;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const EXTENSION_READING = ['version' => 'PostgreSQL 16.11', 'started' => 1796860800, 'size' => 1048576, 'connections' => 2, 'max_connections' => 100, 'memory_mb' => 128, 'tables' => []];

function extensionDatabase(array $server = [], array $attributes = []): ManagedDatabase
{
    $on = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', ...$server]);

    return ManagedDatabase::factory()->postgres()->for($on)->for($on->team)->create(['name' => 'shop', 'db_user' => 'shop_app', 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function extensionUser(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $database->team_id])->save();

    return $user->fresh();
}

function extensionRead(ManagedDatabase $database, array $on, array $available): void
{
    Cache::put("database-health:{$database->getKey()}", [...EXTENSION_READING, 'extensions' => $on, 'available' => $available], 300);
}

function extensionTransport(FakeSSHTransport $transport): FakeSSHTransport
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('the page lists what is on and offers what the server has or Coresmith can install', function () {
    Queue::fake();
    $database = extensionDatabase();
    extensionRead($database, ['pg_trgm' => '1.6', 'timescaledb' => '2.17'], ['pg_trgm', 'citext']);
    $show = route('servers.databases.show', [$database->server, $database]);

    $this->actingAs(extensionUser($database))->get($show)->assertInertia(fn(AssertableInertia $page) => $page
        ->where('extensions.on', [['name' => 'pg_trgm', 'label' => 'pg_trgm', 'about' => 'Finds words that are spelled almost the same, and speeds up LIKE searches.', 'version' => '1.6', 'can_turn_off' => true], ['name' => 'timescaledb', 'label' => 'timescaledb', 'about' => null, 'version' => '2.17', 'can_turn_off' => false]])
        ->where('extensions.offered', fn($offered): bool => collect($offered)->pluck('label')->all() === ['pgvector', 'PostGIS', 'citext'])
        ->where('extensions.can_change', true));
    $this->actingAs(extensionUser($database, TeamRole::Member))->get($show)->assertInertia(fn(AssertableInertia $page) => $page->where('extensions.can_change', false));
});

test('a system without those packages offers only what it has, and an unread or MySQL database has no card', function () {
    Queue::fake();
    $rocky = extensionDatabase(['os_name' => 'rocky', 'os_version' => '9.8']);
    $owner = extensionUser($rocky);
    $this->actingAs($owner)->get(route('servers.databases.show', [$rocky->server, $rocky]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions', null));

    extensionRead($rocky, [], ['citext']);
    $this->get(route('servers.databases.show', [$rocky->server, $rocky]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions.offered', fn($offered): bool => collect($offered)->pluck('name')->all() === ['citext']));

    $mysql = ManagedDatabase::factory()->for($rocky->server)->for($rocky->team)->create(['status' => ManagedDatabase::READY]);
    $this->get(route('servers.databases.show', [$rocky->server, $mysql]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions', null));
});

test('turning one on installs its package if it is missing, and it stays on through restores', function () {
    $database = extensionDatabase(attributes: ['extensions' => ['pg_trgm']]);
    $owner = extensionUser($database);
    $transport = extensionTransport((new FakeSSHTransport)->respondTo('json_build_object', json_encode(['version' => '16.11', 'started' => 1, 'size' => 1, 'connections' => 1, 'max_connections' => 100, 'extensions' => ['vector' => '1.0.0'], 'available' => ['vector'], 'tables' => []])));

    $this->actingAs($owner)->post(route('servers.databases.extensions.store', [$database->server, $database]), ['name' => 'vector'])->assertSessionHas('success', 'Turning on pgvector.');

    $command = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'coresmith-extension'));
    expect($command)->toContain("'extension' 'shop' 'vector' 'postgresql-%s-pgvector'")->toContain('apt.postgresql.org')->toContain("'SCHEMA \"public\"'")
        ->and($database->refresh()->extensions)->toBe(['pg_trgm', 'vector'])
        ->and(app(ExtensionChange::class)->of($database))->toBeNull()
        ->and(Activity::query()->where('description', 'database_extension_turned_on')->sole()->causer_id)->toBe($owner->id);
    $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions.on.0.label', 'pgvector')->where('extensions.change', null));
});

test("on Red Hat's systems pgvector comes with PostgreSQL's own packages, not with the system's", function (string $version, array $offered) {
    $database = extensionDatabase(['os_name' => 'rocky', 'os_version' => '10.3']);
    DatabaseEngine::factory()->for($database->server)->create(['type' => DatabaseType::Postgresql, 'version' => $version]);
    extensionRead($database, [], ['citext']);
    $transport = extensionTransport(new FakeSSHTransport);

    $this->actingAs(extensionUser($database))->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions.offered', fn($found): bool => collect($found)->pluck('name')->all() === $offered));

    app(PostgresExtensions::class)->turnOn(app(SSHConnectionManager::class)->for($database->server), $database, 'vector');
    $package = $offered === ['citext'] ? '' : 'pgvector_%s';
    expect(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'coresmith-extension')))->toContain("'extension' 'shop' 'vector' '{$package}'")->toContain('/etc/yum.repos.d/coresmith-postgresql-')->not->toContain('apt-get');
})->with([
    "the system's 16" => ['16.16', ['citext']],
    "PostgreSQL's own 18" => ['18.7', ['vector', 'citext']],
]);

test('one that cannot be turned on says why and changes nothing', function (string $output, string $error) {
    $database = extensionDatabase();
    extensionRead($database, [], []);
    extensionTransport((new FakeSSHTransport)->respondTo('coresmith-extension', $output, 3));

    $this->actingAs(extensionUser($database))->post(route('servers.databases.extensions.store', [$database->server, $database]), ['name' => 'vector']);

    expect($database->refresh()->extensions)->toBeNull();
    $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('extensions.change', ['state' => 'failed', 'label' => 'pgvector', 'on' => true, 'error' => $error]));
})->with([
    'no package' => ["coresmith-extension: install E: Unable to locate package postgresql-16-pgvector\n", "Coresmith couldn't install pgvector on forge-01. It said: Unable to locate package postgresql-16-pgvector"],
    'the system has none' => ["coresmith-extension: absent\n", "forge-01's system doesn't have pgvector for the PostgreSQL it runs."],
    'something planted' => ["coresmith-extension: planted format\n", "shop has something of its own called format, which is also one of PostgreSQL's names. Rename or remove it first, because pgvector could run it while it's being set up."],
    'PostgreSQL refused' => ["coresmith-extension: refused ERROR:  out of memory\n", "PostgreSQL didn't turn pgvector on. It said: out of memory"],
    'nothing said' => ['', "Coresmith couldn't reach PostgreSQL on forge-01. Check it's running, then try again."],
]);

test('turning one off leaves it on while a column still uses it', function (int $exit, ?array $kept, ?string $error) {
    $database = extensionDatabase(attributes: ['extensions' => ['vector']]);
    extensionTransport((new FakeSSHTransport)->respondTo('DROP EXTENSION', $exit === 0 ? '' : "coresmith-extension: used DETAIL:  column embedding of table notes depends on type vector\n", $exit));

    $this->actingAs(extensionUser($database))->delete(route('servers.databases.extensions.destroy', [$database->server, $database, 'vector']))->assertSessionHas('success', 'Turning off pgvector.');

    expect($database->refresh()->extensions)->toBe($kept)->and(app(ExtensionChange::class)->of($database)['error'] ?? null)->toBe($error);
})->with([
    'nothing uses it' => [0, null, null],
    'a column uses it' => [3, ['vector'], 'pgvector is in use, so it stays on. PostgreSQL says: column embedding of table notes depends on type vector'],
]);

test('only one change runs at a time, only for listed extensions, and only for people who may change the database', function () {
    Queue::fake();
    $database = extensionDatabase();
    $store = route('servers.databases.extensions.store', [$database->server, $database]);

    $this->actingAs(extensionUser($database, TeamRole::Member))->post($store, ['name' => 'vector'])->assertForbidden();
    $this->actingAs(extensionUser($database))->post($store, ['name' => 'plpython3u'])->assertSessionHasErrors(['name' => 'Pick one of the extensions listed.']);
    $this->delete(route('servers.databases.extensions.destroy', [$database->server, $database, 'plpgsql']))->assertNotFound();
    $this->post($store, ['name' => 'vector'])->assertSessionHas('success');
    $this->post($store, ['name' => 'citext'])->assertSessionHas('error', 'Coresmith is still working on shop. Try again in a minute.');

    Queue::assertPushed(ChangeExtension::class, 1);
});
