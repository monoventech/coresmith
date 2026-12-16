<?php

declare(strict_types=1);

use App\Models\Server;
use App\Services\Caddy\CaddyInstaller;
use App\Services\Server\BasePackages;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

test('each system installs packages by the names it knows', function (string $os, string $version, array $has, array $lacks) {
    expect(BasePackages::for(Server::factory()->make(['os_name' => $os, 'os_version' => $version])))->toContain(...$has)->not->toContain(...$lacks);
})->with([
    'Ubuntu' => ['ubuntu', '26.04', ['libmysqlclient-dev', 'redis-tools', 'ncdu'], ['default-libmysqlclient-dev']],
    'Debian' => ['debian', '13', ['default-libmysqlclient-dev', 'redis-tools', 'ncdu'], ['libmysqlclient-dev']],
    'Rocky Linux 9' => ['rocky', '9.8', ['mysql-devel', 'redis', 'ncdu'], ['redis6', 'valkey']],
    'Rocky Linux 10' => ['rocky', '10.3', ['mysql8.4-devel', 'valkey', 'ncdu'], ['mysql-devel', 'redis']],
    'AlmaLinux 10' => ['almalinux', '10.1', ['mysql8.4-devel', 'valkey'], ['mysql-devel', 'redis']],
    'Fedora' => ['fedora', '44', ['mysql-devel', 'redis'], ['valkey']],
    'Amazon Linux' => ['amzn', '2023', ['mariadb-connector-c-devel', 'redis6', 'sqlite'], ['mysql-devel', 'redis', 'ncdu']],
]);

test('Amazon Linux swaps its cut-down curl for the full one first', function () {
    expect(BasePackages::repositories(Server::factory()->make(['os_name' => 'amzn'])))->toBe('dnf install -y --allowerasing curl libcurl')
        ->and(BasePackages::repositories(Server::factory()->make(['os_name' => 'debian'])))->toBeNull();
});

test('Amazon Linux takes the web server built for enterprise Linux 9, since it has none of its own', function (string $os, string $enable) {
    $server = Server::factory()->create(['os_name' => $os, 'host_key_fingerprint' => null]);
    $transport = (new FakeSSHTransport)->respondTo("rpm -q 'caddy'", '', 1);

    rescue(fn() => app(CaddyInstaller::class)->install((new SSHConnection($server, $transport))->connect()), report: false);

    expect($transport->commands())->toContain($enable)
        ->and(implode("\n", $transport->commands()))->toContain('!= Disabled ]; then { command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils; } && semanage permissive -a httpd_t; fi');
})->with([
    ['amzn', 'dnf copr enable @caddy/caddy epel-9-"$(uname -m)" -y'],
    ['rocky', 'dnf copr enable @caddy/caddy -y'],
]);
