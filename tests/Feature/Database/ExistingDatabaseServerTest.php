<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Exceptions\DatabaseServerSetupFailed;
use App\Exceptions\ExistingDatabaseServerRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Jobs\CreateDatabase;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSSHTransport;

function existingDbConnection(FakeSSHTransport $transport, array $server = []): SSHConnection
{
    return (new SSHConnection(Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', ...$server]), $transport))->connect();
}

test('a mariadb server that was already running is used without installing or rebinding anything', function () {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);
    $connection = existingDbConnection($transport);

    expect(app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Mysql))->toBeTrue();

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("mysql --protocol=socket -e 'SELECT 1'")
        ->not->toContain('apt-get install')
        ->not->toContain('bind-address')
        ->not->toContain('systemctl restart')
        ->not->toContain('mysql.user')
        ->not->toContain('auth_socket');
});

test('an existing server Coresmith cannot administer is refused with what to change', function () {
    $transport = (new FakeSSHTransport)
        ->respondTo('systemctl is-active --quiet', '', 0)
        ->respondTo("mysql --protocol=socket -e 'SELECT 1'", "ERROR 1045 (28000): Access denied for user 'root'@'localhost'", 1);

    expect(fn() => app(DatabaseManager::class)->ensureServerInstalled(existingDbConnection($transport, ['name' => 'forge-09']), DatabaseType::Mysql))
        ->toThrow(ExistingDatabaseServerRefused::class, 'MySQL is already running on forge-09, but Coresmith cannot create databases on it.');
});

test('an engine Coresmith installed is recorded, so it is never mistaken for an existing one', function () {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);
    $connection = existingDbConnection($transport);

    expect(app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Postgresql))->toBeFalse()
        ->and($connection->server()->fresh()->meta['installed_databases'])->toBe(['postgresql']);

    $running = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);
    $again = new SSHConnection($connection->server()->fresh(), $running);

    expect(app(DatabaseManager::class)->ensureServerInstalled($again->connect(), DatabaseType::Postgresql))->toBeFalse();
});

test('a setup that fails after the install is finished on the next try, not taken for an engine someone else runs', function () {
    $failing = (new FakeSSHTransport)
        ->respondTo('systemctl is-active --quiet', '', 3)
        ->respondTo('coresmith-bind.cnf', "MySQL still doesn't listen on 127.0.0.1 only: a setting elsewhere overrides the bind-address in /etc/my.cnf.d/coresmith-bind.cnf. Remove that setting, then try again.\n", 1);
    $connection = existingDbConnection($failing, ['name' => 'forge-09', 'os_name' => 'rocky']);

    expect(fn() => app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Mysql))
        ->toThrow(DatabaseServerSetupFailed::class, "Setting up MySQL failed: MySQL still doesn't listen on 127.0.0.1 only: a setting elsewhere overrides the bind-address in /etc/my.cnf.d/coresmith-bind.cnf. Remove that setting, then try again.");

    $running = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);
    $again = (new SSHConnection($connection->server()->fresh(), $running))->connect();

    expect($connection->server()->fresh()->meta['installed_databases'])->toBe(['mysql'])
        ->and(app(DatabaseManager::class)->ensureServerInstalled($again, DatabaseType::Mysql))->toBeFalse()
        ->and(implode("\n", $running->commands()))->toContain('coresmith-bind.cnf')
        ->and(implode("\n", $running->commands()))->toContain('mysql.user');
});

test('a setup step that fails with nothing to say asks for the server to be checked', function () {
    $transport = (new FakeSSHTransport)
        ->respondTo('systemctl is-active --quiet', '', 3)
        ->respondTo('apt-get install', '', 100);

    expect(fn() => app(DatabaseManager::class)->ensureServerInstalled(existingDbConnection($transport, ['name' => 'forge-09']), DatabaseType::Postgresql))
        ->toThrow(DatabaseServerSetupFailed::class, 'Setting up PostgreSQL failed. Check the server is online, then try again.');
});

test('a failed start, root lock or bind stops the setup there, and the engine is still recorded for the retry', function (string $step, array $notAfter) {
    $transport = (new FakeSSHTransport)
        ->respondTo('systemctl is-active --quiet', '', 3)
        ->respondTo($step, "Job for mysqld.service failed because the control process exited with error code.\nSee \"systemctl status mysqld.service\" for details.\n", 1);
    $connection = existingDbConnection($transport, ['os_name' => 'rocky']);

    expect(fn() => app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Mysql))
        ->toThrow(DatabaseServerSetupFailed::class, 'Setting up MySQL failed: Job for mysqld.service failed because the control process exited with error code. Fix that on the server, then try again.');

    $after = array_slice($transport->commands(), (int) collect($transport->commands())->search(fn(string $command): bool => str_contains($command, $step)) + 1);

    expect($connection->server()->fresh()->meta['installed_databases'])->toBe(['mysql']);

    foreach ($notAfter as $later) {
        expect(implode("\n", $after))->not->toContain($later);
    }
})->with([
    'the start' => ['enable --now mysqld', ['mysql.user', 'coresmith-bind.cnf']],
    'the root lock' => ['mysql.user', ['coresmith-bind.cnf']],
    'the bind' => ['coresmith-bind.cnf', []],
]);

test('a setup error keeps the line that names the problem, without bytes that break the page', function (string $output, string $message) {
    expect(DatabaseServerSetupFailed::on('MySQL', new SSHCommandFailedException($output, 1))->getMessage())->toBe($message);
})->with([
    'dnf' => ["Last metadata expiration check: 0:01:02 ago.\nNo match for argument: mysql-server\nError: Unable to find a match: mysql-server\n", 'Setting up MySQL failed: Error: Unable to find a match: mysql-server. Fix that on the server, then try again.'],
    'apt' => ["Reading package lists...\nE: Unable to locate package mysql-server\n", 'Setting up MySQL failed: E: Unable to locate package mysql-server. Fix that on the server, then try again.'],
    'broken bytes' => ["fatal: bad \xC3(\n", 'Setting up MySQL failed: fatal: bad ?(. Fix that on the server, then try again.'],
]);

test('a server that already has a coresmith managed database of that engine counts as coresmith installed', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    ManagedDatabase::factory()->postgres()->for($server)->create(['is_external' => false]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);

    expect(app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql))->toBeFalse();
});

test('creating a database on a server that already ran the engine marks it external', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->create(['name' => 'reports', 'db_user' => 'reports_app', 'is_external' => false]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);

    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new CreateDatabase($database), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($database->fresh()->is_external)->toBeTrue();
});

test('the job outlasts the package install budget it delegates to', function () {
    expect((new CreateDatabase(ManagedDatabase::factory()->make()))->timeout)->toBeGreaterThan(SSHTransport::PACKAGE_SECONDS);
});

test('creating a database waits for a password rotation on it, then gives up rather than racing it', function () {
    Sleep::fake(syncWithCarbon: true);
    $database = ManagedDatabase::factory()->create(['name' => 'reports', 'db_user' => 'reports_app']);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $held = $database->credentialsLock();
    $held->get();

    try {
        expect(fn() => app()->call([new CreateDatabase($database), 'handle']))->toThrow(LockTimeoutException::class);
    } finally {
        $held->release();
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($transport->calls())->toBe([]);
});

test('creating a database lets go of it when done', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->create(['name' => 'reports', 'db_user' => 'reports_app']);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3));

    try {
        app()->call([new CreateDatabase($database), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($database->credentialsLock()->get())->toBeTrue();
});

test('the hold on a database outlasts the job that creates it', function () {
    expect(ManagedDatabase::CREDENTIALS_LOCK_SECONDS)->toBeGreaterThan((new CreateDatabase(ManagedDatabase::factory()->make()))->timeout);
});

test('a password the job sets has not been shown yet, even when an earlier one had', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->create(['name' => 'reports', 'db_user' => 'reports_app', 'credentials_shown_at' => now()]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3));

    try {
        app()->call([new CreateDatabase($database), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($database->fresh()->credentials_shown_at)->toBeNull();
});

test('the password the job sets reaches the apps connected while the database was being created', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->for($server->team)->create(['name' => 'reports', 'db_user' => 'reports_app', 'db_password' => null]);
    $application = Application::factory()->for($server->team)->for($server)->create(['framework' => 'laravel', 'env_variables' => "DB_PASSWORD=\n"]);
    $application->databases()->attach($database);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3));

    try {
        app()->call([new CreateDatabase($database), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    $password = (string) $database->fresh()->db_password;

    expect($password)->toHaveLength(32)
        ->and($application->fresh()->env_variables)->toContain('DB_PASSWORD="' . $password . '"');
});

test('a Redis already running on the server is left alone, since every Redis database gets an instance of its own beside it', function () {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 0);

    expect(app(DatabaseManager::class)->ensureServerInstalled(existingDbConnection($transport), DatabaseType::Redis))->toBeFalse()
        ->and(implode("\n", $transport->commands()))->not->toContain('redis-cli')
        ->not->toContain('systemctl disable')
        ->not->toContain('apt-get install');
});

test('a Redis package Coresmith installs has its own instance switched off at once, so nothing answers without a password', function (string $os, string $service) {
    $transport = (new FakeSSHTransport)->respondTo('dpkg-query', '', 1)->respondTo('rpm -q', '', 1);

    app(DatabaseManager::class)->ensureServerInstalled(existingDbConnection($transport, ['os_name' => $os]), DatabaseType::Redis);

    expect($transport->commands())->toContain("systemctl disable --now {$service}");
})->with([
    'ubuntu' => ['ubuntu', 'redis-server'],
    'rocky' => ['rocky', 'redis'],
]);

test('a Redis package that is already installed is not touched', function () {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    app(DatabaseManager::class)->ensureServerInstalled(existingDbConnection($transport), DatabaseType::Redis);

    expect(implode("\n", $transport->commands()))->not->toContain('apt-get install')
        ->not->toContain('systemctl disable');
});
