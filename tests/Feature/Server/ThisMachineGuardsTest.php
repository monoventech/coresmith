<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSSHTransport;

function thisMachineGuardOwner(array $server = []): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return [$user->fresh(), Server::factory()->for($team)->create(['status' => ServerStatus::Active, 'runs_coresmith' => true, 'ip_address' => '127.0.0.1', ...$server])];
}

function thisMachineGuardDatabase(array $connection): void
{
    app()->instance(CoresmithDatabase::class, new CoresmithDatabase($connection));
}

function thisMachineGuardApp(Server $server): Application
{
    return Application::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id, 'name' => 'Coresmith', 'slug' => 'coresmith']);
}

test("on Coresmith's own machine, a database named after an app never takes the name or user Coresmith's own database uses there", function () {
    Queue::fake();
    thisMachineGuardDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']);
    [$owner, $server] = thisMachineGuardOwner();

    $this->actingAs($owner)->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => thisMachineGuardApp($server)->id, 'privilege_level' => 'standard'])->assertSessionHasNoErrors();

    expect(ManagedDatabase::query()->sole())->name->toBe('coresmith_2')->db_user->toBe('coresmith_2');
});

test('the same names are fine where they cannot collide with Coresmith', function (array $connection, array $server) {
    Queue::fake();
    thisMachineGuardDatabase($connection);
    [$owner, $machine] = thisMachineGuardOwner($server);

    $this->actingAs($owner)->post(route('servers.databases.store', $machine), ['type' => 'postgresql', 'application_id' => thisMachineGuardApp($machine)->id, 'privilege_level' => 'standard'])->assertSessionHasNoErrors();

    expect(ManagedDatabase::query()->sole()->name)->toBe('coresmith');
})->with([
    'another server' => [['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith'], ['runs_coresmith' => false]],
    'Coresmith on SQLite' => [['driver' => 'sqlite', 'database' => '/var/lib/coresmith/database.sqlite'], []],
    'Coresmith on another engine' => [['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith'], []],
    'Coresmith on a database server elsewhere' => [['driver' => 'pgsql', 'host' => 'db.internal', 'database' => 'coresmith', 'username' => 'coresmith'], []],
]);

test("a record that names Coresmith's own database can't drop, back up, restore or re-password it", function (Closure $act) {
    thisMachineGuardDatabase(['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']);
    [, $server] = thisMachineGuardOwner();
    $database = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => 'mysql', 'name' => 'coresmith', 'db_user' => 'coresmith']);
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    expect(fn() => $act(app(DatabaseManager::class), $connection, $database))->toThrow(RuntimeException::class, "coresmith is the database Coresmith itself uses on this machine, so Coresmith won't change it from here.")
        ->and($transport->commands())->toBe([]);
})->with([
    'drop' => [fn(DatabaseManager $manager, SSHConnection $connection, ManagedDatabase $database) => $manager->drop($connection, $database)],
    'back up' => [fn(DatabaseManager $manager, SSHConnection $connection, ManagedDatabase $database) => $manager->backup($connection, $database, '20261130-120000')],
    'restore' => [fn(DatabaseManager $manager, SSHConnection $connection, ManagedDatabase $database) => $manager->restore($connection, $database, '/var/coresmith/backups/x.sql.gz')],
    're-password' => [fn(DatabaseManager $manager, SSHConnection $connection, ManagedDatabase $database) => $manager->changePassword($connection, $database, 'N3wPassw0rdN3wPassw0rd')],
    'create' => [fn(DatabaseManager $manager, SSHConnection $connection, ManagedDatabase $database) => $manager->create($connection, $database, 'N3wPassw0rdN3wPassw0rd')],
]);

test("deleting a record that names Coresmith's own database removes the record and leaves the database alone", function () {
    thisMachineGuardDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']);
    [$owner, $server] = thisMachineGuardOwner();
    $database = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => 'postgresql', 'name' => 'coresmith', 'db_user' => 'coresmith', 'status' => ManagedDatabase::FAILED]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'coresmith'])
            ->assertSessionHas('success', "Removed coresmith from Coresmith. It's the database Coresmith itself uses on {$server->name}, so it stays there.");
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect(ManagedDatabase::query()->find($database->id))->toBeNull()
        ->and(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'DROP')))->toBe([]);
});

function thisMachineGuardHelper(?string $refusal): string
{
    $folder = sys_get_temp_dir() . '/coresmith-guard-' . bin2hex(random_bytes(4));
    test()->scratchFolders = [...test()->scratchFolders, $folder];
    File::ensureDirectoryExists($folder);
    config(['coresmith.this_machine.state_path' => $folder]);

    Sleep::fake(syncWithCarbon: true);
    Sleep::whenFakingSleep(function () use ($folder, $refusal): void {
        $request = @file_get_contents("{$folder}/request");

        if ($request === false) {
            return;
        }

        [$id, $what] = explode(' ', trim($request), 2);
        unlink("{$folder}/request");
        file_put_contents("{$folder}/asked", $what);
        file_put_contents("{$folder}/result.json", json_encode($refusal === null ? ['id' => $id, 'ok' => true] : ['id' => $id, 'ok' => false, 'error' => $refusal]));
    });

    return $folder;
}

beforeEach(function () {
    $this->scratchFolders = [];
});

afterEach(function () {
    foreach ($this->scratchFolders as $folder) {
        File::deleteDirectory($folder);
    }
});

test("detaching Coresmith's own machine takes Coresmith's key off it first, and leaves the apps and Coresmith running", function () {
    $folder = thisMachineGuardHelper(null);
    [$owner, $server] = thisMachineGuardOwner();

    $this->actingAs($owner)->delete(route('servers.destroy', $server))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Detached. Coresmith took its key off this machine and stopped managing it. Apps and services keep running, and so does Coresmith.');

    expect(file_get_contents("{$folder}/asked"))->toBe('remove')
        ->and($server->fresh()->trashed())->toBeTrue();
});

test("a helper that can't take the key off still lets the machine go, and says what to remove by hand", function () {
    thisMachineGuardHelper('sshd refused the new settings, so the old ones are back. Run sshd -t to see why.');
    [$owner, $server] = thisMachineGuardOwner();

    $this->actingAs($owner)->delete(route('servers.destroy', $server))
        ->assertSessionHas('error', "Detached, but Coresmith couldn't take its key off this machine: sshd refused the new settings, so the old ones are back. Run sshd -t to see why. Remove the coresmith-this-machine lines from /root/.ssh/authorized_keys and /etc/ssh/sshd_config, and delete /etc/ssh/sshd_config.d/00-coresmith-local.conf.");

    expect($server->fresh()->trashed())->toBeTrue();
});
