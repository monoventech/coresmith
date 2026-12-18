<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\StartEngine;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\EngineRunningAgainNotification;
use App\Notifications\EngineTroubleNotification;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineTuner;
use App\Services\Database\EngineWatch;
use App\Services\Database\QueryStats;
use App\Services\Panel\ExplorerPresenter;
use App\Services\Panel\FleetSnapshot;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

function watchedServer(string $os = 'ubuntu'): Server
{
    return Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => $os, 'meta' => ['memory_mb' => 3819]]);
}

function watchedDatabase(Server $server, DatabaseType $type = DatabaseType::Postgresql, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'db_user' => 'shop_app', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function watchedOwner(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user->fresh();
}

/**
 * @param  list<array{0: string, 1?: int, 2?: int}>  $checks
 */
function watchedJudge(Server $server, array $checks, DatabaseType $type = DatabaseType::Postgresql): DatabaseEngine
{
    foreach ($checks as $check) {
        app(EngineWatch::class)->judge($server, $type, ...$check);
    }

    return DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $type)->sole();
}

beforeEach(fn() => Notification::fake());
afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('an engine that stays stopped for two checks is told about once, and once more when it runs', function () {
    $server = watchedServer();
    $database = watchedDatabase($server);
    $owner = watchedOwner($server);

    expect(watchedJudge($server, [['down']])->trouble)->toBeNull();
    Notification::assertNothingSent();

    $engine = watchedJudge($server, [['down'], ['down'], ['down']]);
    expect($engine->trouble)->toBe('down')
        ->and(Activity::query()->where('description', 'engine_not_running')->count())->toBe(1);
    Notification::assertSentToTimes($owner, EngineTroubleNotification::class, 1);

    Cache::put("database-health:{$database->getKey()}", ['error' => true]);
    Cache::put("database-queries:{$database->getKey()}", ['error' => true]);
    expect(watchedJudge($server, [['up', 4, 100]])->only(['trouble', 'trouble_since', 'bad_checks', 'connections']))->toBe(['trouble' => null, 'trouble_since' => null, 'bad_checks' => 0, 'connections' => 4]);
    expect(app(DatabaseHealth::class)->cached($database))->toBeNull()
        ->and(app(QueryStats::class)->cached($database))->toBeNull();
    Notification::assertSentToTimes($owner, EngineRunningAgainNotification::class, 1);
});

test('one missed check is nothing', function () {
    $server = watchedServer();
    watchedDatabase($server);
    watchedOwner($server);

    expect(watchedJudge($server, [['down'], ['up', 4, 100], ['down'], ['up', 4, 100]])->trouble)->toBeNull();
    Notification::assertNothingSent();
});

test('running out of connections is told about after three checks, and ends quietly once it calms down', function () {
    $server = watchedServer();
    watchedDatabase($server);
    $owner = watchedOwner($server);

    expect(watchedJudge($server, [['up', 91, 100], ['up', 92, 100]])->trouble)->toBeNull();

    $engine = watchedJudge($server, [['up', 94, 100], ['full'], ['up', 85, 100]]);
    expect($engine->trouble)->toBe('crowded');
    Notification::assertSentToTimes($owner, EngineTroubleNotification::class, 1);
    Notification::assertSentTo($owner, EngineTroubleNotification::class, fn(EngineTroubleNotification $notification): bool => $notification->open === 94 && $notification->most === 100);

    expect(watchedJudge($server, [['up', 60, 100]])->trouble)->toBeNull();
    Notification::assertSentToTimes($owner, EngineTroubleNotification::class, 1);
    Notification::assertNotSentTo($owner, EngineRunningAgainNotification::class);
});

test('an engine that is full and then stops is told about as stopped', function () {
    $server = watchedServer();
    watchedDatabase($server);
    $owner = watchedOwner($server);

    expect(watchedJudge($server, [['full'], ['full'], ['full'], ['down'], ['down']])->trouble)->toBe('down');
    Notification::assertSentToTimes($owner, EngineTroubleNotification::class, 2);
});

test('one missed check is still nothing when the engine was short of connections before it', function () {
    $server = watchedServer();
    watchedDatabase($server);
    $owner = watchedOwner($server);

    expect(watchedJudge($server, [['full'], ['full'], ['full'], ['down'], ['up', 95, 100]])->trouble)->toBe('crowded');
    Notification::assertSentToTimes($owner, EngineTroubleNotification::class, 1);
});

test('a step that fails is tried again an hour later, not every minute', function () {
    $server = watchedServer();
    watchedDatabase($server);
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', "engine postgresql up 3 100\n")->respondToSequence('mkdir -p', [['No space left on device', 1], ['', 0]])->respondTo('mktemp', "/tmp/coresmith-upload-abc123\n");
    $connection = (new SSHConnection($server, $transport))->connect();
    $tries = fn(): int => count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'mkdir -p')));

    expect(fn() => app(EngineWatch::class)->check($connection))->toThrow(RuntimeException::class);
    app(EngineWatch::class)->check($connection);
    expect($tries())->toBe(1)->and(DatabaseEngine::query()->sole()->restarts_itself)->toBeFalse();

    $this->travel(61)->minutes();
    app(EngineWatch::class)->check($connection);
    expect($tries())->toBe(2)->and(DatabaseEngine::query()->sole()->restarts_itself)->toBeTrue();
});

test('an engine Coresmith is restarting is not judged', function () {
    $server = watchedServer();
    watchedDatabase($server);
    DatabaseEngine::factory()->for($server)->create(['wanted' => ['memory_mb' => 512, 'max_connections' => 100, 'suggested' => true]]);

    expect(watchedJudge($server, [['down'], ['down'], ['down']])->trouble)->toBeNull();
});

test('only the engines with databases on the server are asked', function (array $types, array $asked) {
    $server = watchedServer();

    foreach ($types as $index => [$type, $status]) {
        watchedDatabase($server, $type, ['name' => "db_{$index}", 'status' => $status]);
    }

    $transport = new FakeSSHTransport;
    app(EngineWatch::class)->check((new SSHConnection($server, $transport))->connect());

    expect(array_values(array_filter(['postgresql', 'mysql'], fn(string $engine): bool => str_contains(implode("\n", $transport->commands()), "engine {$engine} "))))->toBe($asked);
})->with([
    'none' => [[[DatabaseType::Redis, 'active'], [DatabaseType::Postgresql, 'creating']], []],
    'both' => [[[DatabaseType::Postgresql, 'active'], [DatabaseType::Mysql, 'active'], [DatabaseType::Mysql, 'active']], ['postgresql', 'mysql']],
]);

/**
 * @param  array<string, string>  $tools
 */
function watchedAsk(DatabaseType $type, array $tools): string
{
    $root = realpath(sys_get_temp_dir()) . '/csw-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($root);

    foreach (['sudo' => 'shift 2; exec "$@"', ...$tools] as $tool => $body) {
        File::put("{$root}/{$tool}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/{$tool}", 0755);
    }

    $server = watchedServer();
    watchedDatabase($server, $type);
    $transport = new FakeSSHTransport;
    app(EngineWatch::class)->check((new SSHConnection($server, $transport))->connect());

    $process = new Process(['bash', '-c', (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'engine '))], null, ['PATH' => "{$root}:" . getenv('PATH')]);
    $process->run();
    File::deleteDirectory($root);

    return trim($process->getOutput());
}

test('what each engine answers is told apart', function (DatabaseType $type, array $tools, string $said) {
    expect(watchedAsk($type, $tools))->toBe($said);
})->with([
    'PostgreSQL running' => [DatabaseType::Postgresql, ['psql' => 'echo "could not change directory" >&2; echo "engine postgresql up 14 100"'], 'engine postgresql up 14 100'],
    'PostgreSQL full' => [DatabaseType::Postgresql, ['psql' => 'echo "FATAL: sorry, too many clients already" >&2; exit 2', 'pg_isready' => 'exit 0'], 'engine postgresql full'],
    'PostgreSQL with only its reserved connections left' => [DatabaseType::Postgresql, ['psql' => 'echo "FATAL: remaining connection slots are reserved for roles with the SUPERUSER attribute" >&2; exit 2', 'pg_isready' => 'exit 0'], 'engine postgresql full'],
    'PostgreSQL stopped' => [DatabaseType::Postgresql, ['psql' => 'exit 2', 'pg_isready' => 'exit 2'], 'engine postgresql down'],
    'PostgreSQL going through its data after a crash' => [DatabaseType::Postgresql, ['psql' => 'echo "FATAL: the database system is starting up" >&2; exit 2', 'pg_isready' => 'exit 1'], 'engine postgresql down'],
    'PostgreSQL that turns Coresmith away' => [DatabaseType::Postgresql, ['psql' => 'echo "FATAL: Peer authentication failed for user postgres" >&2; exit 2', 'pg_isready' => 'exit 0'], ''],
    'MySQL running' => [DatabaseType::Mysql, ['mysql' => 'printf "Threads_connected\t9\nmost\t151\n"'], 'engine mysql up 9 151'],
    'MySQL full' => [DatabaseType::Mysql, ['mysql' => 'echo "ERROR 1040 (HY000): Too many connections" >&2; exit 1'], 'engine mysql full'],
    'MySQL stopped' => [DatabaseType::Mysql, ['mysql' => 'echo "ERROR 2002 (HY000): Can\'t connect" >&2; exit 1'], 'engine mysql down'],
    'MySQL that turns Coresmith away' => [DatabaseType::Mysql, ['mysql' => 'echo "ERROR 1045 (28000): Access denied for user root" >&2; exit 1'], ''],
]);

test('PostgreSQL that Coresmith set up starts again by itself after a crash, and is set up for it once', function (string $os, string $folder) {
    $server = watchedServer($os);
    watchedDatabase($server);
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', "engine postgresql up 3 100\n")->respondTo('mktemp', "/tmp/coresmith-upload-abc123\n");
    $connection = (new SSHConnection($server, $transport))->connect();

    app(EngineWatch::class)->check($connection);
    app(EngineWatch::class)->check($connection);

    expect(substr_count(implode("\n", $transport->commands()), 'systemctl daemon-reload'))->toBe(1)
        ->and(implode("\n", $transport->commands()))->toContain("{$folder}/coresmith.conf")
        ->and(implode("\n", $transport->uploads()))->toContain("Restart=on-failure\n")
        ->and(DatabaseEngine::query()->sole()->restarts_itself)->toBeTrue();
})->with([['ubuntu', '/etc/systemd/system/postgresql@.service.d'], ['rocky', '/etc/systemd/system/postgresql.service.d']]);

test("somebody else's PostgreSQL, or one that is stopped, is left as it is", function (bool $external, string $said) {
    $server = watchedServer();
    watchedDatabase($server, attributes: ['is_external' => $external]);
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', $said);

    app(EngineWatch::class)->check((new SSHConnection($server, $transport))->connect());

    expect(implode("\n", $transport->commands()))->not->toContain('daemon-reload');
})->with([[true, "engine postgresql up 3 100\n"], [false, "engine postgresql down\n"]]);

test('a stopped engine shows on its databases wherever they are listed', function () {
    Queue::fake();
    $server = watchedServer();
    $project = Project::factory()->for($server->team)->create();
    $app = Application::factory()->for($server)->for($server->team)->create(['project_id' => $project->getKey()]);
    $database = watchedDatabase($server, attributes: ['project_id' => $project->getKey()]);
    $app->databases()->attach($database);
    $mysql = watchedDatabase($server, DatabaseType::Mysql, ['name' => 'words', 'project_id' => $project->getKey()]);
    $owner = watchedOwner($server);
    watchedJudge($server, [['down'], ['down']]);
    $this->actingAs($owner);

    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('stopped.name', 'PostgreSQL')->where('stopped.can_start', true)->where('stopped.error', null)->where('database.status', 'down'));
    $this->get(route('servers.databases.show', [$server, $mysql]))->assertInertia(fn(AssertableInertia $page) => $page->where('stopped', null)->where('database.status', 'active'));
    $this->get(route('servers.databases.index', $server))->assertInertia(fn(AssertableInertia $page) => $page->where('databases.0.status', 'down')->where('databases.1.status', 'active'));
    $this->get(route('servers.applications.show', [$server, $app]))->assertInertia(fn(AssertableInertia $page) => $page->where('application.databases.0.status', 'down'));
    $this->get(route('projects.show', $project))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('databases.0.down', true)->where('databases.1.down', false)
        ->where('attention', fn($items): bool => collect($items)->contains(fn(array $item): bool => $item['subject'] === 'shop' && $item['summary'] === 'not running' && $item['severity'] === 'critical')));

    $explorer = app(ExplorerPresenter::class)->present($owner, $server->team);
    expect(array_column($explorer['projects'][0]['databases'], 'state', 'name'))->toBe(['shop' => ['key' => 'down', 'label' => 'Not running', 'tone' => 'destructive'], 'words' => ['key' => 'ready', 'label' => 'Ready', 'tone' => 'success']])
        ->and(array_column($explorer['projects'][0]['databases'], 'alert', 'name'))->toBe(['shop' => ['severity' => 'critical', 'summary' => 'not running'], 'words' => null])
        ->and($explorer['servers'][0]['alert'])->toBe(['severity' => 'critical', 'summary' => 'PostgreSQL stopped'])
        ->and($explorer['servers'][0]['state'])->toBe(['key' => 'engine_down', 'label' => 'PostgreSQL stopped', 'tone' => 'destructive'])
        ->and(collect($explorer['attention'])->firstWhere('subject', 'PostgreSQL on forge-01'))->toMatchArray(['severity' => 'critical', 'summary' => 'not running', 'href' => route('servers.databases.show', [$server, $database])]);
});

test('an engine short of connections needs attention without its databases reading as stopped', function () {
    $server = watchedServer();
    $database = watchedDatabase($server);
    $owner = watchedOwner($server);
    watchedJudge($server, [['up', 95, 100], ['up', 95, 100], ['up', 95, 100]]);

    $fleet = new FleetSnapshot($server->team, $owner);
    expect(collect($fleet->attention())->firstWhere('subject', 'PostgreSQL on forge-01'))->toMatchArray(['severity' => 'warning', 'summary' => 'almost out of connections', 'href' => route('servers.databases.show', [$server, $database])])
        ->and($fleet->stoppedEngines())->toBe([])
        ->and($fleet->concerns())->not->toHaveKey("server:{$server->getKey()}");
});

test("someone who can't see any of an engine's databases isn't told about it, and the email names only what they can see", function () {
    $server = watchedServer();
    $owner = watchedOwner($server);
    $developer = watchedOwner($server, TeamRole::Developer);
    $member = watchedOwner($server, TeamRole::Member);
    watchedDatabase($server, attributes: ['name' => 'diary', 'created_by' => $developer->getKey()]);
    $engine = watchedJudge($server, [['down'], ['down']]);

    expect((new FleetSnapshot($server->team, $member))->attention())->toBe([])
        ->and((new FleetSnapshot($server->team, $owner))->attention())->toHaveCount(1);

    watchedDatabase($server, attributes: ['name' => 'shop']);
    $mail = new EngineTroubleNotification($engine, DatabaseEngine::DOWN);
    expect((string) $mail->toMail($member)->render())->toContain('shop')->not->toContain('diary')
        ->and((string) $mail->toMail($owner)->render())->toContain('diary and shop');
});

test("trouble is forgotten once the engine's last database is gone", function () {
    $server = watchedServer();
    $database = watchedDatabase($server);
    $owner = watchedOwner($server);
    $engine = watchedJudge($server, [['down'], ['down']]);
    $database->delete();

    app(EngineWatch::class)->check((new SSHConnection($server, new FakeSSHTransport))->connect());

    expect($engine->refresh()->only(['trouble', 'trouble_since', 'last_check', 'bad_checks']))->toBe(['trouble' => null, 'trouble_since' => null, 'last_check' => null, 'bad_checks' => 0]);
    Notification::assertNotSentTo($owner, EngineRunningAgainNotification::class);
});

test('someone who may change the server starts it again', function () {
    Queue::fake();
    $server = watchedServer();
    $database = watchedDatabase($server);
    $owner = watchedOwner($server);
    $engine = DatabaseEngine::factory()->for($server)->create(['start_error' => 'It did not start before.']);

    $this->actingAs($owner)->post(route('servers.databases.engine.start', [$server, $database]))->assertSessionHas('success', 'Starting PostgreSQL.');

    expect($engine->refresh()->start_error)->toBeNull()
        ->and(Activity::query()->where('description', 'engine_started')->sole()->causer_id)->toBe($owner->id);
    Queue::assertPushed(StartEngine::class, fn(StartEngine $job): bool => $job->engine->is($engine));

    $this->actingAs(watchedOwner($server, TeamRole::Member))->post(route('servers.databases.engine.start', [$server, $database]))->assertForbidden();
    $external = watchedDatabase($server, attributes: ['name' => 'other', 'is_external' => true]);
    $this->actingAs($owner)->post(route('servers.databases.engine.start', [$server, $external]))->assertNotFound();
});

test('starting it says so when it runs, and why when it does not', function (string $output, int $exit, ?string $error, ?string $trouble) {
    $server = watchedServer();
    watchedDatabase($server);
    $engine = DatabaseEngine::factory()->for($server)->create(['trouble' => 'down', 'trouble_since' => now(), 'bad_checks' => 4, 'restarts_itself' => true]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl start', $output, $exit)->respondTo('engine postgresql', "engine postgresql up 1 100\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    StartEngine::dispatchSync($engine);

    expect($engine->refresh()->start_error)->toBe($error)
        ->and($engine->trouble)->toBe($trouble);
})->with([
    'it runs' => ['', 0, null, null],
    'it says why not' => ["coresmith-engine: FATAL:  could not write lock file \"postmaster.pid\": No space left on device\n", 3, 'PostgreSQL didn\'t start on forge-01. It said: could not write lock file "postmaster.pid": No space left on device', 'down'],
    'it says nothing' => ["coresmith-engine: refused\n", 3, "PostgreSQL didn't start on forge-01. Read its log to see why.", 'down'],
    'it says it the way MySQL does' => ["coresmith-engine: [ERROR] [MY-000067] [Server] unknown variable 'pool=banana'.\n", 3, "PostgreSQL didn't start on forge-01. It said: unknown variable 'pool=banana'.", 'down'],
    'it is still going through its data' => ["coresmith-engine: starting\n", 4, 'PostgreSQL is still starting on forge-01. After a crash, that can take a few minutes for a big database.', 'down'],
]);

test("starting MySQL also enables it, so one a failed change kept from starting by itself comes back at boot, and PostgreSQL's start is left as it was", function (DatabaseType $type, bool $enables) {
    $root = sys_get_temp_dir() . '/coresmith-start-' . Str::lower(Str::random(8));
    mkdir("{$root}/bin", 0777, true);
    foreach (['systemctl' => "echo \"\$*\" >> {$root}/calls", 'flock' => 'exit 0', 'mysqladmin' => 'exit 0', 'pg_isready' => 'exit 0'] as $tool => $body) {
        file_put_contents("{$root}/bin/{$tool}", "#!/bin/sh\n{$body}\n");
        chmod("{$root}/bin/{$tool}", 0755);
    }
    $transport = new FakeSSHTransport;
    app(EngineTuner::class)->start((new SSHConnection(watchedServer(), $transport))->connect(), $type);
    $command = str_replace(DatabaseManager::LOCK, "{$root}/lock", (string) preg_replace('/^sudo /', '', $transport->commands()[0]));

    exec('PATH=' . escapeshellarg("{$root}/bin:" . getenv('PATH')) . ' ' . $command . ' 2>&1', $said, $code);
    $calls = (string) file_get_contents("{$root}/calls");
    exec('rm -rf ' . escapeshellarg($root));

    expect($code)->toBe(0, implode("\n", $said))->and(str_contains($calls, 'enable --quiet'))->toBe($enables)->and($calls)->toContain('start --no-block');
})->with(['MySQL' => [DatabaseType::Mysql, true], 'PostgreSQL' => [DatabaseType::Postgresql, false]]);
