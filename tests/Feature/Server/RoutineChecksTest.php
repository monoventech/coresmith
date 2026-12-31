<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Exceptions\SSHCommandTimedOut;
use App\Jobs\CheckRemoteHeads;
use App\Jobs\CollectServerMetrics;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Services\Database\EngineWatch;
use App\Services\Database\MysqlOracle;
use App\Services\Database\Pool\PoolServer;
use App\Services\Deployment\CrontabBuilder;
use App\Services\Server\MetricsCollector;
use App\Services\Server\ProcessStates;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Terminal\ServerFingerprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    Notification::fake();
    Queue::fake();
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

/**
 * @return list<string>
 */
function routineChecksRecorded(): array
{
    return Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->orderBy('id')->get()
        ->map(fn(Activity $activity): string => (string) $activity->properties['command'])
        ->all();
}

function routineChecksServer(): Server
{
    return Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_user' => 'root']);
}

function routineChecksDatabase(Server $server, DatabaseType $type, string $name): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

test('a command run as a routine check leaves nothing in the activity log, whether it finishes, reads stdin or times out', function () {
    $transport = (new FakeSSHTransport)->timeOutOn('sleep 9999');
    $connection = (new SSHConnection(routineChecksServer(), $transport))->connect();

    $connection->execute('uptime', record: false);
    $connection->executeWithInput('redis-cli -p 6380 --no-auth-warning INFO', "AUTH secret\n", record: false);

    expect(fn() => $connection->execute('sleep 9999', record: false))->toThrow(SSHCommandTimedOut::class);

    $connection->execute('systemctl restart coresmith-app-shop-web');

    expect($transport->commands())->toContain('uptime')
        ->and(routineChecksRecorded())->toBe(['systemctl restart coresmith-app-shop-web']);
});

test("the minute's checks of a server only read it, so the audit log keeps only the day's one change among them", function () {
    $server = routineChecksServer();
    Application::factory()->for($server->team)->for($server)->create([
        'slug' => 'shop',
        'system_user' => 'coresmith-app-shop',
        'type' => ApplicationType::Php,
        'cron_jobs' => [['schedule' => '* * * * *', 'command' => 'php artisan schedule:run']],
        'current_release' => '20261019-120000',
        'power_state' => PowerState::Active,
        'idle_timeout_minutes' => 30,
    ]);
    Service::factory()->for($server)->for($server->team)->create(['slug' => 'price-bot', 'name' => 'price-bot', 'system_user' => Service::USER_PREFIX . 'price-bot']);
    $postgres = routineChecksDatabase($server, DatabaseType::Postgresql, 'shop');
    routineChecksDatabase($server, DatabaseType::Mysql, 'blog');
    routineChecksDatabase($server, DatabaseType::Redis, 'cache');
    DatabasePool::factory()->for($postgres, 'database')->create();

    foreach ([DatabaseType::Postgresql, DatabaseType::Mysql] as $type) {
        DatabaseEngine::of($server, $type)->forceFill(['isolated' => true, 'restarts_itself' => true])->save();
    }

    $transport = (new FakeSSHTransport)
        ->respondTo('top -bn1', "cpu=12.5\nmemory=48.2\ndisk=61\nload=0.42,0.51,0.60\n")
        ->respondTo(MetricsCollector::ACCESS_LOG, "7 500\n")
        ->respondTo('engine postgresql', "engine postgresql up 3 100 17.2\nengine mysql up 2 151 8.4.3\n")
        ->respondTo('pg_isready', "coresmith-pool: up\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new CollectServerMetrics($server), 'handle']);

    $ran = implode("\n", $transport->commands());

    foreach (['top -bn1', 'lscpu', MetricsCollector::ACCESS_LOG, 'oom-kill', CrontabBuilder::RECORDS, 'systemctl show --property=' . ProcessStates::PROPERTIES . ' ', 'systemctl show --property=' . ProcessStates::PROPERTIES . ',Job', 'engine postgresql', 'pg_isready', 'pg_stat_database', 'Innodb_buffer_pool_reads', 'redis-cli'] as $check) {
        expect($ran)->toContain($check);
    }

    expect(routineChecksRecorded())->toBe([MysqlOracle::refreshKey()]);
});

test('a check that has to change the server still records the change, and only the change', function () {
    $server = routineChecksServer();
    routineChecksDatabase($server, DatabaseType::Postgresql, 'shop');
    DatabaseEngine::of($server, DatabaseType::Postgresql)->forceFill(['isolated' => true])->save();
    $transport = (new FakeSSHTransport)->respondTo('engine postgresql', "engine postgresql up 3 100\n");

    app(EngineWatch::class)->check((new SSHConnection($server, $transport))->connect());

    expect(routineChecksRecorded())->toBe([
        "mkdir -p '/etc/systemd/system/postgresql@.service.d'",
        "sftp put '/etc/systemd/system/postgresql@.service.d/coresmith.conf'",
        "chmod 644 '/etc/systemd/system/postgresql@.service.d/coresmith.conf' && systemctl daemon-reload",
    ]);
});

test("an app's branch check leaves nothing in the activity log, poll key and all", function () {
    $server = routineChecksServer();
    $application = Application::factory()->for($server->team)->for($server)->create([
        'slug' => 'my-app',
        'repository_url' => 'git@github.com:monoven/site.git',
        'repository_branch' => 'main',
        'quick_deploy' => true,
        'current_release' => '20261001-120000',
    ]);
    $transport = (new FakeSSHTransport)->respondTo('git ls-remote', str_repeat('c', 40) . "\trefs/heads/main\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new CheckRemoteHeads($server, [$application->id]), 'handle']);

    expect(implode("\n", $transport->commands()))->toContain('git ls-remote')->toContain("rm -f '/etc/coresmith/deploy-keys/my-app.poll'")
        ->and($transport->uploads())->toHaveKey('/etc/coresmith/deploy-keys/my-app.poll')
        ->and(routineChecksRecorded())->toBe([]);
});

test("the terminal's change check leaves out the deploy keys, which branch checks write and remove without a record", function () {
    $root = sys_get_temp_dir() . '/coresmith-fingerprint-' . getmypid();
    @mkdir($root . '/deploy-keys', 0700, true);
    @mkdir($root . '/env', 0700, true);
    file_put_contents($root . '/deploy-keys/my-app.poll', 'key');
    file_put_contents($root . '/deploy-keys/known_hosts', 'github.com ssh-ed25519 AAAA');
    file_put_contents($root . '/env/shop.env', 'APP_ENV=production');
    $settings = collect(explode("\n", app(ServerFingerprint::class)->script(routineChecksServer())))->first(fn(string $line): bool => str_contains($line, 'settings:'));

    $process = Process::fromShellCommandline(str_replace(['/etc/coresmith/deploy-keys', '/etc/coresmith'], [$root . '/deploy-keys', $root], (string) $settings));
    $process->run();
    array_map(unlink(...), [$root . '/deploy-keys/my-app.poll', $root . '/deploy-keys/known_hosts', $root . '/env/shop.env']);
    array_map(rmdir(...), [$root . '/deploy-keys', $root . '/env', $root]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(array_keys(ServerFingerprint::parse($process->getOutput())))->toBe(["settings:{$root}/env/shop.env"]);
});

test('a file uploaded during a routine check leaves nothing in the activity log, whoever Coresmith signs in as', function (string $user) {
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'ssh_user' => $user]);
    $transport = (new FakeSSHTransport)->respondTo('mktemp', "/tmp/coresmith-upload.AbCdEfGhIj\n");

    (new SSHConnection($server, $transport))->connect()->uploadContent("pieces\n", '/var/coresmith/history/send.conf', record: false);

    expect(array_values($transport->uploads()))->toBe(["pieces\n"])
        ->and(routineChecksRecorded())->toBe([]);
})->with(['root' => 'root', 'another user' => 'coresmith']);

test('a pool whose program was replaced is restarted in a command the audit log keeps, while the look before it is not kept', function () {
    $transport = (new FakeSSHTransport)->respondToSequence('pg_isready', [["coresmith-pool: outdated\ncoresmith-pool: up\n", 0], ["coresmith-pool: up\n", 0]]);

    $runs = app(PoolServer::class)->runs((new SSHConnection(routineChecksServer(), $transport))->connect());

    expect($runs)->toBeTrue()
        ->and(array_values(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'pg_isready'))))->toHaveCount(2)
        ->and(routineChecksRecorded())->toHaveCount(1)
        ->and(routineChecksRecorded()[0])->toContain('systemctl restart "$unit"')->not->toContain('say outdated');
});
