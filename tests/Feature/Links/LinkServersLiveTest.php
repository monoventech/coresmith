<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\LinkServers;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Str;

/**
 * @return array{port: int, address: string, os: string}|null
 */
function linkedLiveServer(string $which): ?array
{
    [$port, $address, $os] = explode('|', (string) getenv("CORESMITH_LIVE_LINK_{$which}")) + ['', '', ''];

    return $port === '' ? null : ['port' => (int) $port, 'address' => $address, 'os' => $os];
}

beforeEach(function () {
    if (linkedLiveServer('DATABASES') === null || linkedLiveServer('APPS') === null) {
        $this->markTestSkipped('No pair of live servers configured. Set CORESMITH_LIVE_LINK_DATABASES and CORESMITH_LIVE_LINK_APPS, each as "SSH port|address the other reaches|os name", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('an app on one real server reaches a database on another through a link, and nobody else does', function (DatabaseType $type) {
    $team = Team::factory()->create();
    $make = fn(string $which, string $name): Server => Server::factory()->for($team)->active()->create([
        'name' => $name,
        'ip_address' => '127.0.0.1',
        'ssh_port' => linkedLiveServer($which)['port'],
        'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'),
        'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')),
        'host_key_fingerprint' => null,
        'os_name' => linkedLiveServer($which)['os'],
        'public_addresses' => ['ipv4' => linkedLiveServer($which)['address'], 'ipv4_open' => true, 'ipv6' => [], 'read_at' => now()->toIso8601String()],
    ]);
    [$databases, $apps] = [$make('DATABASES', 'db-01'), $make('APPS', 'web-01')];
    $postgres = $type === DatabaseType::Postgresql;
    $suffix = Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->for($databases)->for($team)->create(['type' => $type, 'name' => "live_link_{$suffix}", 'db_user' => "live_link_{$suffix}", 'db_password' => DatabaseManager::generatePassword(), 'port' => $postgres ? 5432 : 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $application = Application::factory()->for($apps)->for($team)->create(['name' => 'shop', 'env_variables' => 'DB_CONNECTION=mysql']);
    $connections = app(SSHConnectionManager::class);
    $link = fn() => app()->call([new LinkServers(ServerLink::query()->sole()), 'handle']);
    $query = fn(string $host): string => $postgres
        ? 'PGCONNECT_TIMEOUT=5 PGPASSWORD=' . escapeshellarg($database->db_password) . " psql -h {$host} -U {$database->db_user} -d {$database->name} -tAc 'SELECT 41 + 1'"
        : 'MYSQL_PWD=' . escapeshellarg($database->db_password) . " mysql --connect-timeout=5 -h {$host} -P 3306 -u {$database->db_user} -NBe 'SELECT 41 + 1' {$database->name}";

    try {
        app(DatabaseManager::class)->create($connections->for($databases), $database, $database->db_password);
        app(DatabaseConnections::class)->connect($application, $database);
        $address = (string) $databases->fresh()->link_address;
        expect($application->fresh()->env_variables)->toContain("DB_HOST=\"{$address}\"")->and($address)->toStartWith('10.206.');

        $made = ServerLink::query()->sole();
        expect($made->state)->toBe(ServerLink::LINKED, (string) $made->error)
            ->and(trim($connections->for($apps)->execute($query($address))->output))->toEndWith('42')
            ->and($connections->for($apps)->execute($query(linkedLiveServer('DATABASES')['address']))->successful())->toBeFalse()
            ->and(trim($connections->for($databases)->execute('ss -ltnH "sport = :' . ($postgres ? 5432 : 3306) . '" | grep -v 127.0.0.1 | grep -v "\[::1\]" | grep -vc coresmith-link || true')->output))->toBe('0');

        $link();
        expect(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED);

        if (getenv('CORESMITH_LIVE_LINK_REBOOT') !== false) {
            $connections->for($databases)->execute('systemctl reboot', sudo: true);
            $connections->disconnect($databases);
            $connections->disconnect($apps);
            sleep(40);
            expect(trim($connections->for($apps)->execute('for i in 1 2 3 4 5 6 7 8; do ' . $query($address) . ' && break; sleep 5; done')->output))->toEndWith('42');
        }

        app(DatabaseConnections::class)->disconnect($application->fresh(), $database);
        expect(ServerLink::query()->count())->toBe(0)
            ->and($connections->for($apps)->execute($query($address))->successful())->toBeFalse()
            ->and(trim($connections->for($databases)->execute('ls /etc/wireguard /etc/systemd/system 2>/dev/null | grep -c coresmith-link || true', sudo: true)->output))->toBe('0')
            ->and($connections->for($databases)->execute('ip link show coresmith-link')->successful())->toBeFalse()
            ->and(liveLinkRules($connections->for($databases)))->toBe('0');
    } finally {
        app(DatabaseManager::class)->drop($connections->for($databases), $database->fresh());
        $connections->disconnectAll();
    }
})->with([DatabaseType::Postgresql, DatabaseType::Mysql]);

function liveLinkRules(SSHConnection $connection): string
{
    return trim($connection->execute('{ ufw status 2>/dev/null || { firewall-cmd --list-all; firewall-cmd --zone=coresmith-link --list-ports; }; } 2>/dev/null | grep -cE "coresmith-link|51872|5432/tcp|3306/tcp" || true', sudo: true)->output);
}
