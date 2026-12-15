<?php

declare(strict_types=1);

use App\Enums\ServiceKind;
use App\Models\Server;
use App\Models\Service;
use App\Services\Services\LocalNetwork;
use App\Services\Services\ServiceUnit;

function serviceUnitFor(array $attributes = [], array $server = []): Service
{
    $machine = Server::factory()->create(['name' => 'web-1', 'meta' => ['systemd' => 255], ...$server]);

    return Service::factory()->for($machine)->create(['name' => 'Price bot', 'slug' => 'price-bot', 'system_user' => 'coresmith-svc-price-bot', ...$attributes]);
}

test('a service runs as its own user, comes back after a crash or a reboot, and sees only its own home', function () {
    $unit = app(ServiceUnit::class)->build(serviceUnitFor(['memory_mb' => 2048]));

    expect($unit)
        ->toContain("Description=Coresmith service: Price bot\n")
        ->toContain("User=coresmith-svc-price-bot\n")
        ->toContain("ExecStart=/bin/bash /etc/coresmith-services/price-bot.sh\n")
        ->toContain("Restart=always\nRestartSec=5\n")
        ->toContain("MemoryMax=2048M\n")
        ->toContain("OOMPolicy=continue\n")
        ->toContain("NoNewPrivileges=true\nProtectSystem=strict\nProtectHome=tmpfs\nBindPaths=/home/coresmith-svc-price-bot\n")
        ->toContain("ProtectProc=invisible\n")
        ->toContain("EnvironmentFile=-/etc/coresmith-services/price-bot.env\n")
        ->toContain("WantedBy=multi-user.target\n")
        ->not->toContain('Slice=')
        ->not->toContain('/opt/coresmith');
});

test("on the machine Coresmith runs on, a service can't see Coresmith's files and shares the apps' memory", function () {
    $unit = app(ServiceUnit::class)->build(serviceUnitFor(server: ['runs_coresmith' => true]));

    expect($unit)
        ->toContain("Slice=coresmith-apps.slice\n")
        ->toContain('InaccessiblePaths=-/opt/coresmith -/var/lib/coresmith -/var/lib/coresmith-this-machine -/etc/caddy')
        ->and(substr_count($unit, 'ProtectProc=invisible'))->toBe(1);
});

test('older systemd gets only the settings it knows', function () {
    $unit = app(ServiceUnit::class)->build(serviceUnitFor(server: ['meta' => ['systemd' => 239]]));

    expect($unit)->not->toContain('OOMPolicy')->not->toContain('ProtectProc');
});

test("a service called after another one's shell shares none of its files or units", function () {
    $units = app(ServiceUnit::class);
    $bot = serviceUnitFor(['slug' => 'bot', 'system_user' => 'coresmith-svc-bot']);
    $other = serviceUnitFor(['slug' => 'bot-shell', 'system_user' => 'coresmith-svc-bot-shell']);
    $files = fn(Service $service): array => [$units->path($service), $units->script($service), $units->shellScript($service), $units->environmentFile($service), $units->marker($service)];

    expect(array_intersect($files($bot), $files($other)))->toBe([])
        ->and(fnmatch($units->shellUnit($bot, '*'), $other->unit()))->toBeFalse()
        ->and(fnmatch($units->shellUnit($bot, '*'), $units->shellUnit($other, '01kcgq')))->toBeFalse();
});

test("a nearby DNS server is named as the one exception, and the machine's own or a public one isn't", function (array $names, array $named) {
    expect((new LocalNetwork(true, [], ['192.168.0.248'], $names))->nearbyNames())->toBe($named);
})->with([
    'the router' => [['192.168.0.1'], ['192.168.0.1']],
    'the metadata address' => [['169.254.169.254'], ['169.254.169.254']],
    'a Tailscale one' => [['100.100.100.100'], ['100.100.100.100']],
    'its own resolver' => [['127.0.0.53', '::1', '192.168.0.248'], []],
    'a public one' => [['1.1.1.1', '2606:4700:4700::1111'], []],
]);

test("a name can't add lines or systemd codes to the unit", function () {
    expect(app(ServiceUnit::class)->build(serviceUnitFor(['name' => 'bot \\\\'])))->toContain("Description=Coresmith service: bot\nWants=");

    $unit = app(ServiceUnit::class)->build(serviceUnitFor(['name' => "50% bot\nExecStartPre=/bin/true"]));

    expect($unit)->toContain("Description=Coresmith service: 50%% bot ExecStartPre=/bin/true\n")
        ->and(substr_count($unit, "\nExecStart"))->toBe(1);
});

test('the command runs in its folder with the newest of each installed runtime on its path', function () {
    $script = app(ServiceUnit::class)->runScript(serviceUnitFor(['folder' => 'projects/bot', 'command' => "git pull\r\nnode bot.js --name \"a b\" | tee out.log"]));

    expect($script)
        ->toContain('for installs in /opt/asdf-data/installs/*/; do')
        ->toContain('mkdir -p "$HOME/projects/bot" && cd "$HOME/projects/bot" || exit 1')
        ->toEndWith("git pull\nnode bot.js --name \"a b\" | tee out.log\n")
        ->not->toContain("\r");
});

test('without a folder it starts in its home', function () {
    expect(app(ServiceUnit::class)->runScript(serviceUnitFor()))->toContain('cd "$HOME" || exit 1');
});

test('the local network is blocked unless it was allowed, and localhost, its own addresses and its DNS servers stay open', function () {
    $network = (new LocalNetwork(true, ['2a02:c7c:1:2::/64'], ['192.168.0.248', '2a02:c7c:1:2::10'], ['127.0.0.53', '1.1.1.1']))->toMeta();
    $blocked = serviceUnitFor(server: ['meta' => ['systemd' => 255, LocalNetwork::META => $network]]);
    $units = app(ServiceUnit::class);

    expect($units->build($blocked))
        ->toContain("IPAddressDeny=10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 100.64.0.0/10 169.254.0.0/16 fc00::/7 fe80::/10 2a02:c7c:1:2::/64\n")
        ->toContain("IPAddressAllow=127.0.0.0/8 ::1/128 192.168.0.248 2a02:c7c:1:2::10 127.0.0.53 1.1.1.1\n");

    $blocked->forceFill(['local_network' => true])->save();

    expect($units->build($blocked))->not->toContain('IPAddressDeny');
});

test("a shell gets the service's user, limits and variables, and signs in to the agent first when asked", function () {
    $service = serviceUnitFor(['kind' => ServiceKind::Amp, 'memory_mb' => 4096]);
    $units = app(ServiceUnit::class);
    $plain = $units->shellCommand($service, '01KCGQ0000000000000000TEST', false);

    expect($plain)
        ->toStartWith('systemd-run --quiet --collect ')
        ->toContain("'--service-type=exec' '--pty' '--unit=coresmith-svc-price-bot_shell_01kcgq0000000000000000test'")
        ->toContain("'--property=User=coresmith-svc-price-bot'")
        ->toContain("'--property=MemoryMax=4096M'")
        ->toContain("'--property=EnvironmentFile=-/etc/coresmith-services/price-bot.env'")
        ->toEndWith("-- /bin/bash '/etc/coresmith-services/price-bot.shell.sh'")
        ->and($units->shellCommand($service, '01KCGQ0000000000000000TEST', true))->toEndWith("price-bot.shell.sh' sign-in")
        ->and($units->shell($service))->toContain("if [ \"\${1:-}\" = sign-in ]; then\n    trap : INT\n    amp login\n    trap - INT\nfi\n")->toEndWith("exec /bin/bash -i\n");
});

test('everything the unit limits, the shell limits too', function () {
    $service = serviceUnitFor(server: ['runs_coresmith' => true, 'meta' => ['systemd' => 255, LocalNetwork::META => (new LocalNetwork(true))->toMeta()]]);
    $units = app(ServiceUnit::class);
    $unit = $units->build($service);
    $shell = $units->shellCommand($service, 'one', false);

    foreach ($units->limits($service) as $limit) {
        expect($unit)->toContain("{$limit}\n")->and($shell)->toContain(escapeshellarg("--property={$limit}"));
    }
});

test("what the server reports becomes the block, and what isn't an address is left out", function () {
    $output = implode("\n", [
        'holds',
        '--',
        '2a02:c7c:1:2::/64',
        'fe80::/64',
        'default',
        '::/0',
        '--',
        '192.168.0.248',
        '2a02:c7c:1:2::10',
        '--',
        '127.0.0.53',
        '$(reboot)',
        '',
    ]);

    $network = LocalNetwork::parse($output);

    expect($network->toMeta())->toBe([
        'holds' => true,
        'near' => ['2a02:c7c:1:2::/64'],
        'own' => ['192.168.0.248', '2a02:c7c:1:2::10'],
        'names' => ['127.0.0.53'],
    ])->and(LocalNetwork::parse(str_replace('holds', '', $output))->holds)->toBeFalse();
});

test("a server whose kernel can't hold the block says so instead of pretending", function () {
    $network = LocalNetwork::parse("tmpfs\n--\n--\n--\n");

    expect($network->holds)->toBeFalse()->and($network->block())->toBe([]);
});
