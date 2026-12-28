<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\Server;
use App\Services\Server\MetricsCollector;
use App\Services\Server\OomKillReader;
use App\Services\SSH\SSHConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

function sinceTimestamp(string $command): int
{
    preg_match("/--since '@(\d+)'/", $command, $matches);

    return (int) ($matches[1] ?? 0);
}

function oomLine(string $unit, string $message, int $secondsAgo = 30): string
{
    return json_encode([
        'UNIT' => $unit,
        'MESSAGE' => $message,
        '__REALTIME_TIMESTAMP' => (string) (now()->subSeconds($secondsAgo)->getTimestamp() * 1000000),
    ], JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00'));
});

test('journal lines about coresmith units killed for memory are read, anything else is ignored', function () {
    $output = implode("\n", [
        oomLine('coresmith-app-shop-queue-worker.service', 'coresmith-app-shop-queue-worker.service: A process of this unit has been killed by the OOM killer.'),
        oomLine('nginx.service', 'nginx.service: A process of this unit has been killed by the OOM killer.'),
        oomLine('coresmith-app-shop-web.service', 'coresmith-app-shop-web.service: Scheduled restart job, restart counter is at 2.'),
        '{not json',
    ]);

    $kills = (new OomKillReader)->parse($output);

    expect($kills)->toHaveCount(1)
        ->and($kills[0]['unit'])->toBe('coresmith-app-shop-queue-worker')
        ->and($kills[0]['at']->toIso8601String())->toBe('2026-09-14T09:59:30+00:00');
});

test('a kill is logged once against the app it belongs to, with its process and memory limit', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $shop = Application::factory()->for($server)->create(['slug' => 'shop', 'app_size' => 'medium']);
    Application::factory()->for($server)->create(['slug' => 'shop-admin']);
    $line = oomLine('coresmith-app-shop-admin-web.service', 'coresmith-app-shop-admin-web.service: A process of this unit has been killed by the OOM killer.')
        . "\n" . oomLine('coresmith-app-shop-web.service', 'coresmith-app-shop-web.service: A process of this unit has been killed by the OOM killer.', 50);
    $transport = (new FakeSSHTransport)->respondTo('journalctl --since', $line);
    $connection = (new SSHConnection($server, $transport))->connect();

    app(MetricsCollector::class)->recordOomKills($connection);
    app(MetricsCollector::class)->recordOomKills($connection);

    $kills = Activity::query()->where('description', 'app_oom_killed')->get();

    expect($kills)->toHaveCount(2)
        ->and($kills->firstWhere('subject_id', $shop->id)->properties->toArray())->toBeInAnyKeyOrder(['process' => 'web', 'at' => '2026-09-14T09:59:10+00:00', 'limit_mb' => 512])
        ->and($kills->where('subject_id', '!=', $shop->id)->first()->properties['process'])->toBe('web');
});

test('the journal is read from where the last pass stopped', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    app(MetricsCollector::class)->recordOomKills($connection);
    $this->travel(1)->minutes();
    app(MetricsCollector::class)->recordOomKills($connection);

    $sinces = array_values(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'journalctl --since')));

    expect($sinces[0])->toContain("--since '@" . CarbonImmutable::parse('2026-09-14 09:58:00')->getTimestamp() . "'")
        ->and(sinceTimestamp($sinces[1]))->toBeLessThanOrEqual(CarbonImmutable::parse('2026-09-14 10:00:00')->getTimestamp());
});

test('a cursor in the future still reads the last lookback window', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    Cache::put('oom-since:' . $server->getKey(), now()->addHour()->getTimestamp(), now()->addDay());

    app(MetricsCollector::class)->recordOomKills($connection);

    $sinces = array_values(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'journalctl --since')));

    expect(sinceTimestamp($sinces[0]))->toBe(now()->subSeconds(OomKillReader::LOOKBACK_SECONDS)->getTimestamp());
});

test('a pass further apart than the lookback still reads from the cursor, not just the last two minutes', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    app(MetricsCollector::class)->recordOomKills($connection);
    $stopped = now()->getTimestamp();

    $this->travel(5)->minutes();
    app(MetricsCollector::class)->recordOomKills($connection);

    $sinces = array_values(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'journalctl --since')));

    expect(sinceTimestamp($sinces[1]))->toBe($stopped)
        ->and(sinceTimestamp($sinces[1]))->toBeLessThan(now()->subSeconds(OomKillReader::LOOKBACK_SECONDS)->getTimestamp());
});

test('the journal is read for the app units systemd knows, by name, because a unit pattern makes journalctl walk every unit it has ever logged', function (string $listed, string $services, array $expected, bool $read) {
    $directory = sys_get_temp_dir() . '/coresmith oom ' . Str::random(12);
    File::ensureDirectoryExists($directory);

    try {
        foreach ([
            'systemctl' => 'case "$*" in "list-units coresmith-app-* --all --plain --no-legend") printf "%b" "$LISTED" ;; "list-units coresmith-svc-* --all --plain --no-legend") printf "%b" "$SERVICES" ;; *) echo "systemctl $*" >&2; exit 1 ;; esac',
            'journalctl' => 'echo "$*" >> "$LOG"; echo \'{"MESSAGE":"oom-kill","UNIT":"coresmith-app-shop-fpm.service"}\'',
        ] as $name => $body) {
            File::put("{$directory}/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$directory}/{$name}", 0755);
        }

        $transport = new FakeSSHTransport;
        $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
        (new OomKillReader)->read((new SSHConnection($server, $transport))->connect(), now()->subMinutes(2));
        $command = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'journalctl'));
        $process = new Process(['bash', '-c', 'bash -c ' . escapeshellarg((string) $command)], null, ['PATH' => "{$directory}:" . getenv('PATH'), 'LISTED' => $listed, 'SERVICES' => $services, 'LOG' => "{$directory}/log"]);
        $process->run();
        $log = File::exists("{$directory}/log") ? explode("\n", trim(File::get("{$directory}/log"))) : [];

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($command)->not->toContain("'coresmith-app-*' 2>/dev/null | grep")
            ->and(str_contains($process->getOutput(), 'oom-kill'))->toBe($read)
            ->and(array_map(fn(string $line): string => trim(substr($line, strpos($line, '-o json') + 7)), $log))->toBe($expected);
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'two app units' => ['coresmith-app-shop-fpm.service loaded active running PHP\\ncoresmith-app-shop-queue.service loaded inactive dead Queue\\n', '', ['-u coresmith-app-shop-fpm.service -u coresmith-app-shop-queue.service'], true],
    'a service, of which only what systemd says is read' => ['', 'coresmith-svc-bot.service loaded active running Bot\\n', ['-u coresmith-svc-bot.service _PID=1'], true],
    'nothing yet' => ['', '', [], false],
]);

test('words that only contain oom, and units named after it, are not kills', function (string $message, int $kills) {
    $line = json_encode(['MESSAGE' => $message, 'UNIT' => 'coresmith-svc-zoom.service', '__REALTIME_TIMESTAMP' => '1796083200000000']);

    expect((new OomKillReader)->parse((string) $line))->toHaveCount($kills);
})->with([
    'a chat room' => ['Ada joined room 12', 0],
    'a unit called zoom' => ['coresmith-svc-zoom.service: Main process exited, code=exited, status=1/FAILURE', 0],
    'a kill' => ['coresmith-svc-zoom.service: A process of this unit has been killed by the OOM killer.', 1],
    'the result of one' => ["coresmith-svc-zoom.service: Failed with result 'oom-kill'.", 1],
]);

test('a killed Encore worker is logged under its own name', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    Application::factory()->for($server)->create(['slug' => 'orders', 'processes' => [['name' => 'orderreconciler', 'command' => 'bin/orderreconciler', 'encore_worker' => 'order-reconciler']]]);
    $transport = (new FakeSSHTransport)->respondTo('journalctl --since', oomLine('coresmith-app-orders-orderreconciler.service', 'coresmith-app-orders-orderreconciler.service: A process of this unit has been killed by the OOM killer.'));
    $connection = (new SSHConnection($server, $transport))->connect();

    app(MetricsCollector::class)->recordOomKills($connection);

    expect(Activity::query()->where('description', 'app_oom_killed')->sole()->properties['process'])->toBe('order-reconciler');
});
