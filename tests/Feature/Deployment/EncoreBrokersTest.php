<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\EncoreBroker;
use App\Models\Server;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Deployment\EncoreBrokers;
use App\Services\Deployment\EncoreGuards;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSSHTransport;

function encoreBrokersApp(Server $server, string $slug, array $topics = ['signups'], array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => $slug], 'web' => '.', 'encore' => ['service' => $slug, 'pubsub' => ['topics' => $topics, 'subscriptions' => []]]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $slug, 'name' => $slug, 'system_user' => "coresmith-app-{$slug}", 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => $slug, 'domain' => null, 'current_release' => '20261228-090000', 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreBrokersWith(Closure $work, ?FakeSSHTransport $transport = null): FakeSSHTransport
{
    $transport ??= (new FakeSSHTransport)->respondTo('/ping', "OK\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        $work();
    } finally {
        app(SSHConnectionManager::class)->disconnectAll();
        SSHConnectionManager::createTransportUsing(null);
    }

    return $transport;
}

test("an app's first Pub/Sub service gets a broker on the first free port, its other services share it, and other apps get their own", function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users');
    $billing = encoreBrokersApp($server, 'billing');
    $staging = encoreBrokersApp($server, 'users-staging', attributes: ['repository_branch' => 'staging', 'directory' => 'users']);
    $other = encoreBrokersApp($server, 'blog', attributes: ['repository_url' => 'https://github.com/acme/blog.git']);
    $brokers = app(EncoreBrokers::class);
    $go = '/opt/asdf/installs/golang/1.27.4/go/bin/go';

    $transport = encoreBrokersWith(function () use ($brokers, $server, $users, $billing, $staging, $other, $go): void {
        $connection = app(SSHConnectionManager::class)->for($server);

        expect($brokers->ensure($connection, $users, $go)->port)->toBe(14150)
            ->and($brokers->ensure($connection, $billing, $go)->port)->toBe(14150)
            ->and($brokers->ensure($connection, $staging, $go)->port)->toBe(14152)
            ->and($brokers->ensure($connection, $other, $go)->port)->toBe(14154);
    });

    $scripts = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith-nsqd-'))->values();

    expect(EncoreBroker::query()->where('server_id', $server->getKey())->orderBy('port')->get(['repository', 'branch', 'port'])->toArray())->toBe([
        ['repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150],
        ['repository' => 'github.com/acme/shop', 'branch' => 'staging', 'port' => 14152],
        ['repository' => 'github.com/acme/blog', 'branch' => 'main', 'port' => 14154],
    ])->and($scripts)->toHaveCount(4)
        ->and($scripts[0])->toContain("'github.com/nsqio/nsq@v1.3.0'")
        ->and($scripts[0])->toContain("port='14150'\nhttp='14151'")
        ->and($scripts[0])->toContain("fresh='1'")
        ->and($scripts[1])->toContain("fresh='0'")
        ->and($brokers->for($users)?->port)->toBe(14150)
        ->and($brokers->for(encoreBrokersApp(Server::factory()->create(), 'users')))->toBeNull();
});

test('a broker port Coresmith already gave out is skipped, and a full range says so', function () {
    $server = Server::factory()->create();
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/old', 'branch' => 'main', 'port' => 14150]);
    $users = encoreBrokersApp($server, 'users');

    encoreBrokersWith(function () use ($server, $users): void {
        expect(app(EncoreBrokers::class)->ensure(app(SSHConnectionManager::class)->for($server), $users, '/usr/bin/go')->port)->toBe(14152);
    });

    foreach (range(14154, EncoreBrokers::LAST_PORT, 2) as $port) {
        EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => "github.com/acme/app-{$port}", 'branch' => 'main', 'port' => $port]);
    }

    $blog = encoreBrokersApp($server, 'blog', attributes: ['repository_url' => 'https://github.com/acme/blog.git']);

    encoreBrokersWith(function () use ($server, $blog): void {
        expect(fn() => app(EncoreBrokers::class)->ensure(app(SSHConnectionManager::class)->for($server), $blog, '/usr/bin/go'))
            ->toThrow(RuntimeException::class, "Every Pub/Sub port Coresmith keeps for Encore apps on {$server->name} is taken. Remove an Encore app with topics from this server, or deploy this one to another server.");
    });
});

/**
 * @return array{root: string, bin: string, log: string}
 */
function encoreBrokersTools(bool $answers = true): array
{
    $root = sys_get_temp_dir() . '/encore-brokers-' . bin2hex(random_bytes(4));
    $bin = $root . '/bin';
    File::ensureDirectoryExists($bin);
    $log = $root . '/calls.log';
    $tools = [
        'go' => "echo \"go \$* in \$(pwd) GOPROXY=\$GOPROXY GOSUMDB=\$GOSUMDB GOFLAGS=\$GOFLAGS GOTOOLCHAIN=\$GOTOOLCHAIN CGO_ENABLED=\$CGO_ENABLED\" >> '{$log}'\nif [ \"\$1\" = mod ]; then mkdir -p \"\$GOMODCACHE/nsq/apps/nsqd\"; printf '{\\n\\t\"Path\": \"github.com/nsqio/nsq\",\\n\\t\"Dir\": \"%s\",\\n}\\n' \"\$GOMODCACHE/nsq\"; else printf 'nsqd' > \"\$4\"; fi",
        'id' => 'exit 1',
        'useradd' => "echo \"useradd \$*\" >> '{$log}'",
        'chown' => "echo \"chown \$*\" >> '{$log}'",
        'systemctl' => "echo \"systemctl \$*\" >> '{$log}'\n[ \"\$1\" = is-active ] && exit 3\nexit 0",
        'curl' => $answers ? "echo \"curl \$*\" >> '{$log}'\necho OK" : 'exit 7',
        'journalctl' => 'echo "nsqd: bind: address already in use"',
        'sleep' => 'exit 0',
    ];

    foreach ($tools as $name => $body) {
        File::put("{$bin}/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$bin}/{$name}", 0755);
    }

    return ['root' => $root, 'bin' => $bin, 'log' => $log];
}

test('the broker script builds nsqd once from the checksum-verified module, runs it as its own account and waits until it answers', function () {
    $tools = encoreBrokersTools();
    $broker = new EncoreBroker(['port' => 14150]);
    $paths = ['binary' => "{$tools['root']}/opt/nsqd/v1.3.0/nsqd", 'units' => "{$tools['root']}/etc/systemd/system", 'data' => "{$tools['root']}/var/lib/coresmith-nsqd"];
    $run = fn(bool $fresh) => Process::env(['PATH' => $tools['bin'] . ':/usr/bin:/bin'])->input(app(EncoreBrokers::class)->script($broker, 'go', $fresh, $paths))->run('bash -s');

    $first = $run(true);
    File::put("{$paths['data']}/14150/left-behind.dat", 'old');
    $again = $run(false);
    $unit = File::get("{$paths['units']}/coresmith-nsqd-14150.service");
    $calls = File::get($tools['log']);

    expect($first->successful())->toBeTrue($first->errorOutput())
        ->and($again->successful())->toBeTrue($again->errorOutput())
        ->and(substr_count($calls, 'go mod download'))->toBe(1)
        ->and($calls)->toContain('go mod download -json github.com/nsqio/nsq@v1.3.0 in ')
        ->and($calls)->toMatch('~go build -trimpath -o \S+/nsqd ./apps/nsqd in \S+/mod/nsq GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org GOFLAGS= GOTOOLCHAIN=local CGO_ENABLED=0~')
        ->and($calls)->toContain('useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin --user-group coresmith-nsqd-14150')
        ->and($calls)->toContain("chown coresmith-nsqd-14150:coresmith-nsqd-14150 {$paths['data']}/14150")
        ->and($calls)->toContain('systemctl enable coresmith-nsqd-14150.service')
        ->and($calls)->toContain('curl -fsS --max-time 2 http://127.0.0.1:14151/ping')
        ->and(File::get($paths['binary']))->toBe('nsqd')
        ->and(File::exists("{$paths['data']}/14150/left-behind.dat"))->toBeTrue()
        ->and($unit)->toContain("ExecStart=/usr/bin/env {$paths['binary']} -tcp-address=127.0.0.1:14150 -http-address=127.0.0.1:14151 -broadcast-address=127.0.0.1 -data-path={$paths['data']}/14150 -log-level=warn")
        ->and($unit)->toContain("User=coresmith-nsqd-14150\nGroup=coresmith-nsqd-14150")
        ->and($unit)->toContain("NoNewPrivileges=true\nProtectSystem=strict\nProtectHome=true\nPrivateTmp=true\nPrivateDevices=true")
        ->and($unit)->toContain("ReadWritePaths={$paths['data']}/14150")
        ->and($unit)->toContain('ExecStartPre=+/usr/sbin/nft -f ' . EncoreGuards::FILE . "\n");

    $run(true);

    expect(File::exists("{$paths['data']}/14150/left-behind.dat"))->toBeFalse();
});

test("a broker that doesn't answer fails the script with what it logged", function () {
    $tools = encoreBrokersTools(answers: false);
    $paths = ['binary' => "{$tools['root']}/opt/nsqd/v1.3.0/nsqd", 'units' => "{$tools['root']}/etc/systemd/system", 'data' => "{$tools['root']}/var/lib/coresmith-nsqd"];
    $result = Process::env(['PATH' => $tools['bin'] . ':/usr/bin:/bin'])->input(app(EncoreBrokers::class)->script(new EncoreBroker(['port' => 14150]), 'go', true, $paths))->run('bash -s');

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain("Pub/Sub didn't start on port 14150. These are its last lines, so fix what they name, then deploy again:")
        ->and($result->errorOutput())->toContain('nsqd: bind: address already in use');
});

test("a broker's ports let in root and the Pub/Sub services of its app on the server, and nothing else", function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users', attributes: ['base_port' => 8010]);
    encoreBrokersApp($server, 'billing', attributes: ['base_port' => 8020]);
    encoreBrokersApp($server, 'search', [], ['base_port' => 8030]);
    encoreBrokersApp($server, 'blog', attributes: ['base_port' => 8040, 'repository_url' => 'https://github.com/acme/blog.git']);
    encoreBrokersApp($server, 'users-staging', attributes: ['base_port' => 8050, 'repository_branch' => 'staging']);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/gone', 'branch' => 'main', 'port' => 14152]);

    $rules = app(EncoreGuards::class)->rules($server);

    expect($rules[14150])->toBe(['coresmith-app-billing', 'coresmith-app-users'])
        ->and($rules[14151])->toBe(['coresmith-app-billing', 'coresmith-app-users'])
        ->and($rules[14152])->toBe([])
        ->and($rules[14153])->toBe([])
        ->and(app(EncoreGuards::class)->rules($server, without: $users)[14150])->toBe(['coresmith-app-billing']);
});

test('brokers no Pub/Sub service on the server uses any more are stopped and removed, with their messages', function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users');
    $blog = encoreBrokersApp($server, 'blog', attributes: ['repository_url' => 'https://github.com/acme/blog.git']);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/blog', 'branch' => 'main', 'port' => 14152]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/gone', 'branch' => 'main', 'port' => 14154]);

    $transport = encoreBrokersWith(fn() => app(EncoreBrokers::class)->sweep(app(SSHConnectionManager::class)->for($server), $server, without: $blog));
    $removals = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'userdel'))->values();

    expect(EncoreBroker::query()->where('server_id', $server->getKey())->pluck('port')->all())->toBe([14150])
        ->and($removals)->toHaveCount(2)
        ->and($removals->join("\n"))->toContain("unit='coresmith-nsqd-14152.service'")
        ->and($removals->join("\n"))->toContain("unit='coresmith-nsqd-14154.service'")
        ->and($removals->join("\n"))->toContain("data='/var/lib/coresmith-nsqd/14154'")
        ->and($users->fresh())->not->toBeNull();
});

test("removing an app's last Pub/Sub service from a server removes its broker, and its other services keep theirs", function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users');
    $billing = encoreBrokersApp($server, 'billing');
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);

    encoreBrokersWith(fn() => app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($server), $users));

    expect(EncoreBroker::query()->count())->toBe(1);

    $billing->forceFill(['server_id' => Server::factory()->create()->getKey()])->save();
    $transport = encoreBrokersWith(fn() => app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($server), $users));

    expect(EncoreBroker::query()->count())->toBe(0)
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'userdel')))->toContain("user='coresmith-nsqd-14150'");
});

test('a port another program on the server listens on is never given to a broker, and a broker that never started is forgotten', function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users');
    $listening = "LISTEN 0 4096 127.0.0.1:14150 0.0.0.0:* users:((\"nsqd\",pid=812,fd=7))\nLISTEN 0 4096 0.0.0.0:14153 0.0.0.0:* users:((\"other\",pid=90,fd=3))\n";

    encoreBrokersWith(function () use ($server, $users): void {
        expect(app(EncoreBrokers::class)->ensure(app(SSHConnectionManager::class)->for($server), $users, '/usr/bin/go')->port)->toBe(14154);
    }, (new FakeSSHTransport)->respondTo('ss -tlnpH', $listening)->respondTo('/ping', "OK\n"));

    $blog = encoreBrokersApp($server, 'blog', attributes: ['repository_url' => 'https://github.com/acme/blog.git']);

    encoreBrokersWith(function () use ($server, $blog): void {
        expect(fn() => app(EncoreBrokers::class)->ensure(app(SSHConnectionManager::class)->for($server), $blog, '/usr/bin/go'))->toThrow(SSHCommandFailedException::class);
    }, (new FakeSSHTransport)->respondTo('coresmith-nsqd-', "Pub/Sub didn't start on port 14150.\n", 1));

    expect(EncoreBroker::query()->pluck('port')->all())->toBe([14154]);
});

test("a broker another app's first deploy just started isn't swept by a deploy finishing beside it", function () {
    $server = Server::factory()->create();
    $users = encoreBrokersApp($server, 'users', attributes: ['current_release' => null]);
    Deployment::factory()->for($users)->create(['status' => DeploymentStatus::Running]);
    $blog = encoreBrokersApp($server, 'blog', [], ['repository_url' => 'https://github.com/acme/blog.git']);
    Deployment::factory()->for($blog)->create(['status' => DeploymentStatus::Running]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/blog', 'branch' => 'main', 'port' => 14152]);

    encoreBrokersWith(fn() => app(EncoreBrokers::class)->sweep(app(SSHConnectionManager::class)->for($server), $server, deploying: $blog, stack: (array) $blog->stack));

    expect(EncoreBroker::query()->orderBy('port')->pluck('port')->all())->toBe([14150]);
});
