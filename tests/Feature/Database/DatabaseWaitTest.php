<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Exceptions\DeploymentAborted;
use App\Jobs\CreateDatabase;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseWait;
use App\Services\Deployment\DeploymentCommands;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Bus::fake());

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function waitingServer(Team $team, string $name, string $address): Server
{
    return Server::factory()->for($team)->active()->create(['name' => $name, 'os_name' => 'ubuntu', 'ssh_user' => 'root', 'host_key_fingerprint' => null, 'ip_address' => $address, 'public_addresses' => ['ipv4' => $address, 'ipv6' => []]]);
}

function waitingApp(Server $server, ManagedDatabase $database): Application
{
    $application = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'shop', 'type' => ApplicationType::Php, 'framework' => 'laravel', 'php_version' => '8.5.5', 'repository_url' => 'https://github.com/monoven/example.git', 'repository_branch' => 'main', 'run_migrations' => true, 'base_port' => 8000, 'env_variables' => 'APP_URL=https://shop.example.com']);
    app(DatabaseConnections::class)->connect($application, $database);

    return $application->fresh();
}

function waitingDatabase(Server $server, string $status = ManagedDatabase::READY): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'sekret', 'port' => 5432, 'status' => $status, 'is_external' => false]);
}

function waitingDeploy(Application $application): Deployment
{
    $deployment = Deployment::factory()->for($application)->create();

    try {
        (new DeployApplication($deployment, '20261216120000'))->handle(app(SSHConnectionManager::class), app(DeploymentCommands::class));
    } catch (DeploymentAborted) {
    }

    return $deployment->fresh();
}

test('a deploy waits for a database that is still being created', function () {
    $server = waitingServer(Team::factory()->create(), 'web-01', '203.0.113.2');
    $database = waitingDatabase($server, ManagedDatabase::CREATING);
    $database->forceFill(['db_password' => null])->save();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $ran = null;
    Sleep::whenFakingSleep(function () use ($database, $transport, &$ran): void {
        if ($ran === null) {
            $ran = implode("\n", $transport->commands());
            app()->call([new CreateDatabase($database), 'handle']);
        }
    });

    $deployment = waitingDeploy(waitingApp($server, $database));
    $password = (string) $database->fresh()->db_password;

    expect($ran)->not->toContain('git')
        ->and($password)->not->toBe('')
        ->and(implode("\n", $transport->uploads()))->toContain('DB_PASSWORD="' . $password . '"')->not->toContain('DB_PASSWORD=""')
        ->and(implode("\n", $transport->commands()))->toContain('artisan migrate')
        ->and($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and(substr_count((string) $deployment->log, 'database: waiting for shop, which is still being created'))->toBe(1);
});

test('a deploy goes ahead when a database takes too long', function () {
    $server = waitingServer(Team::factory()->create(), 'web-01', '203.0.113.2');
    $slept = 0;
    Sleep::whenFakingSleep(function ($duration) use (&$slept): void {
        $slept += (int) $duration->totalSeconds;
    });
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('df /', "40\n"));

    $deployment = waitingDeploy(waitingApp($server, waitingDatabase($server, ManagedDatabase::CREATING)));

    expect($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->log)->toContain('database: shop still is not ready, so the deploy goes ahead without waiting for it')
        ->and($slept)->toBeGreaterThanOrEqual(DatabaseWait::SECONDS);
});

test('a deploy links the servers first when its database is on another one', function (bool $reaches) {
    $team = Team::factory()->create();
    [$databases, $apps] = [waitingServer($team, 'db-01', '203.0.113.1'), waitingServer($team, 'web-01', '203.0.113.2')];
    $application = waitingApp($apps, waitingDatabase($databases));
    $transports = [
        'db-01' => (new FakeSSHTransport)->respondTo('wg pubkey', "DBKEY=\n"),
        'web-01' => (new FakeSSHTransport)->respondTo('df /', "40\n")->respondTo('wg pubkey', "WEBKEY=\n")->respondTo('latest-handshakes', "DBKEY=\t" . ($reaches ? now()->getTimestamp() : 0) . "\n"),
    ];
    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name]);

    $deployment = waitingDeploy($application);

    expect($deployment->log)->toContain('database: linking web-01 to db-01, so the app can reach shop')
        ->and($deployment->status)->toBe($reaches ? DeploymentStatus::Succeeded : DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toBe($reaches ? null : "web-01 and db-01 can't reach each other. Allow UDP 51872 into one of them in your provider's firewall, then try again.")
        ->and(ServerLink::query()->sole()->state)->toBe($reaches ? ServerLink::LINKED : ServerLink::FAILED)
        ->and(str_contains(implode("\n", $transports['web-01']->commands()), 'artisan migrate'))->toBe($reaches);
})->with([true, false]);

test('a deploy never stops over a database its variables no longer use, and a working link is not checked again', function () {
    $team = Team::factory()->create();
    [$databases, $apps] = [waitingServer($team, 'db-01', '203.0.113.1'), waitingServer($team, 'web-01', '203.0.113.2')];
    $application = waitingApp($apps, waitingDatabase($databases));
    $application->forceFill(['env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=db.example.com"])->save();
    $untouched = new FakeSSHTransport;
    $transports = ['db-01' => $untouched->refuseConnections(), 'web-01' => (new FakeSSHTransport)->respondTo('df /', "40\n")];
    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name]);

    expect(waitingDeploy($application)->status)->toBe(DeploymentStatus::Succeeded)
        ->and(ServerLink::query()->sole()->state)->toBe(ServerLink::FAILED);

    ServerLink::query()->sole()->forceFill(['state' => ServerLink::LINKED])->save();
    $again = waitingDeploy($application->fresh());
    expect($again->status)->toBe(DeploymentStatus::Succeeded)->and($again->log)->not->toContain('database: linking');
});
