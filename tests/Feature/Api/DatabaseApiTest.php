<?php

declare(strict_types=1);

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Jobs\BackupDatabase;
use App\Jobs\CreateDatabase;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Jobs\RefreshTestCopy;
use App\Models\ApiToken;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\Backup;
use App\Services\Database\BackupListing;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\History\HistoryBucket;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\CloudBilling;
use Tests\Support\FakeSSHTransport;

/**
 * @return array{team: Team, server: Server, app: Application, database: ManagedDatabase}
 */
function databaseApiSetup(): array
{
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->active()->create(['name' => 'web-01', 'os_name' => 'ubuntu', 'os_version' => '24.04', 'host_key_fingerprint' => null]);
    $app = Application::factory()->for($team)->for($server)->create(['name' => 'shop', 'slug' => 'shop']);
    $database = ManagedDatabase::factory()->postgres()->for($server)->for($team)->create(['name' => 'shop', 'db_user' => 'shop', 'db_password' => 'p@ss/word', 'host' => '127.0.0.1', 'status' => ManagedDatabase::READY, 'last_backup_at' => now()->subHours(3)]);
    $database->applications()->attach($app);

    return compact('team', 'server', 'app', 'database');
}

/**
 * @param  list<Ability>  $abilities
 * @return array<string, string>
 */
function databaseApiToken(Team $team, array $abilities, TeamRole $role = TeamRole::Owner, ?User $user = null): array
{
    $user ??= User::factory()->create();
    $team->members()->syncWithoutDetaching([$user->getKey() => ['role' => $role->value]]);
    $token = $user->fresh()->createToken('ci', array_map(fn(Ability $ability): string => $ability->value, $abilities));
    ApiToken::whereKey($token->accessToken->getKey())->update(['team_id' => $team->getKey()]);

    return ['Authorization' => 'Bearer ' . $token->plainTextToken, 'Accept' => 'application/json'];
}

function databaseApiBackups(ManagedDatabase $database, string ...$stamps): void
{
    app(DatabaseBackups::class)->keep($database, new BackupListing(array_map(fn(string $stamp): Backup => new Backup($stamp, Backup::at($stamp), 2048, path: "/var/coresmith/backups/shop/shop-{$stamp}.sql.gz"), $stamps), null, null));
}

beforeEach(fn() => Queue::fake());

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('databases are listed with their state, their apps and their last backup', function () {
    ['team' => $team, 'server' => $server, 'app' => $app, 'database' => $database] = databaseApiSetup();
    SqliteDatabase::factory()->for($server)->for($team)->create(['application_id' => $app->id]);
    ManagedDatabase::factory()->create(['name' => 'theirs']);
    $headers = databaseApiToken($team, [Ability::ViewDatabase]);

    $this->withHeaders($headers)->getJson('/api/v1/databases')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 1])
        ->assertJsonPath('data.0', [
            'id' => $database->id,
            'name' => 'shop',
            'type' => 'postgresql',
            'server_id' => $server->id,
            'project_id' => null,
            'status' => 'active',
            'error' => null,
            'applications' => [['id' => $app->id, 'name' => 'shop']],
            'last_backup_at' => $database->last_backup_at->toIso8601String(),
            'last_backup_error' => null,
            'test_copy' => null,
            'created_at' => $database->created_at->toIso8601String(),
        ]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}")->assertOk()->assertJsonPath('data.name', 'shop')->assertJsonMissingPath('data.password')->assertDontSee('p@ss');
});

test('an app kept from someone is not named among those that use a database', function () {
    ['team' => $team, 'server' => $server, 'database' => $database, 'app' => $app] = databaseApiSetup();
    $member = User::factory()->create();
    $headers = databaseApiToken($team, [Ability::ViewDatabase], TeamRole::Admin, $member);
    $team->members()->updateExistingPivot($member->getKey(), ['sees_everything' => false]);
    app(TeamAccess::class)->sync($team, $member, false, [$server->id], [], withheldApplicationIds: [$app->id]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}")->assertOk()->assertJsonPath('data.applications', [])->assertDontSee($app->id);
});

test('a database whose engine is off or whose server is away says so', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::ViewDatabase]);
    DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'trouble' => DatabaseEngine::DOWN]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}")->assertJsonPath('data.status', 'down');
    $server->forceFill(['unreachable_since' => now()])->save();
    $this->withHeaders($headers)->getJson('/api/v1/databases')->assertJsonPath('data.0.status', 'away');
});

test('every endpoint asks for its own ability', function (string $method, string $path, Ability $needs) {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    $others = array_values(array_filter([Ability::ViewDatabase, Ability::CreateDatabase, Ability::BackupDatabase, Ability::RestoreDatabase, Ability::ViewDatabaseCredentials, Ability::ViewApplication], fn(Ability $ability): bool => $ability !== $needs));

    $this->withHeaders(databaseApiToken($team, $others))->json($method, '/api/v1' . str_replace('{id}', $database->id, $path))->assertForbidden()->assertJsonPath('message', "This token does not carry the {$needs->value} ability.");
})->with([
    ['GET', '/databases', Ability::ViewDatabase],
    ['GET', '/databases/{id}', Ability::ViewDatabase],
    ['POST', '/databases', Ability::CreateDatabase],
    ['GET', '/databases/{id}/connection', Ability::ViewDatabaseCredentials],
    ['GET', '/databases/{id}/backups', Ability::ViewDatabase],
    ['POST', '/databases/{id}/backups', Ability::BackupDatabase],
    ['POST', '/databases/{id}/copies', Ability::RestoreDatabase],
    ['GET', '/databases/{id}/test-copies/columns', Ability::RestoreDatabase],
    ['POST', '/databases/{id}/test-copies', Ability::RestoreDatabase],
    ['POST', '/databases/{id}/refresh', Ability::RestoreDatabase],
]);

test('databases of another team, or kept from someone, are not found', function (string $method, string $path) {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    $abilities = [Ability::ViewDatabase, Ability::BackupDatabase, Ability::RestoreDatabase, Ability::ViewDatabaseCredentials];
    $theirs = ManagedDatabase::factory()->create();
    $member = User::factory()->create();
    $hidden = ManagedDatabase::factory()->for($team)->for(Server::factory()->for($team)->active())->create();
    $headers = databaseApiToken($team, $abilities, TeamRole::Admin, $member);
    $team->members()->updateExistingPivot($member->getKey(), ['sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $member, $server);

    foreach ([$theirs, $hidden] as $database) {
        $this->withHeaders($headers)->json($method, '/api/v1' . str_replace('{id}', $database->id, $path), ['backup' => '20261217020000'])->assertNotFound();
    }
})->with([
    ['GET', '/databases/{id}'],
    ['GET', '/databases/{id}/connection'],
    ['GET', '/databases/{id}/backups'],
    ['POST', '/databases/{id}/backups'],
    ['POST', '/databases/{id}/copies'],
    ['GET', '/databases/{id}/test-copies/columns'],
    ['POST', '/databases/{id}/test-copies'],
    ['POST', '/databases/{id}/refresh'],
]);

test('one is made for an app, which has the connection before the answer comes', function () {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    $app = Application::factory()->for($team)->for($server)->create(['name' => 'blog', 'slug' => 'blog']);
    $headers = databaseApiToken($team, [Ability::CreateDatabase]);

    $made = $this->withHeaders($headers)->postJson('/api/v1/databases', ['type' => 'postgresql', 'application_id' => $app->id])->assertAccepted()
        ->assertJsonPath('data.status', 'creating')->assertJsonPath('data.name', 'blog')->assertJsonPath('data.server_id', $server->id)->assertJsonPath('data.applications.0.name', 'blog')->json('data.id');

    Queue::assertPushed(CreateDatabase::class, fn(CreateDatabase $job): bool => $job->database->id === $made);
    expect($app->fresh()->databases()->pluck('databases.id')->all())->toBe([$made])->and((string) $app->fresh()->env_variables)->toContain('blog');
});

test('what the browser refuses, the API refuses, with the same words', function (Closure $body, string $field, string $says) {
    $setup = databaseApiSetup();
    $headers = databaseApiToken($setup['team'], [Ability::CreateDatabase]);

    $this->withHeaders($headers)->postJson('/api/v1/databases', $body($setup))->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $says);
    Queue::assertNothingPushed();
})->with([
    'no app' => [fn(array $setup): array => ['type' => 'postgresql'], 'application_id', 'Name the app this database is for.'],
    'an app of another team' => [fn(array $setup): array => ['type' => 'postgresql', 'application_id' => Application::factory()->create()->id], 'application_id', 'Pick an app you can change.'],
    'an app that has one' => [fn(array $setup): array => ['type' => 'mysql', 'application_id' => $setup['app']->id], 'application_id', 'shop already uses shop.'],
    'a server of another team' => [fn(array $setup): array => ['type' => 'redis', 'application_id' => $setup['app']->id, 'server_id' => Server::factory()->active()->create()->id], 'server_id', 'Pick one of your servers.'],
    'a server that is not ready' => [fn(array $setup): array => ['type' => 'redis', 'application_id' => $setup['app']->id, 'server_id' => Server::factory()->for($setup['team'])->creating()->create(['name' => 'new-01'])->id], 'server_id', "new-01 isn't ready yet."],
    'a kind Coresmith does not have' => [fn(array $setup): array => ['type' => 'mongodb', 'application_id' => $setup['app']->id], 'type', 'Use postgresql, mysql or redis.'],
    'a version the server cannot start on' => [fn(array $setup): array => ['type' => 'postgresql', 'application_id' => $setup['app']->id, 'version' => 9, 'server_id' => Server::factory()->for($setup['team'])->active()->create(['name' => 'db-09', 'os_name' => 'ubuntu', 'os_version' => '24.04'])->id], 'version', "db-09 can't start on that version."],
]);

test('a server that holds a replica takes no new database of that kind', function () {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    $live = Server::factory()->for($team)->active()->create(['name' => 'db-01']);
    DatabaseReplica::factory()->create(['server_id' => $live->id, 'replica_server_id' => $server->id, 'type' => DatabaseType::Mysql]);
    $app = Application::factory()->for($team)->for($server)->create();

    $this->withHeaders(databaseApiToken($team, [Ability::CreateDatabase]))->postJson('/api/v1/databases', ['type' => 'mysql', 'application_id' => $app->id])->assertUnprocessable()->assertJsonPath('errors.type.0', 'web-01 holds the replica of MySQL on db-01. Create the database on db-01 instead.');
});

test('the connection comes with the password and a ready address, and the read is on record', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::ViewDatabaseCredentials]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}/connection")->assertOk()->assertExactJson(['data' => [
        'host' => '127.0.0.1', 'port' => 5432, 'database' => 'shop', 'user' => 'shop', 'password' => 'p@ss/word', 'url' => 'postgresql://shop:p%40ss%2Fword@127.0.0.1:5432/shop',
    ]]);
    $read = Activity::query()->where('description', 'database_password_read')->sole();
    expect($read->causer)->not->toBeNull()->and($read->getProperty('token'))->toBe('ci');

    $redis = ManagedDatabase::factory()->redis()->for($server)->for($team)->create(['name' => 'shop_redis', 'db_user' => null, 'db_password' => 'secret', 'port' => 6380, 'status' => ManagedDatabase::READY]);
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$redis->id}/connection")->assertJsonPath('data.url', 'redis://default:secret@127.0.0.1:6380')->assertJsonPath('data.user', 'default')->assertJsonPath('data.database', null);
    $shared = ManagedDatabase::factory()->redis()->for($server)->for($team)->create(['name' => 'cache', 'db_user' => null, 'db_password' => null, 'status' => ManagedDatabase::READY]);
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$shared->id}/connection")->assertJsonPath('data.url', 'redis://127.0.0.1:6379')->assertJsonPath('data.user', null)->assertJsonPath('data.password', null);

    $database->forceFill(['status' => ManagedDatabase::CREATING])->save();
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}/connection")->assertConflict()->assertJsonPath('message', "shop isn't ready yet. Try again in a minute.");
});

test('a role that may not read passwords cannot get one with any token', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();

    $this->withHeaders(databaseApiToken($team, [Ability::ViewDatabaseCredentials], TeamRole::Member))->getJson("/api/v1/databases/{$database->id}/connection")->assertForbidden()->assertDontSee('p@ss');
});

test('its backups are listed newest first, a page at a time', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261215020000.sql.gz\t2048\nshop-20261217020000.sql.gz\t2048\nshop-20261216020000.sql.gz\t2048\n"));
    $headers = databaseApiToken($team, [Ability::ViewDatabase]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}/backups?per_page=2")->assertOk()->assertJsonPath('meta', ['page' => 1, 'per_page' => 2, 'total' => 3, 'error' => null])
        ->assertJsonPath('data.0', ['id' => '20261217020000', 'created_at' => '2026-12-17T02:00:00+00:00', 'bytes' => 2048, 'on_server' => true, 'in_s3' => false]);
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}/backups?per_page=2&page=2")->assertJsonPath('data.*.id', ['20261215020000']);
});

test('a backup that cannot be listed is an error, never an empty list', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());

    $this->withHeaders(databaseApiToken($team, [Ability::ViewDatabase]))->getJson("/api/v1/databases/{$database->id}/backups")->assertStatus(503)->assertJsonPath('message', "Coresmith couldn't reach web-01 to list its backups.");
});

test('a backup starts and can be found by its ID', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::BackupDatabase]);

    $id = $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/backups")->assertAccepted()->json('data.id');
    Queue::assertPushed(BackupDatabase::class, fn(BackupDatabase $job): bool => $job->database->is($database) && $job->timestamp === $id);

    $database->forceFill(['restore' => ['state' => 'running']])->save();
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/backups")->assertConflict()->assertJsonPath('message', 'Wait for the restore of shop to finish, then back up.');

    $redis = ManagedDatabase::factory()->redis()->for($server)->for($team)->create(['status' => ManagedDatabase::READY]);
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$redis->id}/backups")->assertUnprocessable()->assertJsonPath('message', 'Coresmith backs up PostgreSQL and MySQL databases, not Redis.');
});

test('a backup becomes a new database, and the one it came from stays as it is', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $headers = databaseApiToken($team, [Ability::RestoreDatabase]);

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000'])->assertAccepted()->assertJsonPath('data.name', 'shop_copy')->assertJsonPath('data.status', 'creating')->assertJsonPath('data.server_id', $server->id);
    Queue::assertPushed(FillNewDatabase::class, 1);
    expect($database->fresh()->restoring())->toBeFalse();

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20200101000000'])->assertUnprocessable()->assertJsonPath('errors.backup.0', "No finished backup has that ID. A new backup appears in the list when it's done, so wait for it there and try again.");
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies")->assertUnprocessable()->assertJsonPath('errors.backup.0', "Send the backup's ID from the list of backups.");
});

test("a deploy's log takes the ability to read logs", function () {
    ['team' => $team, 'app' => $app] = databaseApiSetup();
    $deployment = $app->deployments()->create(['log' => 'npm ci done', 'triggered_by' => null]);
    $path = "/api/v1/applications/{$app->id}/deployments/{$deployment->id}";

    $this->withHeaders(databaseApiToken($team, [Ability::ViewApplication]))->getJson($path)->assertOk()->assertJsonMissingPath('data.log')->assertDontSee('npm ci done');
    $this->app['auth']->forgetGuards();
    $this->withHeaders(databaseApiToken($team, [Ability::ViewApplication, Ability::ViewApplicationLogs]))->getJson($path)->assertJsonPath('data.log', 'npm ci done');
});

test('databases on a server that was taken away are not found', function (string $method, string $path) {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::ViewDatabase, Ability::BackupDatabase, Ability::RestoreDatabase, Ability::ViewDatabaseCredentials]);
    $server->delete();

    $this->withHeaders($headers)->json($method, '/api/v1' . str_replace('{id}', $database->id, $path), ['backup' => '20261217020000'])->assertNotFound()->assertDontSee('p@ss');
    Queue::assertNothingPushed();
})->with([
    ['GET', '/databases/{id}'],
    ['GET', '/databases/{id}/connection'],
    ['GET', '/databases/{id}/backups'],
    ['POST', '/databases/{id}/backups'],
    ['POST', '/databases/{id}/copies'],
]);

test('what is not found reads the same whatever the reason, with or without asking for JSON', function () {
    ['team' => $team] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::ViewDatabase]);
    $unknown = strtolower((string) Str::ulid());

    foreach ([$unknown, ManagedDatabase::factory()->create()->id] as $id) {
        $this->withHeaders($headers)->getJson("/api/v1/databases/{$id}")->assertNotFound()->assertExactJson(['message' => "There's nothing with that ID that this token can see."]);
    }

    $this->withHeaders(['Authorization' => $headers['Authorization']])->get("/api/v1/databases/{$unknown}")->assertNotFound()->assertExactJson(['message' => "There's nothing with that ID that this token can see."]);
    $this->app['auth']->forgetGuards();
    $this->withHeaders(databaseApiToken($team, [Ability::ViewApplication]))->getJson("/api/v1/databases/{$unknown}")->assertForbidden()->assertJsonPath('message', 'This token does not carry the database.view ability.');
});

test('a page size that is not a number gives the usual page', function () {
    ['team' => $team] = databaseApiSetup();

    $this->withHeaders(databaseApiToken($team, [Ability::ViewDatabase]))->getJson('/api/v1/databases?per_page=abc')->assertJsonPath('meta.per_page', 25);
});

test('a password read through the API counts as shown, and a connection without one is not on record', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::ViewDatabaseCredentials]);
    $shared = ManagedDatabase::factory()->redis()->for($server)->for($team)->create(['name' => 'cache', 'db_user' => null, 'db_password' => null, 'status' => ManagedDatabase::READY]);

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}/connection")->assertOk();
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$shared->id}/connection")->assertOk();

    expect($database->fresh()->credentials_shown_at)->not->toBeNull()
        ->and(Activity::query()->where('description', 'database_password_read')->pluck('subject_id')->all())->toBe([$database->id]);
});

test('the database Coresmith itself uses is not backed up from here', function () {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']));
    $server->forceFill(['runs_coresmith' => true])->save();
    $own = ManagedDatabase::factory()->postgres()->for($server)->for($team)->create(['name' => 'coresmith', 'db_user' => 'coresmith', 'status' => ManagedDatabase::READY]);

    $this->withHeaders(databaseApiToken($team, [Ability::BackupDatabase]))->postJson("/api/v1/databases/{$own->id}/backups")->assertUnprocessable()->assertJsonPath('message', "coresmith is the database Coresmith itself uses, and Coresmith's own backups cover it.");
    Queue::assertNothingPushed();
});

test('two backups asked for in the same second are one backup', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    $headers = databaseApiToken($team, [Ability::BackupDatabase]);
    $this->freezeTime();

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/backups")->assertAccepted();
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/backups")->assertConflict()->assertJsonPath('message', 'A backup of shop started a moment ago. Wait a second, then try again.');
    Queue::assertPushed(BackupDatabase::class, 1);
});

test('a second PostgreSQL database takes the version the server runs, and names it when asked for another', function () {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'version' => '17.2']);
    $headers = databaseApiToken($team, [Ability::CreateDatabase]);
    $blog = Application::factory()->for($team)->for($server)->create(['name' => 'blog', 'slug' => 'blog']);
    $wiki = Application::factory()->for($team)->for($server)->create(['name' => 'wiki', 'slug' => 'wiki']);

    $this->withHeaders($headers)->postJson('/api/v1/databases', ['type' => 'postgresql', 'application_id' => $blog->id, 'version' => 17])->assertAccepted();
    $this->withHeaders($headers)->postJson('/api/v1/databases', ['type' => 'postgresql', 'application_id' => $wiki->id, 'version' => 16])->assertUnprocessable()
        ->assertJsonPath('errors.version.0', 'web-01 already runs PostgreSQL 17, so a new database there uses 17. Leave version out, or pick another server.');
});

test('IDs in the body are read whatever their case', function () {
    ['team' => $team, 'server' => $server] = databaseApiSetup();
    $blog = Application::factory()->for($team)->for($server)->create(['name' => 'blog', 'slug' => 'blog']);

    $this->withHeaders(databaseApiToken($team, [Ability::CreateDatabase]))->postJson('/api/v1/databases', ['type' => 'redis', 'application_id' => strtoupper($blog->id), 'server_id' => strtoupper($server->id)])->assertAccepted()->assertJsonPath('data.name', 'blog_redis');
});

test('an Admin who sees only one database still sees the copy they make of it', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $admin = User::factory()->create();
    $headers = databaseApiToken($team, [Ability::RestoreDatabase, Ability::ViewDatabase], TeamRole::Admin, $admin);
    $team->members()->updateExistingPivot($admin->getKey(), ['sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $admin, $database);

    $copy = $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000'])->assertAccepted()->json('data.id');

    $this->withHeaders($headers)->getJson("/api/v1/databases/{$copy}")->assertOk()->assertJsonPath('data.name', 'shop_copy');
    $this->withHeaders($headers)->getJson('/api/v1/databases')->assertJsonPath('data.*.name', ['shop', 'shop_copy']);
});

test('a Developer copies only the databases they added', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $developer = User::factory()->create();
    $headers = databaseApiToken($team, [Ability::RestoreDatabase], TeamRole::Developer, $developer);
    app(TeamAccess::class)->grant($team, $developer, $database);

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000'])->assertForbidden()->assertJsonPath('message', 'You can copy only the databases you added.');

    $database->forceFill(['created_by' => $developer->id])->save();
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000'])->assertAccepted();
});

test('a copy for a server that is away can wait, and one for a server that cannot take it cannot', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $headers = databaseApiToken($team, [Ability::RestoreDatabase]);
    $away = Server::factory()->for($team)->active()->create(['name' => 'db-02', 'unreachable_since' => now()]);

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000', 'server_id' => $away->id])->assertConflict()->assertJsonPath('errors.server_id.0', "db-02 isn't answering.");
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/copies", ['backup' => '20261217020000', 'server_id' => strtolower((string) Str::ulid())])->assertUnprocessable()->assertJsonPath('errors.server_id.0', 'Pick a server from the list.');
    Queue::assertNothingPushed();
});

test('an app kept from someone is one they cannot add a database to', function () {
    ['team' => $team, 'server' => $server, 'app' => $app] = databaseApiSetup();
    $admin = User::factory()->create();
    $headers = databaseApiToken($team, [Ability::CreateDatabase], TeamRole::Admin, $admin);
    $team->members()->updateExistingPivot($admin->getKey(), ['sees_everything' => false]);
    app(TeamAccess::class)->sync($team, $admin, false, [$server->id], [], withheldApplicationIds: [$app->id]);

    $this->withHeaders($headers)->postJson('/api/v1/databases', ['type' => 'redis', 'application_id' => $app->id])->assertUnprocessable()->assertJsonPath('errors.application_id.0', 'Pick an app you can change.');
    Queue::assertNothingPushed();
});

test('a test copy is made over the API with the columns it hides, and its JSON says what it is a copy of', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $headers = databaseApiToken($team, [Ability::RestoreDatabase, Ability::ViewDatabase]);
    $hides = [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']];

    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'newest'])->assertUnprocessable()->assertJsonPath('errors.hides.0', 'Send hides as a list of columns, each with a table, a column and as: email, text or empty.');
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'yesterday', 'hides' => []])->assertUnprocessable()->assertJsonPath('errors.from.0', 'Send newest, now or moment as from.');
    $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'newest', 'hides' => $hides])->assertAccepted()
        ->assertJsonPath('data.name', 'shop_test')->assertJsonPath('data.status', 'creating')->assertJsonPath('data.server_id', $server->id)->assertJsonPath('data.state', 'filling');

    Queue::assertPushed(FillNewDatabase::class, 1);
    $copy = ManagedDatabase::query()->where('name', 'shop_test')->sole();
    $look = fn() => $this->withHeaders($headers)->getJson("/api/v1/databases/{$copy->id}")->assertOk();
    $look()->assertJsonPath('data.test_copy.of', $database->id)->assertJsonPath('data.test_copy.of_name', 'shop')
        ->assertJsonPath('data.test_copy.hides', $hides)->assertJsonPath('data.test_copy.state', 'filling')->assertJsonPath('data.test_copy.error', null)->assertJsonPath('data.test_copy.refreshed_at', null);
    $this->withHeaders($headers)->getJson("/api/v1/databases/{$database->id}")->assertJsonPath('data.test_copy', null);

    $copy->forceFill(['restore' => [...$copy->restore, 'state' => 'done']])->save();
    $look()->assertJsonPath('data.test_copy.state', 'ready');
    $copy->forceFill(['restore' => [...$copy->restore, 'state' => 'failed', 'error' => "users.email isn't in shop's data any more, so Coresmith emptied shop_test."]])->save();
    $look()->assertJsonPath('data.test_copy.state', 'failed')->assertJsonPath('data.test_copy.error', "users.email isn't in shop's data any more, so Coresmith emptied shop_test.");
    $copy->forceFill(['restore' => null, 'branch' => [...$copy->branch, 'filling' => true]])->save();
    $look()->assertJsonPath('data.test_copy.state', 'failed')->assertJsonPath('data.test_copy.error', "Coresmith couldn't hide shop_test's data or empty it, so nobody can sign in to it. Refresh it to try again, or delete it.");

    $database->delete();
    $look()->assertJsonPath('data.test_copy.of', null)->assertJsonPath('data.test_copy.of_name', 'shop');
});

test('a test copy over the API refuses a bad shape of hides, an unknown server and a minute Coresmith never kept', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $headers = databaseApiToken($team, [Ability::RestoreDatabase]);
    $make = fn(array $body) => $this->withHeaders($headers)->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'newest', 'hides' => [], ...$body]);

    $make(['hides' => [['table' => 'users', 'column' => 'email', 'as' => 'blur']]])->assertUnprocessable()->assertJsonValidationErrors(['hides.0.as' => 'Send hides as a list of columns, each with a table, a column and as: email, text or empty.']);
    $make(['hides' => array_fill(0, 201, ['table' => 'users', 'column' => 'email', 'as' => 'email'])])->assertUnprocessable()->assertJsonValidationErrors(['hides' => 'Send 200 columns at most in hides.']);
    $make(['server_id' => strtolower((string) Str::ulid())])->assertUnprocessable()->assertJsonValidationErrors(['server_id' => 'Pick a server from the list.']);
    $make(['from' => 'moment', 'moment' => '2026-12-10T11:00'])->assertUnprocessable()->assertJsonValidationErrors(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
    Queue::assertNothingPushed();
});

test('a plan without test copies is refused over the API with the same words as the browser', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Starter)->create();
    $database = ManagedDatabase::factory()->postgres()->for(Server::factory()->for($team)->active())->for($team)->create(['name' => 'shop', 'status' => ManagedDatabase::READY]);

    $this->withHeaders(databaseApiToken($team, [Ability::RestoreDatabase]))->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'now', 'hides' => []])
        ->assertUnprocessable()->assertJsonPath('message', 'Test copies are part of Pro and Business.');
    Queue::assertNothingPushed();
});

test('a test copy over the API from a kept minute is rebuilt from it', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    $database->forceFill(['created_at' => now()->subDays(3)])->save();
    $destination = BackupDestination::factory()->create(['team_id' => $team->id]);
    $history = DatabaseHistory::query()->create(['server_id' => $database->server_id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder', 'segment_bytes' => 16_777_216, 'major' => 17]);
    $kept = $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid()), 'line' => 'line', 'bucket' => $history->bucket, 'folder' => 'folder', 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [2048], 'bytes' => 2048, 'data_bytes' => 2048, 'taken_at' => now()->subDay(), 'covers_until' => now()->subMinute()]);
    $moment = now()->subHours(2)->utc()->format('Y-m-d\TH:i');

    $this->withHeaders(databaseApiToken($team, [Ability::RestoreDatabase]))->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'moment', 'moment' => $moment, 'hides' => []])->assertAccepted()->assertJsonPath('data.name', 'shop_test');

    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->copy === (string) $kept->id && $job->database->name === 'shop_test');
});

test('a backup made now takes a token that may back up, and stopping apps one that may change them', function () {
    ['team' => $team, 'server' => $server, 'database' => $database, 'app' => $app] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $copy = ManagedDatabase::factory()->postgres()->for($server)->for($team)->create(['name' => 'shop_test', 'db_user' => 'shop_test', 'status' => ManagedDatabase::READY, 'branch' => ['of' => (string) $database->id, 'of_name' => 'shop', 'from' => 'newest', 'hides' => [], 'made_at' => now()->toIso8601String(), 'refreshed_at' => null]]);
    $restoreOnly = databaseApiToken($team, [Ability::RestoreDatabase]);

    $this->withHeaders($restoreOnly)->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'now', 'hides' => []])
        ->assertForbidden()->assertJsonPath('message', 'This token does not carry the database.backup ability, which a backup made now needs.');
    $this->withHeaders($restoreOnly)->postJson("/api/v1/databases/{$copy->id}/refresh", ['from' => 'newest', 'stop' => [$app->id]])
        ->assertForbidden()->assertJsonPath('message', 'This token does not carry the application.update ability, which stopping apps needs.');
    Queue::assertNothingPushed();
});

test('a Developer stops only the apps they may change, and refreshes only copies of databases they may restore', function () {
    ['team' => $team, 'server' => $server, 'database' => $database, 'app' => $app] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $developer = User::factory()->create();
    $headers = databaseApiToken($team, [Ability::RestoreDatabase, Ability::UpdateApplication], TeamRole::Developer, $developer);
    $copy = ManagedDatabase::factory()->postgres()->for($server)->for($team)->create(['name' => 'shop_test', 'db_user' => 'shop_test', 'status' => ManagedDatabase::READY, 'created_by' => $developer->id, 'branch' => ['of' => (string) $database->id, 'of_name' => 'shop', 'from' => 'newest', 'hides' => [], 'made_at' => now()->toIso8601String(), 'refreshed_at' => null]]);
    $refresh = fn(array $body) => $this->withHeaders($headers)->postJson("/api/v1/databases/{$copy->id}/refresh", ['from' => 'newest', ...$body]);

    $refresh([])->assertForbidden()->assertJsonPath('message', 'You can refresh only the test copies you may restore, of databases you may restore.');
    $database->forceFill(['created_by' => $developer->id])->save();
    $refresh(['stop' => [$app->id]])->assertUnprocessable()->assertJsonValidationErrors(['stop.0' => 'Only apps on web-01, or connected to shop_test, can be stopped.']);
    app(TeamAccess::class)->grant($team, $developer, $app);
    $refresh(['stop' => [$app->id]])->assertUnprocessable()->assertJsonValidationErrors(['stop.0' => "You can't stop shop, so leave it out of stop."]);
    $app->forceFill(['created_by' => $developer->id])->save();
    $refresh(['stop' => [$app->id]])->assertAccepted();

    Queue::assertPushed(RefreshTestCopy::class, fn(RefreshTestCopy $job): bool => $job->stop === [$app->id]);
});

test('a test copy refreshes over the API without a typed name, once at a time, and only a test copy can', function () {
    ['team' => $team, 'server' => $server, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('-maxdepth 1 -type f', "shop-20261217020000.sql.gz\t2048\n"));
    $copy = ManagedDatabase::factory()->postgres()->for($server)->for($team)->create(['name' => 'shop_test', 'db_user' => 'shop_test', 'status' => ManagedDatabase::READY, 'branch' => ['of' => (string) $database->id, 'of_name' => 'shop', 'from' => 'newest', 'hides' => [], 'made_at' => now()->toIso8601String(), 'refreshed_at' => null]]);
    $elsewhere = Application::factory()->for($team)->for(Server::factory()->for($team)->active())->create();
    $headers = databaseApiToken($team, [Ability::RestoreDatabase]);
    $refresh = fn(array $body, ?ManagedDatabase $on = null) => $this->withHeaders($headers)->postJson('/api/v1/databases/' . ($on ?? $copy)->id . '/refresh', $body);

    $refresh(['from' => 'newest'], $database)->assertUnprocessable()->assertJsonPath('message', "shop isn't a test copy, so there's nothing to refresh it from.");
    $refresh(['from' => 'newest', 'stop' => [$elsewhere->id]])->assertUnprocessable()->assertJsonValidationErrors(['stop.0' => 'Only apps on web-01, or connected to shop_test, can be stopped.']);
    $refresh(['from' => 'newest', 'hides' => [['table' => 'users', 'column' => 'email', 'as' => 'text']]])->assertAccepted()->assertJsonPath('data.state', 'filling');
    $refresh(['from' => 'newest'])->assertConflict()->assertJsonPath('message', "shop_test is already being filled. Try again once it's done.");

    Queue::assertPushed(RefreshTestCopy::class, fn(RefreshTestCopy $job): bool => $job->copy->is($copy) && $job->from === 'newest' && $job->hides == [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'text']]);
    $copy->forceFill(['restore' => null])->save();
    $database->delete();
    $refresh(['from' => 'newest'])->assertUnprocessable()->assertJsonPath('message', "shop is gone, so shop_test can't be refreshed.");
});

test('a Developer makes test copies only of the databases they added', function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    $developer = User::factory()->create();
    app(TeamAccess::class)->grant($team, $developer, $database);

    $this->withHeaders(databaseApiToken($team, [Ability::RestoreDatabase], TeamRole::Developer, $developer))->postJson("/api/v1/databases/{$database->id}/test-copies", ['from' => 'now', 'hides' => []])
        ->assertForbidden()->assertJsonPath('message', 'You can make test copies only of the databases you added.');
    Queue::assertNothingPushed();
});

test("a source's columns need its server to answer, and one that does not is a 503 that says so", function () {
    ['team' => $team, 'database' => $database] = databaseApiSetup();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());

    $this->withHeaders(databaseApiToken($team, [Ability::RestoreDatabase]))->getJson("/api/v1/databases/{$database->id}/test-copies/columns")
        ->assertStatus(503)->assertJsonPath('message', "Coresmith couldn't read shop's columns, because web-01 didn't answer. Try again once it does, or use Restore as a new database for a plain copy.");
});
