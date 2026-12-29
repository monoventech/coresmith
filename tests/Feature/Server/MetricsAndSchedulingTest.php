<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Enums\ServerStatus;
use App\Events\DeploymentFailed;
use App\Jobs\CollectServerMetrics;
use App\Jobs\DetectStaleDeployments;
use App\Jobs\WakeApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Services\Monitors\AppAnswers;
use App\Services\Server\MetricsCollector;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Tunnel\EdgeRedirects;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

const PROBE_OUTPUT = "cpu=12.5\nmemory=48.2\ndisk=61\nload=0.42,0.51,0.60\n";

function metricsConnection(FakeSSHTransport $transport, array $serverAttributes = []): SSHConnection
{
    $server = Server::factory()->create(array_merge([
        'host_key_fingerprint' => null,
        'os_name' => 'ubuntu',
        'status' => ServerStatus::Active,
    ], $serverAttributes));

    return (new SSHConnection($server, $transport))->connect();
}

test('a probe is parsed into a metric row', function () {
    $connection = metricsConnection((new FakeSSHTransport)->respondTo('top -bn1', PROBE_OUTPUT, 0));

    $metric = (new MetricsCollector)->collect($connection);

    expect($metric->cpu_percent)->toBe(12.5)
        ->and($metric->memory_percent)->toBe(48.2)
        ->and($metric->disk_percent)->toBe(61.0)
        ->and($metric->load_1m)->toBe(0.42)
        ->and($metric->load_15m)->toBe(0.6)
        ->and(ServerMetric::count())->toBe(1);
});

test('a reading keeps the amounts behind its percentages: memory and disk used, free and in all', function () {
    $connection = metricsConnection((new FakeSSHTransport)->respondTo('top -bn1', PROBE_OUTPUT . "memory_mb=1637,27833\ndisk_kb=957349888,16777216,893386752\n", 0));

    $metric = (new MetricsCollector)->collect($connection);

    expect($metric->fresh()->only(['memory_used_mb', 'memory_total_mb', 'disk_used_mb', 'disk_free_mb', 'disk_total_mb']))->toBe([
        'memory_used_mb' => 1637,
        'memory_total_mb' => 27833,
        'disk_used_mb' => 16384,
        'disk_free_mb' => 872448,
        'disk_total_mb' => 934912,
    ]);
});

test('the processor, the system name and the memory installed are read when a server has none, and not again within the day', function () {
    $transport = (new FakeSSHTransport)
        ->respondTo('top -bn1', PROBE_OUTPUT, 0)
        ->respondTo('lscpu', "cpu_model=AMD Ryzen 7 6800H with Radeon Graphics\ncpu_cores=8\nos=Ubuntu 24.04.5 LTS\ninstalled_mb=32768\n", 0);
    $connection = metricsConnection($transport, ['meta' => ['cpu_cores' => 16, 'memory_mb' => 27833]]);

    (new MetricsCollector)->collect($connection);
    (new MetricsCollector)->collect($connection);

    expect($connection->server()->fresh()->meta)->toMatchArray([
        'cpu_cores' => 16,
        'memory_mb' => 27833,
        'cpu_model' => 'AMD Ryzen 7 6800H with Radeon Graphics',
        'cpu_physical_cores' => 8,
        'os_pretty' => 'Ubuntu 24.04.5 LTS',
        'memory_installed_mb' => 32768,
    ])
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'lscpu'))->count())->toBe(1);
});

test('a probe that returns nothing still records zeroes rather than failing', function () {
    $connection = metricsConnection((new FakeSSHTransport)->respondTo('top -bn1', '', 0));

    expect((new MetricsCollector)->collect($connection)->cpu_percent)->toBe(0.0);
});

test("Coresmith's own tunnel and uptime checks aren't read as visits, so they never wake an app or keep it awake", function () {
    $transport = new FakeSSHTransport;
    (new MetricsCollector)->recentHosts(metricsConnection($transport));
    $command = (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, MetricsCollector::ACCESS_LOG));
    $log = tempnam(sys_get_temp_dir(), 'coresmith-access');
    file_put_contents($log, json_encode(['request' => ['host' => 'app.example.com', 'headers' => ['User-Agent' => [EdgeRedirects::AGENT]]]]) . "\n" . json_encode(['request' => ['host' => 'checked.example.com', 'headers' => ['User-Agent' => [AppAnswers::USER_AGENT]]]]) . "\n" . json_encode(['request' => ['host' => 'other.example.com', 'headers' => ['User-Agent' => ['Mozilla/5.0']]]]) . "\n");

    $process = Process::fromShellCommandline(str_replace(escapeshellarg(MetricsCollector::ACCESS_LOG), escapeshellarg($log), $command));
    $process->run();
    unlink($log);

    expect(array_slice(explode("\n", trim($process->getOutput())), 1))->toBe(['other.example.com']);
});

test('traffic to a sleeping app queues a wake', function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)
        ->respondTo('top -bn1', PROBE_OUTPUT, 0)
        ->respondTo('access.log', "app.example.com\nother.example.com\n", 0);
    $connection = metricsConnection($transport);

    Application::factory()->for($connection->server())->for($connection->server()->team)->create([
        'domain' => 'app.example.com',
        'power_state' => PowerState::Sleeping,
    ]);

    (new MetricsCollector)->recordTraffic($connection);

    Queue::assertPushed(WakeApplication::class);
});

test('no traffic leaves a sleeping app asleep', function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('access.log', "someone-else.example.com\n", 0);
    $connection = metricsConnection($transport);

    Application::factory()->for($connection->server())->for($connection->server()->team)->create([
        'domain' => 'app.example.com',
        'power_state' => PowerState::Sleeping,
    ]);

    (new MetricsCollector)->recordTraffic($connection);

    Queue::assertNotPushed(WakeApplication::class);
});

test('an active app is never woken', function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('access.log', "app.example.com\n", 0);
    $connection = metricsConnection($transport);

    Application::factory()->for($connection->server())->for($connection->server()->team)->create([
        'domain' => 'app.example.com',
        'power_state' => PowerState::Active,
    ]);

    (new MetricsCollector)->recordTraffic($connection);

    Queue::assertNotPushed(WakeApplication::class);
});

test('an additional domain also wakes the app', function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('access.log', "www.example.com\n", 0);
    $connection = metricsConnection($transport);

    Application::factory()->for($connection->server())->for($connection->server()->team)->create([
        'domain' => 'app.example.com',
        'additional_domains' => ['www.example.com'],
        'power_state' => PowerState::Sleeping,
    ]);

    (new MetricsCollector)->recordTraffic($connection);

    Queue::assertPushed(WakeApplication::class);
});

test('metrics are not collected from a server that is not active', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Pending, 'host_key_fingerprint' => null]);
    $transport = new FakeSSHTransport;

    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new CollectServerMetrics($server), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($transport->commands())->toBe([])->and(ServerMetric::count())->toBe(0);
});

test('a deployment stuck running is failed and its lock released', function () {
    Event::fake([DeploymentFailed::class]);
    $application = Application::factory()->create();
    $deployment = Deployment::factory()->for($application)->create([
        'status' => DeploymentStatus::Running,
        'started_at' => now()->subMinutes(30),
    ]);

    Cache::lock('deploy:' . $application->getKey(), 600)->get();

    (new DetectStaleDeployments)->handle();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->log)->toContain('No progress was reported')
        ->and(Cache::lock('deploy:' . $application->getKey(), 600)->get())->toBeTrue();

    Event::assertDispatched(DeploymentFailed::class);
});

test('a deployment still inside the window is left alone', function () {
    $deployment = Deployment::factory()->create([
        'status' => DeploymentStatus::Running,
        'started_at' => now()->subMinutes(2),
    ]);

    (new DetectStaleDeployments)->handle();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Running);
});

test('the schedule registers metric collection, sleeping and stale detection', function (string $name) {
    $names = collect(app(Schedule::class)->events())
        ->map(fn($event) => $event->description)
        ->all();

    expect($names)->toContain($name);
})->with(['coresmith:collect-metrics', 'coresmith:sleep-idle-apps', 'coresmith:detect-stale-deployments']);

function metricsTrafficLine(string $host): string
{
    return json_encode(['request' => ['host' => $host, 'headers' => ['User-Agent' => ['Mozilla/5.0']]]]) . "\n";
}

/**
 * @return list<string>
 */
function metricsTrafficPass(FakeSSHTransport $transport, SSHConnection $connection, string $log): array
{
    $transport->onCommand(MetricsCollector::ACCESS_LOG, function () use ($transport, $log): void {
        $command = (string) collect($transport->commands())->last();
        $process = Process::fromShellCommandline(str_replace(escapeshellarg(MetricsCollector::ACCESS_LOG), escapeshellarg($log), $command));
        $process->run();
        $transport->respondTo(MetricsCollector::ACCESS_LOG, $process->getOutput());
    });

    return (new MetricsCollector)->recentHosts($connection);
}

test('each traffic pass reads the access log from where the last one stopped, and from the start once it was rotated', function () {
    $transport = new FakeSSHTransport;
    $connection = metricsConnection($transport);
    $log = tempnam(sys_get_temp_dir(), 'coresmith-access');
    file_put_contents($log, metricsTrafficLine('first.example.com') . metricsTrafficLine('also.example.com'));

    $first = metricsTrafficPass($transport, $connection, $log);
    file_put_contents($log, metricsTrafficLine('second.example.com'), FILE_APPEND);
    $second = metricsTrafficPass($transport, $connection, $log);
    $quiet = metricsTrafficPass($transport, $connection, $log);
    file_put_contents($log, metricsTrafficLine('truncated.example.com'));
    $truncated = metricsTrafficPass($transport, $connection, $log);
    rename($log, "{$log}.1");
    file_put_contents($log, metricsTrafficLine('replaced.example.com') . str_repeat(metricsTrafficLine('filler.example.com'), 20));
    $replaced = metricsTrafficPass($transport, $connection, $log);
    unlink($log);
    unlink("{$log}.1");

    expect([$first, $second, $quiet, $truncated, $replaced])->toBe([['also.example.com', 'first.example.com'], ['second.example.com'], [], ['truncated.example.com'], ['filler.example.com', 'replaced.example.com']]);
});

test('a traffic pass that finds more new log than it reads skips to the newest part', function () {
    $transport = new FakeSSHTransport;
    $connection = metricsConnection($transport);
    $log = tempnam(sys_get_temp_dir(), 'coresmith-access');
    file_put_contents($log, metricsTrafficLine('first.example.com'));

    metricsTrafficPass($transport, $connection, $log);
    $filler = metricsTrafficLine('filler.example.com');
    file_put_contents($log, metricsTrafficLine('stale.example.com') . str_repeat($filler, intdiv(MetricsCollector::TRAFFIC_BYTES, strlen($filler)) + 10) . metricsTrafficLine('fresh.example.com'), FILE_APPEND);
    $behind = metricsTrafficPass($transport, $connection, $log);
    $caught = metricsTrafficPass($transport, $connection, $log);
    unlink($log);

    expect([$behind, $caught])->toBe([['filler.example.com', 'fresh.example.com'], []]);
});

test('a visit to an app that may sleep starts its idle clock again, and an app that may not sleep keeps none', function () {
    $transport = (new FakeSSHTransport)->respondTo('access.log', "7 500\nsleepy.example.com\nawake.example.com\n");
    $connection = metricsConnection($transport);
    $sleepy = Application::factory()->for($connection->server())->for($connection->server()->team)->create(['domain' => 'sleepy.example.com', 'power_state' => PowerState::Active, 'idle_timeout_minutes' => 30, 'last_request_at' => now()->subMinutes(20)]);
    $awake = Application::factory()->for($connection->server())->for($connection->server()->team)->create(['domain' => 'awake.example.com', 'power_state' => PowerState::Active]);

    (new MetricsCollector)->recordTraffic($connection);

    expect($sleepy->fresh()->last_request_at?->diffInSeconds(now(), true))->toBeLessThan(5)
        ->and($awake->fresh()->last_request_at)->toBeNull();
});

test("a visit through an app's tailnet or preview address counts, and the same port counts for nothing on an app without one", function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('access.log', "7 500\n100.101.102.103:20009\n192.0.2.10:20010\n192.0.2.10:20011\n");
    $connection = metricsConnection($transport);
    $make = fn(array $attributes): Application => Application::factory()->for($connection->server())->for($connection->server()->team)->create(['domain' => null, 'additional_domains' => null, ...$attributes]);
    $make(['base_port' => 8090, 'tailnet' => true, 'power_state' => PowerState::Sleeping, 'idle_timeout_minutes' => 30]);
    $preview = $make(['base_port' => 8100, 'preview' => true, 'power_state' => PowerState::Active, 'idle_timeout_minutes' => 30, 'last_request_at' => now()->subMinutes(20)]);
    $plain = $make(['base_port' => 8110, 'power_state' => PowerState::Active, 'idle_timeout_minutes' => 30, 'last_request_at' => now()->subMinutes(20)]);

    (new MetricsCollector)->recordTraffic($connection);

    Queue::assertPushed(WakeApplication::class, 1);
    expect($preview->fresh()->last_request_at?->diffInSeconds(now(), true))->toBeLessThan(5)
        ->and($plain->fresh()->last_request_at?->diffInMinutes(now(), true))->toBeGreaterThan(19);
});

test('the access log is read with sudo, since it belongs to the web server and a server may be reached as another user', function () {
    $transport = new FakeSSHTransport;

    (new MetricsCollector)->recentHosts(metricsConnection($transport, ['ssh_user' => 'deploy']));

    expect(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, MetricsCollector::ACCESS_LOG)))->toStartWith('sudo ');
});

test("a visit to one of a wildcard domain's names counts for its app, and a deeper or unrelated name doesn't", function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('access.log', "7 500\ntenant.example.com\n");
    $connection = metricsConnection($transport);
    $make = fn(string $domain): Application => Application::factory()->for($connection->server())->for($connection->server()->team)->create(['domain' => $domain, 'additional_domains' => null, 'power_state' => PowerState::Active, 'idle_timeout_minutes' => 30, 'last_request_at' => now()->subMinutes(20)]);
    $wildcard = $make('*.example.com');
    $deeper = $make('*.deep.example.com');
    $other = $make('*.example.org');

    (new MetricsCollector)->recordTraffic($connection);

    expect($wildcard->fresh()->last_request_at?->diffInSeconds(now(), true))->toBeLessThan(5)
        ->and($deeper->fresh()->last_request_at?->diffInMinutes(now(), true))->toBeGreaterThan(19)
        ->and($other->fresh()->last_request_at?->diffInMinutes(now(), true))->toBeGreaterThan(19);
});
