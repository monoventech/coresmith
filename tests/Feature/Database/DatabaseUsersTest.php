<?php

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Enums\TeamRole;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\DatabaseManager;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function extraUserDatabase(DatabaseType $type = DatabaseType::Postgresql, array $attributes = []): ManagedDatabase
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu']);

    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'db_user' => 'shop_app', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function extraUserMember(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $database->team_id])->save();

    return $user->fresh();
}

function extraUserTransport(?FakeSSHTransport $transport = null): FakeSSHTransport
{
    $transport ??= new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('a user is added on the server with what it may do, and its password shows once', function (DatabaseType $type, DatabaseAccess $access, array $says) {
    $database = extraUserDatabase($type);
    $owner = extraUserMember($database);
    $transport = extraUserTransport();

    $response = $this->actingAs($owner)->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => ' Analytics ', 'access' => $access->value]);

    $user = DatabaseUser::query()->sole();
    $response->assertSessionHas('success', 'Added analytics.')->assertSessionHas('databaseUser', 'analytics')->assertSessionHas('databaseUserPassword', $user->password);
    $sent = implode("\n", [...$transport->commands(), $transport->inputFor('psql') ?? '', $transport->inputFor('mysql --protocol=socket') ?? '']);

    expect($user->only(['name', 'access', 'created_by']))->toBe(['name' => 'analytics', 'access' => $access, 'created_by' => $owner->id])
        ->and(strlen((string) $user->password))->toBe(DatabaseManager::PASSWORD_LENGTH)
        ->and(implode("\n", $transport->commands()))->not->toContain($user->password)
        ->and(Activity::query()->where('description', 'database_user_added')->sole()->properties->all())->toBe(['user' => 'analytics', 'access' => $access->label()]);

    foreach ($says as $said) {
        expect($sent)->toContain($said);
    }
})->with([
    'PostgreSQL, read only' => [DatabaseType::Postgresql, DatabaseAccess::Read, ['CREATE ROLE "analytics" LOGIN', "-v 'tables=SELECT'", "-v 'sequences=SELECT'", "-v 'owner=shop_app'", "-v 'user=analytics'"]],
    'PostgreSQL, read and write' => [DatabaseType::Postgresql, DatabaseAccess::Write, ["-v 'tables=SELECT, INSERT, UPDATE, DELETE'", "-v 'sequences=SELECT, USAGE, UPDATE'"]],
    'MySQL, read only' => [DatabaseType::Mysql, DatabaseAccess::Read, ["CREATE USER 'analytics'@'localhost' IDENTIFIED BY", 'GRANT SELECT, SHOW VIEW ON `shop`.* TO']],
    'MySQL, read and write' => [DatabaseType::Mysql, DatabaseAccess::Write, ['GRANT SELECT, INSERT, UPDATE, DELETE, SHOW VIEW ON `shop`.* TO']],
]);

test('a name that would not work says why before anything runs', function (string $name, string $error) {
    $database = extraUserDatabase();
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'taken']);
    ManagedDatabase::factory()->for($database->server)->for($database->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'blog', 'db_user' => 'blog_app']);
    $transport = extraUserTransport();

    $this->actingAs(extraUserMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => $name, 'access' => 'read'])->assertSessionHasErrors(['name' => $error]);

    expect($transport->commands())->toBe([])->and(DatabaseUser::query()->count())->toBe(1);
})->with([
    'nothing' => ['', 'Give the user a name.'],
    'a quote' => ['read"er', 'Start with a letter, then use lower-case letters, numbers and underscores, up to 32 in all.'],
    'a digit first' => ['1reader', 'Start with a letter, then use lower-case letters, numbers and underscores, up to 32 in all.'],
    'too long' => [str_repeat('a', 33), 'Start with a letter, then use lower-case letters, numbers and underscores, up to 32 in all.'],
    "PostgreSQL's own" => ['pg_reader', 'PostgreSQL keeps names that start with pg_ for itself. Pick another name.'],
    'the superuser' => ['postgres', 'The database keeps that name for itself. Pick another name.'],
    'an extra user' => ['taken', 'forge-01 already has a database user called taken. Pick another name.'],
    "another app's user" => ['blog_app', 'forge-01 already has a database user called blog_app. Pick another name.'],
]);

test('one more than a database can have is refused', function () {
    $database = extraUserDatabase();
    DatabaseUser::factory()->for($database, 'database')->count(DatabaseUser::MOST)->create();

    $this->actingAs(extraUserMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'analytics', 'access' => 'read'])
        ->assertSessionHasErrors(['name' => 'shop already has 10 users of its own. Remove one first.']);
});

test('a user the server already knows, or a server that does not answer, leaves nothing behind', function (DatabaseType $type, string $output, ?string $error, ?string $says) {
    $database = extraUserDatabase($type);
    extraUserTransport((new FakeSSHTransport)->respondTo($type === DatabaseType::Mysql ? 'mysql --protocol=socket' : 'psql', $output, 1));

    $response = $this->actingAs(extraUserMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'analytics', 'access' => 'read']);

    $error === null ? $response->assertSessionHas('error', $says) : $response->assertSessionHasErrors(['name' => $error]);
    expect(DatabaseUser::query()->count())->toBe(0);
})->with([
    'PostgreSQL knows it' => [DatabaseType::Postgresql, 'ERROR:  role "analytics" already exists', 'forge-01 already has a database user called analytics. Pick another name.', null],
    'MySQL knows it' => [DatabaseType::Mysql, "ERROR 1396 (HY000) at line 1: Operation CREATE USER failed for 'analytics'@'localhost'", 'forge-01 already has a database user called analytics. Pick another name.', null],
    'something else' => [DatabaseType::Postgresql, 'psql: error: connection to server failed', null, "Coresmith couldn't add analytics on forge-01. Check the server is online, then try again."],
]);

test('a user whose access could not be given is taken off the server again', function () {
    $database = extraUserDatabase();
    $transport = extraUserTransport((new FakeSSHTransport)->respondTo("-v 'tables=SELECT'", 'ERROR:  permission denied', 1));

    $this->actingAs(extraUserMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'analytics', 'access' => 'read'])->assertSessionHas('error');

    expect(array_slice($transport->commands(), -3))->toBe((new PostgresDriver)->sendAway('shop', 'analytics'))->and(DatabaseUser::query()->count())->toBe(0);
});

test('a new password replaces the old one, and shows once', function () {
    $database = extraUserDatabase();
    $user = DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics', 'password' => 'before']);
    $transport = extraUserTransport();

    $this->actingAs(extraUserMember($database))->put(route('servers.databases.users.update', [$database->server, $database, $user]))->assertSessionHas('success', 'Password of analytics rotated.')->assertSessionHas('databaseUserPassword', $user->refresh()->password);

    expect($user->password)->not->toBe('before')->and($transport->inputFor('psql'))->toBe((new PostgresDriver)->changePassword('analytics', (string) $user->password));
});

test('removing a user ends its sessions, then takes it off the server', function (DatabaseType $type) {
    $database = extraUserDatabase($type);
    $user = DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics']);
    $transport = extraUserTransport();

    $this->actingAs(extraUserMember($database))->delete(route('servers.databases.users.destroy', [$database->server, $database, $user]))->assertSessionHas('success', 'Removed analytics.');

    expect($transport->commands())->toBe($type === DatabaseType::Mysql ? [(new MysqlDriver)->command("DROP USER IF EXISTS 'analytics'@'localhost';")] : (new PostgresDriver)->sendAway('shop', 'analytics'))
        ->and(DatabaseUser::query()->count())->toBe(0)
        ->and(Activity::query()->where('description', 'database_user_removed')->exists())->toBeTrue();
})->with([DatabaseType::Postgresql, DatabaseType::Mysql]);

test('only someone who may change the database adds, changes or removes its users', function () {
    $database = extraUserDatabase();
    $user = DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics']);
    $other = DatabaseUser::factory()->create();
    extraUserTransport();

    $this->actingAs(extraUserMember($database, TeamRole::Member));
    $this->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'more', 'access' => 'read'])->assertForbidden();
    $this->put(route('servers.databases.users.update', [$database->server, $database, $user]))->assertForbidden();
    $this->delete(route('servers.databases.users.destroy', [$database->server, $database, $user]))->assertForbidden();

    $this->actingAs(extraUserMember($database))->delete(route('servers.databases.users.destroy', [$database->server, $database, $other]))->assertNotFound();
    expect(DatabaseUser::query()->count())->toBe(2);
});

test('the page lists the users without their passwords, and leaves the card out where it has nothing to say', function () {
    $database = extraUserDatabase();
    $redis = ManagedDatabase::factory()->redis()->for($database->server)->for($database->team)->create(['status' => ManagedDatabase::READY]);
    $owner = extraUserMember($database);
    $member = extraUserMember($database, TeamRole::Member);

    $this->actingAs($member)->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('users', null));
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics', 'password' => 'NeverShown123']);

    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))->assertDontSee('NeverShown123')
        ->assertInertia(fn(AssertableInertia $page) => $page->where('users.rows.0.name', 'analytics')->where('users.rows.0.access', 'Read only')->where('users.can_change', true)->where('users.full', false)->has('users.accesses', 2));
    $this->actingAs($member)->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('users.can_change', false)->has('users.rows', 1));
    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $redis]))->assertInertia(fn(AssertableInertia $page) => $page->where('users', null));
});

test('the database Coresmith itself uses takes no users', function () {
    $database = extraUserDatabase();
    $database->server->forceFill(['runs_coresmith' => true])->save();
    app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'shop', 'username' => 'shop_app']));
    $transport = extraUserTransport();

    $this->actingAs(extraUserMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'analytics', 'access' => 'read'])->assertNotFound();
    expect($transport->commands())->toBe([]);
});

test('a restored PostgreSQL database lets its users back in before the data loads', function () {
    $database = extraUserDatabase();
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics', 'access' => DatabaseAccess::Read]);
    $transport = (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.abc\n");
    $postgres = new PostgresDriver;

    app(DatabaseManager::class)->restore((new SSHConnection($database->server, $transport))->connect(), $database, '/var/coresmith/backups/shop/shop-20261216023000.sql.gz');

    $commands = $transport->commands();
    $admit = array_search($postgres->admit('shop', 'shop_app', 'analytics', DatabaseAccess::Read), $commands, true);
    $grant = array_search($postgres->command($postgres->grant('shop', 'shop_app', PrivilegeLevel::Standard), 'shop'), $commands, true);
    expect($admit)->toBe($grant + 1)->and($commands[$admit + 1])->toContain('gunzip');
});

test('deleting a database takes its users with it, and their names are free again', function () {
    $database = extraUserDatabase();
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'blog']);
    $transport = extraUserTransport();
    $owner = extraUserMember($database);

    expect(app(DatabaseCreator::class)->freeName($database->server, 'blog', DatabaseType::Postgresql))->toBe('blog_2');

    $this->actingAs($owner)->delete(route('servers.databases.destroy', [$database->server, $database]), ['confirm' => 'shop']);

    expect(implode("\n", $transport->commands()))->toContain('DROP ROLE IF EXISTS "shop_app"')->toContain('DROP ROLE IF EXISTS "blog"')
        ->and(DatabaseUser::query()->count())->toBe(0);
});
