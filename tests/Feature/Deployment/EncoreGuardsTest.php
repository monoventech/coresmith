<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Server;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Deployment\EncoreGuards;
use App\Services\Deployment\EncoreServices;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSSHTransport;

function encoreGuardsApp(Server $server, string $slug, array $encore = [], array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => $slug], 'web' => '.', 'encore' => ['service' => $slug, ...$encore]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $slug, 'name' => $slug, 'system_user' => "coresmith-app-{$slug}", 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => $slug, 'domain' => null, 'current_release' => '20261227-120000', 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

/**
 * @param  array<string, int>  $known
 * @return array{bin: string, file: string, log: string, loaded: string}
 */
function encoreGuardsTools(array $known = ['caddy' => 998, 'coresmith-app-edge' => 1001, 'coresmith-app-users' => 1002]): array
{
    $root = sys_get_temp_dir() . '/encore-guards-' . bin2hex(random_bytes(4));
    $bin = $root . '/bin';
    File::ensureDirectoryExists($bin);
    $log = $root . '/calls.log';
    $users = implode("\n", array_map(fn(string $user, int $uid): string => "    {$user}) echo {$uid} ;;", array_keys($known), $known));
    File::put($bin . '/id', "#!/bin/sh\ncase \"\$2\" in\n{$users}\n    *) exit 1 ;;\nesac\n");
    File::put($bin . '/nft', "#!/bin/sh\necho \"nft \$*\" >> '{$log}'\n[ \"\$1\" = '-f' ] && cp \"\$2\" '{$root}/loaded.nft'\nexit 0\n");
    chmod($bin . '/id', 0755);
    chmod($bin . '/nft', 0755);

    return ['bin' => $bin, 'file' => $root . '/etc/encore-guards.nft', 'log' => $log, 'loaded' => $root . '/loaded.nft'];
}

/**
 * @param  array<int, list<string>>  $rules
 * @param  array{bin: string, file: string, log: string, loaded: string}  $tools
 */
function encoreGuardsRun(array $rules, array $tools, array $env = []): ProcessResult
{
    return Process::env(['PATH' => $tools['bin'] . ':/usr/bin:/bin', ...$env])->input(app(EncoreGuards::class)->script($rules, $tools['file']))->run('bash -s');
}

test("each deployed Encore app's port lets in the web server, its own account and the apps that call it there, and a gateway's dispatcher only the gateway", function () {
    $server = Server::factory()->create();
    $users = encoreGuardsApp($server, 'users', [], ['base_port' => 8010]);
    encoreGuardsApp($server, 'orders', ['calls' => ['users']], ['base_port' => 8020]);
    encoreGuardsApp($server, 'edge', ['gateway' => ['routes' => [], 'settings' => []]], ['base_port' => 8000]);
    encoreGuardsApp($server, 'feature-orders', ['service' => 'orders', 'calls' => ['users']], ['base_port' => 8030, 'repository_branch' => 'feature/x']);
    encoreGuardsApp($server, 'feature-users', ['service' => 'users'], ['base_port' => 8040, 'repository_branch' => 'feature/x']);
    encoreGuardsApp($server, 'other', ['calls' => ['users']], ['base_port' => 8050, 'repository_url' => 'https://github.com/acme/elsewhere.git']);
    encoreGuardsApp($server, 'fresh', [], ['base_port' => 8060, 'current_release' => null]);
    Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Php, 'framework' => 'laravel', 'base_port' => 8070]);
    encoreGuardsApp(Server::factory()->for($server->team)->create(), 'far', ['calls' => ['users']], ['base_port' => 8080]);

    expect(app(EncoreGuards::class)->rules($server))->toBe([
        8000 => ['caddy', 'coresmith-app-edge'],
        8009 => ['coresmith-app-edge'],
        8010 => ['caddy', 'coresmith-app-users', 'coresmith-app-orders'],
        8020 => ['caddy', 'coresmith-app-orders'],
        8030 => ['caddy', 'coresmith-app-feature-orders'],
        8040 => ['caddy', 'coresmith-app-feature-users', 'coresmith-app-feature-orders'],
        8050 => ['caddy', 'coresmith-app-other'],
    ])->and(app(EncoreGuards::class)->rules($server, $users)[8020])->toBe(['caddy', 'coresmith-app-orders'])
        ->and(app(EncoreGuards::class)->rules($server, $users))->not->toHaveKey(8010);
});

test('an app that is moving away stays guarded on its old server, with its callers there let in, until the move is cleared', function () {
    $from = Server::factory()->create();
    $to = Server::factory()->for($from->team)->create();
    encoreGuardsApp($from, 'billing', ['calls' => ['users']], ['base_port' => 8010]);
    $users = encoreGuardsApp($to, 'users', [], ['base_port' => 8200, 'system_user' => 'coresmith-app-users-2']);
    $snapshot = ['server_id' => $from->getKey(), 'slug' => 'users', 'system_user' => 'coresmith-app-users', 'base_port' => 8020, 'ssr_port' => null, 'current_release' => '20261227-120000', 'tailnet' => false, 'tailnet_ip' => null, 'preview' => false, 'former_route_id' => null, 'domains' => []];
    $move = ApplicationMove::factory()->for($users)->create(['team_id' => $from->team_id, 'from_server_id' => $from->getKey(), 'to_server_id' => $to->getKey(), 'state' => ApplicationMove::CUT_OVER, 'snapshot' => $snapshot]);

    expect(app(EncoreGuards::class)->rules($from))->toBe([
        8010 => ['caddy', 'coresmith-app-billing'],
        8020 => ['caddy', 'coresmith-app-users', 'coresmith-app-billing'],
    ]);

    $move->forceFill(['state' => ApplicationMove::FINISHED])->save();

    expect(app(EncoreGuards::class)->rules($from))->toBe([8010 => ['caddy', 'coresmith-app-billing']]);
});

test('two guard syncs on one server take turns, so neither writes over the other', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $lock = Cache::lock('encore-guards:' . $server->getKey(), 60);
    $lock->get();
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        expect(fn() => (new EncoreGuards(app(EncoreServices::class), 0))->sync(app(SSHConnectionManager::class)->for($server), $server))->toThrow(LockTimeoutException::class)
            ->and(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith_encore'))->all())->toBe([]);
    } finally {
        $lock->release();
        SSHConnectionManager::createTransportUsing(null);
    }
});

test('the guard script resolves each user, lets root and the account Coresmith signs in as through, and loads the table', function () {
    $tools = encoreGuardsTools();

    $result = encoreGuardsRun([8000 => ['caddy', 'coresmith-app-edge', 'coresmith-app-users', 'coresmith-app-gone'], 8009 => ['coresmith-app-edge']], $tools, ['SUDO_UID' => '1500']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get($tools['log']))->toStartWith('nft -c -f ' . $tools['file'] . '.')
        ->and(File::get($tools['log']))->toEndWith("nft -f {$tools['file']}\n")
        ->and(glob($tools['file'] . '.*'))->toBe([])
        ->and(File::get($tools['loaded']))->toBe(<<<'NFT'
        table inet coresmith_encore
        delete table inet coresmith_encore
        table inet coresmith_encore {
            set guarded {
                type inet_service
                elements = { 8000, 8009 }
            }
            set allowed {
                type inet_service . uid
                elements = { 8000 . 0, 8000 . 1500, 8000 . 998, 8000 . 1001, 8000 . 1002, 8009 . 0, 8009 . 1500, 8009 . 1001 }
            }
            chain output {
                type filter hook output priority 0; policy accept;
                ip daddr 127.0.0.1 tcp dport @guarded tcp dport . meta skuid != @allowed reject with tcp reset
            }
        }

        NFT);
});

test('the guard script refuses to close ports when the web server has no account to let through, and with nothing to guard it lifts the table', function () {
    $tools = encoreGuardsTools(['coresmith-app-edge' => 1001]);

    $missing = encoreGuardsRun([8000 => ['caddy', 'coresmith-app-edge']], $tools);
    File::ensureDirectoryExists(dirname($tools['file']));
    File::put($tools['file'], "old\n");
    $empty = encoreGuardsRun([], $tools);

    expect($missing->successful())->toBeFalse()
        ->and($missing->errorOutput())->toContain("Coresmith couldn't find the caddy account on this server, so it closed no ports. Check that Caddy is installed there, then try again.")
        ->and(File::exists($tools['loaded']))->toBeFalse()
        ->and($empty->successful())->toBeTrue()
        ->and(File::exists($tools['file']))->toBeFalse()
        ->and(File::get($tools['log']))->toBe("nft delete table inet coresmith_encore\n");
});

test("an Encore service's web unit loads the guards before it starts, and fails rather than start unguarded", function () {
    $server = Server::factory()->create();
    $edge = encoreGuardsApp($server, 'edge', [], ['go_version' => '1.27.4', 'base_port' => 8000]);
    $plain = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'chi', 'go_version' => '1.27.4', 'stack' => ['language_tooling' => ['mains' => ['.' => 'shop'], 'web' => '.']]]);
    $builder = app(SystemdUnitBuilder::class);

    expect($builder->build($edge, 'web', (string) $builder->webCommand($edge)))->toContain("ExecStartPre=+/usr/sbin/nft -f /etc/coresmith/encore-guards.nft\n")
        ->and($builder->build($plain, 'web', (string) $builder->webCommand($plain)))->not->toContain('encore-guards');
});

test('removing an Encore app takes its port out of the guards, and a guard failure there leaves the rest of the removal done', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $edge = encoreGuardsApp($server, 'edge', [], ['base_port' => 8000, 'domain' => 'edge.example.com']);
    encoreGuardsApp($server, 'users', [], ['base_port' => 8010]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($server), $edge);
        $script = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'coresmith_encore'));

        $failing = (new FakeSSHTransport)->respondTo('coresmith_encore', "nft failed\n", 1);
        SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $failing);
        app(SSHConnectionManager::class)->disconnect($server);
        app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($server), $edge);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    $guard = collect($failing->commands())->search(fn(string $command): bool => str_contains($command, 'coresmith_encore'));
    $site = collect($failing->commands())->search(fn(string $command): bool => str_contains($command, '-X DELETE'));

    expect($script)->toContain("'8010=caddy,coresmith-app-users'")
        ->and($script)->not->toContain('8000=')
        ->and($site)->toBeInt()
        ->and($guard)->toBeGreaterThan($site);
});

function encoreGuardsFacts(string $body, string $imports): RepositoryFacts
{
    $content = "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n{$imports})\n\n{$body}\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n";
    $lines = [];

    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
            $lines[] = [$index + 1, trim($line)];
        }
    }

    return new RepositoryFacts(['go.mod' => "module users\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}'], markers: ['go.sum'], complete: true, goLines: ['main.go' => $lines]);
}

test('a service may read Request Context now that its port is guarded', function () {
    $facts = encoreGuardsFacts("var CurrentUser = reqctx.NewField[string](\"user\", reqctx.FieldConfig{})\n", "\t\"sdk.encore.dev/v2/reqctx\"\n");

    expect(ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'))->toBe([]);
});

test("an Encore deploy says who can open the service's port, and that Request Context stops at another server", function () {
    $server = Server::factory()->create();
    $users = encoreGuardsApp($server, 'users', ['calls' => ['billing', 'audit']], ['base_port' => 8010, 'domain' => 'users.example.com']);
    encoreGuardsApp(Server::factory()->for($server->team)->create(), 'billing', [], ['domain' => 'billing.example.com']);
    encoreGuardsApp($server, 'audit', [], ['base_port' => 8020]);
    $quiet = encoreGuardsApp($server, 'quiet', [], ['base_port' => 8030]);
    $reading = encoreGuardsFacts("var CurrentUser = reqctx.NewField[string](\"user\", reqctx.FieldConfig{})\nvar billing = clients.NewServiceClient(\"billing\")\nvar audit = clients.NewServiceClient(\"audit\")\n", "\t\"sdk.encore.dev/v2/clients\"\n\t\"sdk.encore.dev/v2/reqctx\"\n");

    expect(ApplicationType::Go->language()->deployNotes($users, $reading))->toContain(
        'encore: other apps on this server can\'t open port 8010. Reach this service at users.example.com, or test it on the server with sudo.',
        "encore: Request Context doesn't reach billing, which runs on another server.",
    )->and(ApplicationType::Go->language()->deployNotes($quiet, encoreGuardsFacts('', '')))->toContain(
        'encore: other apps on this server can\'t open port 8030, and this service has no domain. Give it one to reach it from other apps, or test it on the server with sudo.',
    );
});

test('the note that Request Context stops at another server counts the services a generated client reaches', function () {
    $server = Server::factory()->create();
    $users = encoreGuardsApp($server, 'users', ['calls' => ['billing']], ['base_port' => 8010]);
    encoreGuardsApp(Server::factory()->for($server->team)->create(), 'billing', [], ['domain' => 'billing.example.com']);
    $facts = encoreGuardsFacts("var CurrentUser = reqctx.NewField[string](\"user\", reqctx.FieldConfig{})\n", "\t\"sdk.encore.dev/v2/reqctx\"\n");
    $facts = new RepositoryFacts([...$facts->files, 'encore.service.json' => '{"name": "users", "clients": ["billing"]}'], markers: ['go.sum'], complete: true, goLines: $facts->goLines);

    expect(ApplicationType::Go->language()->deployNotes($users, $facts))->toContain("encore: Request Context doesn't reach billing, which runs on another server.");
});
