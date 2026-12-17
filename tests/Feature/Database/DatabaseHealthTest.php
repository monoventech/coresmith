<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Events\DeploymentSucceeded;
use App\Jobs\ReadDatabaseHealth;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseHealth;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeSSHTransport;

const HEALTH_POSTGRES = <<<'JSON'
    {"version" : "16.4 (Ubuntu 16.4-1.pgdg24.04+1)", "started" : 1796860800, "size" : 1288490188, "connections" : 84, "max_connections" : 100, "tables" : [{"name":"orders","rows":120431,"bytes":734003200}, 
     {"name":"audit.events","rows":9000,"bytes":73400320}]}
    JSON;

function healthDatabase(string $type = 'postgresql', array $attributes = []): ManagedDatabase
{
    $team = Team::factory()->create();

    return ManagedDatabase::factory()->for($team)->for(Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null]))->create(['name' => 'shop', 'type' => $type, 'status' => ManagedDatabase::READY, ...$attributes]);
}

function healthReading(ManagedDatabase $database, FakeSSHTransport $transport): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return app(DatabaseHealth::class)->refresh($database);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00'));
});

test('a PostgreSQL database shows its size, connections, version, uptime and biggest tables', function () {
    $transport = (new FakeSSHTransport)->respondTo('psql', HEALTH_POSTGRES . "\n");
    $health = app(DatabaseHealth::class)->present(healthReading(healthDatabase(), $transport));

    expect($health)->toBe([
        'state' => 'read',
        'size' => "1.2\u{00A0}GB",
        'version' => 'PostgreSQL 16.4',
        'running' => '6 days',
        'connections' => 84,
        'max_connections' => 100,
        'crowded' => true,
        'tables' => [
            ['name' => 'orders', 'rows' => 120431, 'size' => "700\u{00A0}MB", 'share' => 100],
            ['name' => 'audit.events', 'rows' => 9000, 'size' => "70\u{00A0}MB", 'share' => 10],
        ],
    ])->and(implode("\n", $transport->commands()))->toContain("sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' psql -X -v ON_ERROR_STOP=1 -d 'shop' -At -c");
});

test('what an older psql says about its folder is not taken for the reading', function () {
    $transport = (new FakeSSHTransport)->respondTo('psql', "could not change directory to \"/root\": Permission denied\n" . HEALTH_POSTGRES . "\n");

    expect(app(DatabaseHealth::class)->present(healthReading(healthDatabase(), $transport)))->toMatchArray(['state' => 'read', 'version' => 'PostgreSQL 16.4']);
});

test('MySQL and MariaDB are read the same way, without counting the reading itself', function (string $version, string $named) {
    $output = implode("\n", [
        "version\t{$version}",
        "Threads_connected\t13",
        "Uptime\t7200",
        "max_connections\t151",
        "size\t52428800",
        "table\torders\t1200\t41943040",
        "table\tusers\t1\t10485760",
    ]);
    $health = app(DatabaseHealth::class)->present(healthReading(healthDatabase('mysql'), (new FakeSSHTransport)->respondTo('mysql --protocol=socket -NB', $output . "\n")));

    expect($health)->toMatchArray(['state' => 'read', 'version' => $named, 'running' => '2 hours', 'connections' => 12, 'max_connections' => 151, 'crowded' => false])
        ->and(array_column($health['tables'], 'share'))->toBe([100, 25]);
})->with([
    'MySQL' => ['8.0.45-0ubuntu0.24.04.1', 'MySQL 8.0.45'],
    'MariaDB' => ['11.8.3-MariaDB-0+deb13u1 from Debian', 'MariaDB 11.8.3'],
]);

test('an answer that makes no sense, or none at all, is never shown as a reading', function (FakeSSHTransport $transport) {
    $reading = healthReading(healthDatabase(), $transport);

    expect($reading)->toBe(['error' => true])
        ->and(app(DatabaseHealth::class)->present($reading)['state'])->toBe('unread');
})->with([
    'no JSON' => [fn() => (new FakeSSHTransport)->respondTo('psql', "psql: warning\n")],
    'half an answer' => [fn() => (new FakeSSHTransport)->respondTo('psql', '{"version":"16.4"}')],
    'a refusal' => [fn() => (new FakeSSHTransport)->respondTo('psql', 'could not connect', 2)],
]);

test('an empty database has no tables', function () {
    $reading = healthReading(healthDatabase(), (new FakeSSHTransport)->respondTo('psql', '{"version":"18.0","started":1796860800,"size":7340032,"connections":0,"max_connections":100,"tables":[]}'));

    expect(app(DatabaseHealth::class)->present($reading)['tables'])->toBe([]);
});

test('opening the page asks for a reading once and shows it when it arrives', function () {
    Queue::fake();
    $database = healthDatabase();
    $owner = User::factory()->create();
    $database->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $shown = fn(): mixed => $this->actingAs($owner->fresh())->get(route('servers.databases.show', [$database->server, $database]))->viewData('page')['props']['health'];

    expect($shown()['state'])->toBe('reading');
    Queue::assertPushed(ReadDatabaseHealth::class, 1);

    healthReading($database, (new FakeSSHTransport)->respondTo('psql', HEALTH_POSTGRES));

    expect($shown()['state'])->toBe('read');
    Queue::assertPushed(ReadDatabaseHealth::class, 1);

    $this->travel(6)->minutes();

    expect($shown()['state'])->toBe('reading');
    Queue::assertPushed(ReadDatabaseHealth::class, 2);
});

test('Redis and a database that is not ready have no health card', function (array $attributes) {
    Queue::fake();
    $database = healthDatabase(attributes: $attributes);
    $owner = User::factory()->create();
    $database->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    expect($this->actingAs($owner->fresh())->get(route('servers.databases.show', [$database->server, $database]))->viewData('page')['props']['health'])->toBeNull();
    Queue::assertNotPushed(ReadDatabaseHealth::class);
})->with([
    'redis' => [['type' => 'redis']],
    'still being created' => [['status' => ManagedDatabase::CREATING]],
]);

test('whether a database has tables is asked then and there, whatever an older reading says', function () {
    Queue::fake();
    $database = healthDatabase();
    $owner = User::factory()->create(['current_team_id' => $database->team_id]);
    $database->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $ask = function (FakeSSHTransport $transport, ?ManagedDatabase $of = null) use ($database, $owner): TestResponse {
        SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

        return $this->actingAs($owner->fresh())->getJson(route('servers.databases.tables', [$database->server, $of ?? $database]));
    };
    $without = '{"version":"18.0","started":1796860800,"size":7340032,"connections":0,"max_connections":100,"tables":[]}';

    $ask((new FakeSSHTransport)->respondTo('psql', $without))->assertExactJson(['empty' => true]);
    $ask((new FakeSSHTransport)->respondTo('psql', HEALTH_POSTGRES))->assertExactJson(['empty' => false]);
    $ask((new FakeSSHTransport)->refuseConnections())->assertExactJson(['empty' => null]);
    $ask(new FakeSSHTransport, ManagedDatabase::factory()->redis()->for($database->server)->for($database->team)->create(['status' => ManagedDatabase::READY]))->assertNotFound();
    $this->actingAs(User::factory()->create())->getJson(route('servers.databases.tables', [$database->server, $database]))->assertNotFound();
    SSHConnectionManager::createTransportUsing(null);
});

test('a deploy may have made tables, so what was read before it is dropped', function () {
    Queue::fake();
    $database = healthDatabase();
    $application = Application::factory()->for($database->server)->for($database->team)->create();
    $database->applications()->attach($application);
    healthReading($database, (new FakeSSHTransport)->respondTo('psql', HEALTH_POSTGRES));
    expect(app(DatabaseHealth::class)->cached($database))->not->toBeNull();

    event(new DeploymentSucceeded(Deployment::factory()->for($application)->create()));

    expect(app(DatabaseHealth::class)->cached($database))->toBeNull();
});
