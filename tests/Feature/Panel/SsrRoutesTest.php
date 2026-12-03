<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Models\Team;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Panel\SsrRoutes;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSSHTransport;

/**
 * @param  array<string, int>  $known
 * @return array{bin: string, file: string, log: string, loaded: string}
 */
function ssrRoutesTools(bool $nft = true, array $known = ['coresmith-app-ledger' => 1001, 'coresmith-app-books' => 1002]): array
{
    $root = sys_get_temp_dir() . '/ssr-routes-' . bin2hex(random_bytes(4));
    $bin = $root . '/bin';
    File::ensureDirectoryExists($bin);
    $log = $root . '/calls.log';
    $users = implode("\n", array_map(fn(string $user, int $uid): string => "    {$user}) echo {$uid} ;;", array_keys($known), $known));
    $fakeNft = "#!/bin/sh\necho \"nft \$*\" >> '{$log}'\n[ \"\$1\" = '-f' ] && cp \"\$2\" '{$root}/loaded.nft'\nexit 0\n";

    File::put($bin . '/id', "#!/bin/sh\ncase \"\$2\" in\n{$users}\n    *) exit 1 ;;\nesac\n");
    File::put($bin . '/apt-get', "#!/bin/sh\necho \"apt-get \$*\" >> '{$log}'\nprintf '%s' " . escapeshellarg($fakeNft) . " > '{$bin}/nft'\nchmod +x '{$bin}/nft'\n");

    if ($nft) {
        File::put($bin . '/nft', $fakeNft);
    }

    foreach (['id', 'apt-get', 'nft'] as $tool) {
        if (File::exists($bin . '/' . $tool)) {
            chmod($bin . '/' . $tool, 0755);
        }
    }

    return ['bin' => $bin, 'file' => $root . '/etc/ssr-routes.nft', 'log' => $log, 'loaded' => $root . '/loaded.nft'];
}

/**
 * @param  array<string, int>  $routes
 * @param  array{bin: string, file: string, log: string, loaded: string}  $tools
 */
function ssrRoutesRun(array $routes, array $tools): string
{
    $result = Process::env(['PATH' => $tools['bin'] . ':/usr/bin:/bin'])->input(app(SsrRoutes::class)->script($routes, $tools['file']))->run('bash -s');

    expect($result->successful())->toBeTrue($result->errorOutput());

    return File::exists($tools['log']) ? File::get($tools['log']) : '';
}

function ssrRoutesApp(Server $server, array $attributes = []): Application
{
    return Application::factory()->for($server->team)->for($server)->create([
        'type' => ApplicationType::Rust,
        'framework' => 'laravel-rust',
        'toggles' => ['inertia_ssr' => true],
        ...$attributes,
    ]);
}

test("the routes script maps each app user's uid to its port and loads the table", function () {
    $tools = ssrRoutesTools();

    $calls = ssrRoutesRun(['coresmith-app-ledger' => 13700, 'coresmith-app-books' => 13701], $tools);

    expect($calls)->toBe("nft -f {$tools['file']}\n")
        ->and(File::get($tools['loaded']))->toBe(<<<'NFT'
        table ip coresmith_ssr
        delete table ip coresmith_ssr
        table ip coresmith_ssr {
            map routes {
                type uid : inet_service
                elements = { 1001 : 13700, 1002 : 13701 }
            }
            chain output {
                type nat hook output priority dstnat; policy accept;
                ip daddr 127.0.0.1 tcp dport 13714 redirect to : meta skuid map @routes
            }
        }

        NFT)
        ->and(substr(sprintf('%o', fileperms($tools['file'])), -3))->toBe('644');
});

test('a route whose user does not exist yet is skipped', function () {
    $tools = ssrRoutesTools();

    ssrRoutesRun(['coresmith-app-ledger' => 13700, 'coresmith-app-later' => 13702], $tools);

    expect(File::get($tools['loaded']))->toContain('elements = { 1001 : 13700 }');
});

test('the routes script installs nftables when nft is missing', function () {
    $tools = ssrRoutesTools(nft: false);

    $calls = ssrRoutesRun(['coresmith-app-ledger' => 13700], $tools);

    expect($calls)->toBe("apt-get install -y -o DPkg::Lock::Timeout=120 nftables\nnft -f {$tools['file']}\n");
});

test('with no routes, or none whose user exists, the table and file go', function (array $routes) {
    $tools = ssrRoutesTools();
    File::ensureDirectoryExists(dirname($tools['file']));
    File::put($tools['file'], "old\n");

    $calls = ssrRoutesRun($routes, $tools);

    expect($calls)->toBe("nft delete table ip coresmith_ssr\n")
        ->and(File::exists($tools['file']))->toBeFalse();
})->with([
    'no routes' => [[]],
    'only users not made yet' => [['coresmith-app-later' => 13702]],
]);

test('every laravel rust app on the server with an ssr port gets a route, with ssr on or off', function () {
    $server = Server::factory()->for(Team::factory())->create();
    ssrRoutesApp($server, ['slug' => 'ledger', 'system_user' => 'coresmith-app-ledger', 'ssr_port' => 13700]);
    ssrRoutesApp($server, ['slug' => 'books', 'system_user' => 'coresmith-app-books', 'ssr_port' => 13701, 'toggles' => ['inertia_ssr' => false]]);
    ssrRoutesApp($server, ['slug' => 'draft', 'system_user' => 'coresmith-app-draft', 'ssr_port' => null]);
    ssrRoutesApp($server, ['slug' => 'pages', 'system_user' => 'coresmith-app-pages', 'ssr_port' => 13714, 'type' => ApplicationType::Php, 'framework' => 'laravel']);
    ssrRoutesApp($server, ['slug' => 'gone', 'system_user' => 'coresmith-app-gone', 'ssr_port' => 13702])->delete();
    ssrRoutesApp(Server::factory()->for(Team::factory())->create(), ['slug' => 'elsewhere', 'system_user' => 'coresmith-app-elsewhere', 'ssr_port' => 13703]);

    expect(app(SsrRoutes::class)->routes($server))->toBe(['coresmith-app-ledger' => 13700, 'coresmith-app-books' => 13701]);
});

test('detaching an app drops only its route', function () {
    $server = Server::factory()->for(Team::factory())->create(['host_key_fingerprint' => null]);
    $leaving = ssrRoutesApp($server, ['slug' => 'ledger', 'system_user' => 'coresmith-app-ledger', 'ssr_port' => 13700]);
    ssrRoutesApp($server, ['slug' => 'books', 'system_user' => 'coresmith-app-books', 'ssr_port' => 13701]);
    $transport = new FakeSSHTransport;

    app(ApplicationDetacher::class)->detach((new SSHConnection($server, $transport))->connect(), $leaving);

    $script = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'coresmith_ssr'));

    expect($script)->toContain("'coresmith-app-books:13701'")
        ->not->toContain('coresmith-app-ledger');
});

test('detaching an app on a server without laravel rust ssr leaves the routes alone', function () {
    $server = Server::factory()->for(Team::factory())->create(['host_key_fingerprint' => null]);
    $leaving = ssrRoutesApp($server, ['slug' => 'pages', 'system_user' => 'coresmith-app-pages', 'type' => ApplicationType::Php, 'framework' => 'laravel', 'ssr_port' => 13714]);
    $transport = new FakeSSHTransport;

    app(ApplicationDetacher::class)->detach((new SSHConnection($server, $transport))->connect(), $leaving);

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith_ssr')))->toBeEmpty();
});
