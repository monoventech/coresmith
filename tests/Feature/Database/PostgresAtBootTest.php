<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\StartPostgresAtBoot;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Services\Database\PostgresAtBoot;
use App\Services\Database\Replica\PostgresReplicaScripts;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSSHTransport;

const START_CONF = <<<'CONF'
    # Automatic startup configuration
    #   auto: automatically start the cluster
    #   manual: manual startup with pg_ctlcluster/postgresql@.service only
    #   disabled: refuse to start cluster
    # See pg_createcluster(1) for details. When running from systemd,
    # invoke 'systemctl daemon-reload' after editing this file.

    auto

    CONF;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/postgres-at-boot-' . Str::lower(Str::random(8));
    mkdir("{$this->root}/bin", 0o700, true);
    file_put_contents("{$this->root}/bin/systemctl", "#!/bin/bash\necho \"\$*\" >> {$this->root}/systemctl\ncase \"\$*\" in *ActiveEnterTimestamp*) cat {$this->root}/ran 2> /dev/null ;; esac\nexit 0\n");
    chmod("{$this->root}/bin/systemctl", 0o755);
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

function startConf(string $version, ?string $content = null): string
{
    $file = test()->root . "/{$version}/main/start.conf";

    if ($content !== null) {
        mkdir(dirname($file), 0o700, true);
        file_put_contents($file, $content);
    }

    return (string) file_get_contents($file);
}

function atBootRun(string $script): ProcessResult
{
    $root = test()->root;

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->run(['bash', '-c', str_replace('/etc/postgresql', $root, $script)]);
}

/**
 * @return list<string>
 */
function startWords(string $version): array
{
    return array_values(array_filter(array_map(trim(...), explode("\n", startConf($version))), fn(string $line): bool => $line !== '' && $line[0] !== '#'));
}

test('Debian reads exactly one word, whatever was there before', function (string $before, string $script) {
    startConf('18', $before);

    expect(atBootRun($script . 'boots 18 manual; boots 18 auto; boots 18 auto')->successful())->toBeTrue()
        ->and(startWords('18'))->toBe(['auto'])
        ->and(startConf('18'))->toStartWith('# Automatic startup configuration')->toEndWith("\nauto\n")
        ->and(glob("{$this->root}/18/main/*"))->toHaveCount(1)
        ->and((string) file_get_contents("{$this->root}/systemctl"))->toContain('daemon-reload');
})->with([
    "Debian's own file" => START_CONF,
    'a file that says it twice' => str_replace("\n\nauto", "\nauto\nauto", START_CONF),
    'a file set to manual' => str_replace("\n\nauto", "\n\nmanual", START_CONF),
])->with([
    'after a switch' => PostgresReplicaScripts::DEBIAN,
    'after an upgrade' => PostgresAtBoot::BOOTS,
]);

test('a server that came back without PostgreSQL gets it started, and one that was stopped on purpose does not', function (string $content, string $ran, bool $repaired, bool $starts) {
    startConf('18', $content);
    startConf('16', str_replace("\n\nauto", "\n\nmanual", START_CONF));
    file_put_contents("{$this->root}/ran", $ran);

    expect(atBootRun(PostgresAtBoot::REPAIR)->successful())->toBeTrue()
        ->and(startWords('18'))->toBe(['auto'])
        ->and(startWords('16'))->toBe(['manual']);
    $said = (string) @file_get_contents("{$this->root}/systemctl");
    expect(str_contains($said, 'daemon-reload'))->toBe($repaired)
        ->and(str_contains($said, 'start postgresql@18-main'))->toBe($starts);
})->with([
    'it never ran since the server started' => [str_replace("\n\nauto", "\nauto\nauto", START_CONF), "\n", true, true],
    'it ran, or still does' => [str_replace("\n\nauto", "\nauto\nauto", START_CONF), "Thu 2026-12-17 12:05:00 GMT\n", true, false],
    'nothing is wrong with it' => [START_CONF, "\n", false, false],
]);

test('a server without PostgreSQL is left alone', function () {
    expect(atBootRun(PostgresAtBoot::REPAIR)->successful())->toBeTrue()
        ->and(file_exists("{$this->root}/systemctl"))->toBeFalse();
});

test('every Debian and Ubuntu server with PostgreSQL or a replica is repaired once', function () {
    Queue::fake();
    $make = fn(string $os, array $more = []): Server => Server::factory()->active()->create(['os_name' => $os, 'host_key_fingerprint' => null, ...$more]);
    [$ubuntu, $second, $rocky, $away, $mysql] = [$make('ubuntu'), $make('debian'), $make('rocky'), $make('ubuntu', ['unreachable_since' => now()]), $make('ubuntu')];

    foreach ([$ubuntu, $rocky, $away] as $server) {
        DatabaseEngine::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'version' => '18.7']);
    }

    DatabaseEngine::query()->create(['server_id' => $mysql->id, 'type' => DatabaseType::Mysql, 'version' => '8.0.46']);
    DatabaseReplica::factory()->create(['server_id' => $ubuntu->id, 'replica_server_id' => $second->id]);

    StartPostgresAtBoot::catchUp();
    expect(Queue::pushed(StartPostgresAtBoot::class)->map(fn(StartPostgresAtBoot $job): string => $job->server->id)->sort()->values()->all())->toBe(collect([$ubuntu->id, $second->id])->sort()->values()->all());

    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app()->call([new StartPostgresAtBoot($ubuntu), 'handle']);
    SSHConnectionManager::createTransportUsing(null);
    expect(implode("\n", $transport->commands()))->toContain('start.conf')
        ->and($ubuntu->refresh()->meta[StartPostgresAtBoot::DONE])->toBeTrue();

    $this->travel(1)->hours();
    StartPostgresAtBoot::catchUp();
    Queue::assertPushed(StartPostgresAtBoot::class, fn(StartPostgresAtBoot $job): bool => $job->server->is($second));
    expect(Queue::pushed(StartPostgresAtBoot::class)->filter(fn(StartPostgresAtBoot $job): bool => $job->server->is($ubuntu)))->toHaveCount(1);
});
