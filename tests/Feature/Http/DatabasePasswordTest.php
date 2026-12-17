<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\EnvironmentFile;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function databasePasswordSetup(TeamRole $role = TeamRole::Admin, DatabaseType $type = DatabaseType::Mysql): array
{
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($team)->for($server)->create([
        'type' => $type,
        'name' => 'shop_production',
        'db_user' => 'shop_app',
        'db_password' => 'Old5ecretPasswordValue',
        'port' => $type === DatabaseType::Redis ? 6379 : 3306,
    ]);
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return [$server, $database, $user->fresh()];
}

function databasePasswordTransport(?FakeSSHTransport $transport = null): FakeSSHTransport
{
    $transport ??= new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

test('an admin is shown a database password once, and the reveal is recorded', function () {
    [$server, $database, $admin] = databasePasswordSetup();

    $this->actingAs($admin)
        ->from(route('servers.databases.show', [$server, $database]))
        ->post(route('servers.databases.password.show', [$server, $database]))
        ->assertRedirect(route('servers.databases.show', [$server, $database]))
        ->assertSessionHas('databasePassword', 'Old5ecretPasswordValue');

    $activity = Activity::query()->where('description', 'database_password_shown')->sole();

    expect($activity->subject?->is($database))->toBeTrue()
        ->and($activity->causer?->is($admin))->toBeTrue()
        ->and(json_encode($activity->properties))->not->toContain('Old5ecretPasswordValue')
        ->and($database->fresh()->credentials_shown_at)->not->toBeNull();
});

test('a password already shown once is never shown again, only rotated', function () {
    [$server, $database, $admin] = databasePasswordSetup();
    $database->forceFill(['credentials_shown_at' => now()->subDay()])->save();

    $this->actingAs($admin)
        ->post(route('servers.databases.password.show', [$server, $database]))
        ->assertSessionHas('error', 'The password was shown once already. Rotate it to get a new one.')
        ->assertSessionMissing('databasePassword');

    expect(Activity::query()->where('description', 'database_password_shown')->count())->toBe(0);
});

test('a database Coresmith is still creating has no password to show yet', function () {
    [$server, $database, $admin] = databasePasswordSetup();
    $database->forceFill(['db_password' => null])->save();

    $this->actingAs($admin)
        ->post(route('servers.databases.password.show', [$server, $database]))
        ->assertSessionHas('error', 'Coresmith is still creating this database. Try again in a minute.')
        ->assertSessionMissing('databasePassword');

    expect($database->fresh()->credentials_shown_at)->toBeNull();
});

test('a deployer cannot see or rotate a database password, and Coresmith never dials the server', function () {
    $transport = databasePasswordTransport();
    [$server, $database, $member] = databasePasswordSetup(TeamRole::Member);

    $this->actingAs($member)->post(route('servers.databases.password.show', [$server, $database]))
        ->assertForbidden()
        ->assertSessionMissing('databasePassword');
    $this->actingAs($member)->put(route('servers.databases.password.update', [$server, $database]))->assertForbidden();

    expect($transport->calls())->toBe([])
        ->and($database->fresh()->db_password)->toBe('Old5ecretPasswordValue')
        ->and(Activity::query()->where('description', 'like', 'database_password_%')->count())->toBe(0);
});

test('a Redis database on the shared instance has no password to show or rotate', function () {
    $transport = databasePasswordTransport();
    [$server, $database, $admin] = databasePasswordSetup(type: DatabaseType::Redis);

    $this->actingAs($admin)->post(route('servers.databases.password.show', [$server, $database]))->assertNotFound();
    $this->actingAs($admin)->put(route('servers.databases.password.update', [$server, $database]))->assertNotFound();

    expect($transport->calls())->toBe([]);
});

test('a database from another server is not found for its password', function () {
    [$server, $database, $admin] = databasePasswordSetup();
    $other = Server::factory()->for($server->team)->create();

    $this->actingAs($admin)->post(route('servers.databases.password.show', [$other, $database]))->assertNotFound();
    $this->actingAs($admin)->put(route('servers.databases.password.update', [$other, $database]))->assertNotFound();
});

test('rotating sets a new password on the server, seals it, and shows it once', function () {
    $transport = databasePasswordTransport();
    [$server, $database, $admin] = databasePasswordSetup();

    $this->actingAs($admin)
        ->from(route('servers.databases.show', [$server, $database]))
        ->put(route('servers.databases.password.update', [$server, $database]))
        ->assertRedirect(route('servers.databases.show', [$server, $database]))
        ->assertSessionHas('success', 'Password rotated. Give the new one to the apps that use it.');

    $password = $database->fresh()->db_password;
    $commands = Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->get();

    expect($password)->not->toBe('Old5ecretPasswordValue')->toHaveLength(32)
        ->and(session('databasePassword'))->toBe($password)
        ->and($database->fresh()->credentials_shown_at)->not->toBeNull()
        ->and($transport->sent())->toBe([['mysql --protocol=socket', "ALTER USER 'shop_app'@'localhost' IDENTIFIED BY '{$password}';"]])
        ->and(implode("\n", $transport->commands()))->not->toContain($password)
        ->and($commands)->toHaveCount(2)
        ->and($commands->pluck('properties')->toJson())->not->toContain($password)
        ->and(Activity::query()->where('description', 'database_password_rotated')->sole()->subject?->is($database))->toBeTrue();
});

test('rotating gives the new password to the apps connected to the database, and restarts the live ones', function () {
    Queue::fake([RenewApplication::class]);
    databasePasswordTransport();
    [$server, $database, $admin] = databasePasswordSetup();
    $shop = Application::factory()->for($server->team)->for($server)->create(['name' => 'shop', 'framework' => 'laravel', 'env_variables' => "DB_PASSWORD=Old5ecretPasswordValue\n"]);
    $blog = Application::factory()->for($server->team)->for($server)->create(['name' => 'blog', 'framework' => 'laravel', 'env_variables' => null, 'current_release' => '20261216-090000']);
    $other = Application::factory()->for($server->team)->for($server)->create(['name' => 'other', 'framework' => 'laravel', 'env_variables' => "DB_PASSWORD=Old5ecretPasswordValue\n"]);
    $shop->databases()->attach($database);
    $blog->databases()->attach($database);

    $this->actingAs($admin)
        ->put(route('servers.databases.password.update', [$server, $database]))
        ->assertSessionHas('success', 'Password rotated. Restarting blog with the new one.');

    $password = (string) $database->fresh()->db_password;
    $environment = app(EnvironmentFile::class);

    expect($environment->parse((string) $shop->fresh()->env_variables))->toHaveKey('DB_PASSWORD', $password)
        ->and($environment->parse((string) $blog->fresh()->env_variables))->toHaveKey('DB_PASSWORD', $password)
        ->and($other->fresh()->env_variables)->toBe("DB_PASSWORD=Old5ecretPasswordValue\n");
    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($blog) && $job->names === []);
    Queue::assertPushed(RenewApplication::class, 1);
});

test('rotating names only the apps the person can see, and says nothing restarts when none runs', function (bool $seesAll, PowerState $power, string $said) {
    Queue::fake([RenewApplication::class]);
    databasePasswordTransport();
    [$server, $database] = databasePasswordSetup();
    $person = User::factory()->create();
    $server->team->members()->attach($person, ['role' => TeamRole::Admin->value, 'sees_everything' => $seesAll]);

    foreach (['blog', 'shop'] as $name) {
        $app = Application::factory()->for($server->team)->for($server)->create(['name' => $name, 'framework' => 'laravel', 'type' => ApplicationType::Php, 'power_state' => $power, 'current_release' => '20261216-090000']);
        $database->applications()->attach($app);
        $name === 'blog' && app(TeamAccess::class)->grant($server->team, $person, $app);
    }

    app(TeamAccess::class)->grant($server->team, $person, $database);

    $this->actingAs($person->fresh())->put(route('servers.databases.password.update', [$server, $database]))->assertSessionHas('success', $said);
})->with([
    'an admin who sees both' => [true, PowerState::Active, 'Password rotated. Restarting blog and shop with the new one.'],
    'one who sees only the blog' => [false, PowerState::Active, 'Password rotated. Restarting blog and 1 more with the new one.'],
    'both stopped' => [true, PowerState::Stopped, 'Password rotated, and blog and shop have the new one.'],
]);

test('an app that was never deployed gets the new password and nothing restarts', function () {
    Queue::fake([RenewApplication::class]);
    databasePasswordTransport();
    [$server, $database, $admin] = databasePasswordSetup();
    $database->applications()->attach(Application::factory()->for($server->team)->for($server)->create(['name' => 'shop', 'framework' => 'laravel']));

    $this->actingAs($admin)->put(route('servers.databases.password.update', [$server, $database]))->assertSessionHas('success', 'Password rotated, and shop has the new one.');
    Queue::assertNothingPushed();
});

test('a rotation the server refuses keeps the old password and says so', function () {
    databasePasswordTransport((new FakeSSHTransport)->respondTo('mysql --protocol=socket', "ERROR 1396 (HY000): Operation ALTER USER failed for 'shop_app'@'localhost'", 1));
    [$server, $database, $admin] = databasePasswordSetup();

    $this->actingAs($admin)
        ->put(route('servers.databases.password.update', [$server, $database]))
        ->assertSessionHas('error', "Coresmith couldn't change the password on {$server->name}, so the old one still works. Check the server is online, then try again.")
        ->assertSessionMissing('databasePassword');

    expect($database->fresh()->db_password)->toBe('Old5ecretPasswordValue')
        ->and(Activity::query()->where('description', 'database_password_rotated')->count())->toBe(0);
});

test('a rotation on a server Coresmith cannot reach keeps the old password', function () {
    databasePasswordTransport((new FakeSSHTransport)->refuseConnections());
    [$server, $database, $admin] = databasePasswordSetup(type: DatabaseType::Postgresql);

    $this->actingAs($admin)
        ->put(route('servers.databases.password.update', [$server, $database]))
        ->assertSessionHas('error', "Coresmith couldn't change the password on {$server->name}, so the old one still works. Check the server is online, then try again.");

    expect($database->fresh()->db_password)->toBe('Old5ecretPasswordValue');
});

test('the database page says whether the password can be shown, and to whom', function (TeamRole $role, DatabaseType $type, bool $credentials, bool $password) {
    [$server, $database, $user] = databasePasswordSetup($role, $type);

    $this->actingAs($user)
        ->get(route('servers.databases.show', [$server, $database]))
        ->assertInertia(fn($page) => $page
            ->where('can.viewCredentials', $credentials)
            ->where('database.has_password', $password)
            ->where('database.password_shown', false));
})->with([
    'an admin, mysql' => [TeamRole::Admin, DatabaseType::Mysql, true, true],
    'an admin, postgres' => [TeamRole::Admin, DatabaseType::Postgresql, true, true],
    'an admin, shared redis' => [TeamRole::Admin, DatabaseType::Redis, true, false],
    'a deployer, mysql' => [TeamRole::Member, DatabaseType::Mysql, false, true],
]);

test('a rotation while Coresmith is still working on the database says to try again, and changes nothing', function () {
    $transport = databasePasswordTransport();
    [$server, $database, $admin] = databasePasswordSetup();
    $held = $database->credentialsLock();
    $held->get();

    try {
        $this->actingAs($admin)
            ->put(route('servers.databases.password.update', [$server, $database]))
            ->assertSessionHas('error', 'Coresmith is still working on this database. Try again in a minute.')
            ->assertSessionMissing('databasePassword');
    } finally {
        $held->release();
    }

    expect($transport->calls())->toBe([])
        ->and($database->fresh()->db_password)->toBe('Old5ecretPasswordValue');
});

test('a rotation lets go of the database when it is done, even when the server refused it', function () {
    databasePasswordTransport((new FakeSSHTransport)->respondTo('ALTER USER', 'ERROR 1396 (HY000)', 1));
    [$server, $database, $admin] = databasePasswordSetup();

    $this->actingAs($admin)->put(route('servers.databases.password.update', [$server, $database]));

    expect($database->credentialsLock()->get())->toBeTrue();
});

test('the database page says once its password has been shown', function () {
    [$server, $database, $admin] = databasePasswordSetup();
    $database->forceFill(['credentials_shown_at' => now()])->save();

    $this->actingAs($admin)
        ->get(route('servers.databases.show', [$server, $database]))
        ->assertInertia(fn($page) => $page->where('database.password_shown', true));
});
