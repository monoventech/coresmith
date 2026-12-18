<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Events\DeploymentSucceeded;
use App\Jobs\BackupDatabase;
use App\Jobs\FindSqliteDatabases;
use App\Jobs\RestoreDatabase;
use App\Jobs\SendBackupOffsite;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Models\Team;
use App\Models\User;
use App\Notifications\BackupsFailedNotification;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Database\BackupWatch;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseManager;
use App\Services\Database\SqliteBackups;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\Panel\FleetSnapshot;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

const SQLITE_STAMP = '20261215023000';

function sqliteApp(string $slug = 'storefront', array $attributes = [], ?Server $server = null): Application
{
    $team = $server?->team ?? Team::factory()->create(['slug' => 'monoven']);
    $server ??= Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'last_connected_at' => now()]);

    return Application::factory()->for($team)->for($server)->create(['name' => $slug, 'slug' => $slug, 'system_user' => 'coresmith-' . substr($slug, 0, 12), 'current_release' => '20261214-101500', 'power_state' => PowerState::Active, ...$attributes]);
}

function sqlitePerson(Application $application, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $application->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function sqliteFound(Application $application, string $path = 'database/database.sqlite', int $bytes = 20480): string
{
    return "@@sqlite\t{$application->id}\t{$bytes}\t{$path}\n";
}

function sqliteThrough(FakeSSHTransport $transport, callable $work): mixed
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return $work();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function sqliteFind(FakeSSHTransport $transport, Server $server, ?Application $only = null): void
{
    sqliteThrough($transport, fn() => app()->call([new FindSqliteDatabases($server, $only?->id), 'handle']));
}

function sqliteBackup(FakeSSHTransport $transport, SqliteDatabase $database, bool $offsite = false): void
{
    sqliteThrough($transport, fn() => app()->call([new BackupDatabase($database, SQLITE_STAMP, $offsite), 'handle']));
}

/**
 * @return array{root: string, shared: string, run: Closure(string): Process}
 */
function sqliteSandbox(Application $application): array
{
    $root = sys_get_temp_dir() . '/coresmith sqlite ' . Str::random(12);
    $shared = "{$root}/apps/{$application->slug}/shared";

    foreach (["{$root}/bin", "{$root}/backups/{$application->slug}.sqlite", "{$shared}/database", "{$shared}/storage/framework"] as $folder) {
        File::ensureDirectoryExists($folder);
    }

    $tools = [
        'df' => "printf 'Filesystem 1-blocks Used Available Capacity Mounted\\n/dev/vda1 1000000000 100000000 900000000 10%% /\\n'",
        'flock' => 'exit 0',
        'chown' => 'exit 0',
        'runuser' => 'shift 3; exec "$@"',
        'timeout' => 'shift; exec "$@"',
    ];

    foreach ($tools as $name => $body) {
        File::put("{$root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/bin/{$name}", 0755);
    }

    return ['root' => $root, 'shared' => $shared, 'run' => function (string $script) use ($root): Process {
        $process = new Process(['bash', '-c', str_replace('/var/coresmith', $root, $script)], null, ['PATH' => "{$root}/bin:" . getenv('PATH')]);
        $process->run();

        return $process;
    }];
}

function sqliteFile(string $path, string $value, bool $wal = false): PDO
{
    $database = new PDO("sqlite:{$path}");
    $database->exec($wal ? 'PRAGMA journal_mode=WAL; PRAGMA wal_autocheckpoint=0' : 'PRAGMA journal_mode=DELETE');
    $database->exec('CREATE TABLE notes (body TEXT)');
    $database->prepare('INSERT INTO notes VALUES (?)')->execute([$value]);

    return $database;
}

function sqliteNote(string $path): string
{
    return (string) new PDO("sqlite:{$path}")->query('SELECT body FROM notes')->fetchColumn();
}

test('an app that keeps SQLite files gets backups of its own, named after it, and one without them gets none', function () {
    $storefront = sqliteApp();
    $blog = sqliteApp('blog', server: $storefront->server);
    sqliteApp('brochure', ['type' => ApplicationType::Static], $storefront->server);
    sqliteApp('never-deployed', ['current_release' => null], $storefront->server);
    $transport = (new FakeSSHTransport)->respondTo('finder=', sqliteFound($storefront) . sqliteFound($storefront, 'storage/jobs.sqlite3', 900));

    sqliteFind($transport, $storefront->server);

    $command = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'finder='));

    expect(SqliteDatabase::query()->sole())
        ->name->toBe('storefront.sqlite')
        ->application_id->toBe($storefront->id)
        ->server_id->toBe($storefront->server_id)
        ->team_id->toBe($storefront->team_id)
        ->status->toBe(ManagedDatabase::READY)
        ->files->toBe([['path' => 'database/database.sqlite', 'bytes' => 20480], ['path' => 'storage/jobs.sqlite3', 'bytes' => 900]])
        ->and($command)->toContain("'/var/coresmith/apps/storefront/shared'")
        ->toContain("'/var/coresmith/apps/{$blog->slug}/shared'")
        ->not->toContain('brochure')
        ->not->toContain('never-deployed');
});

test('two looks at once leave one record', function () {
    $application = sqliteApp();
    $raced = false;
    DB::listen(function (QueryExecuted $query) use ($application, &$raced): void {
        if (!$raced && str_starts_with($query->sql, 'select') && in_array($application->id, $query->bindings, true)) {
            $raced = true;
            SqliteDatabase::factory()->for($application)->create(['name' => 'storefront.sqlite']);
        }
    });

    expect(app(SqliteBackups::class)->keep($application, [['path' => 'database/database.sqlite', 'bytes' => 1]])?->name)->toBe('storefront.sqlite')
        ->and($raced)->toBeTrue()
        ->and(SqliteDatabase::query()->count())->toBe(1);
});

test('a later look updates the files, and keeps the backups of an app whose files are gone', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $application = $database->application;

    sqliteFind((new FakeSSHTransport)->respondTo('finder=', sqliteFound($application, 'database/new.sqlite', 10)), $application->server);
    expect($database->fresh()->files)->toBe([['path' => 'database/new.sqlite', 'bytes' => 10]]);

    sqliteFind(new FakeSSHTransport, $application->server);
    expect($database->fresh()->files)->toBe([['path' => 'database/new.sqlite', 'bytes' => 10]]);
});

test('an app that moved to another server takes its backups along, under a name free there', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $application = $database->application;
    $move = function (Server $to, string $slug) use ($application): void {
        $application->forceFill(['server_id' => $to->id, 'slug' => $slug])->save();
        sqliteFind((new FakeSSHTransport)->respondTo('finder=', sqliteFound($application)), $to->fresh(), $application);
    };
    [$anvil, $hammer] = Server::factory()->for($application->team)->active()->count(2)->create(['host_key_fingerprint' => null])->all();

    $move($anvil, 'storefront-2');
    expect($database->fresh())->server_id->toBe($anvil->id)->name->toBe('storefront.sqlite');

    SqliteDatabase::factory()->for(sqliteApp(server: $hammer))->create();
    $move($hammer, 'storefront-2');
    expect($database->fresh())->server_id->toBe($hammer->id)->name->toBe('storefront-2.sqlite');
});

test('a deploy looks for SQLite files, except on a static site', function (ApplicationType $type, int $times) {
    Queue::fake([FindSqliteDatabases::class]);
    $application = sqliteApp(attributes: ['type' => $type]);

    event(new DeploymentSucceeded(Deployment::factory()->for($application)->create(['server_id' => $application->server_id])));

    Queue::assertPushed(FindSqliteDatabases::class, $times);
})->with([[ApplicationType::Php, 1], [ApplicationType::Js, 1], [ApplicationType::Static, 0]]);

test('a backup copies each file as the app, then records what it holds', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create(['files' => [], 'last_backup_error' => 'Old news.']);
    $transport = (new FakeSSHTransport)->respondTo('finder=', sqliteFound($database->application));

    sqliteBackup($transport, $database);
    $script = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'finder='));

    expect($database->fresh())
        ->files->toBe([['path' => 'database/database.sqlite', 'bytes' => 20480]])
        ->last_backup_error->toBeNull()
        ->last_backup_at->not->toBeNull()
        ->and($script)->toContain("> '/var/coresmith/backups/storefront.sqlite/storefront.sqlite-" . SQLITE_STAMP . ".tar.gz.part'", "mv -f '/var/coresmith/backups/storefront.sqlite/storefront.sqlite-" . SQLITE_STAMP . ".tar.gz.part' '/var/coresmith/backups/storefront.sqlite/storefront.sqlite-" . SQLITE_STAMP . ".tar.gz'")
        ->toContain('runuser -u coresmith-storefront -- bash -c')
        ->toContain('umask 077');
});

test('a team that sends backups to S3 sends these too, and an app without files says so instead', function () {
    Queue::fake([SendBackupOffsite::class]);
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();

    sqliteBackup((new FakeSSHTransport)->respondTo('finder=', sqliteFound($database->application)), $database, offsite: true);
    Queue::assertPushed(SendBackupOffsite::class, fn(SendBackupOffsite $job): bool => $job->database->is($database) && str_ends_with($job->dumpPath, SQLITE_STAMP . '.tar.gz'));

    sqliteBackup((new FakeSSHTransport)->respondTo('finder=', SqliteBackups::NO_FILES . "\n", SqliteBackups::NO_FILES_STATUS), $database->fresh(), offsite: true);
    Queue::assertPushed(SendBackupOffsite::class, 1);

    expect($database->fresh())
        ->files->toBe([])
        ->last_backup_error->toBe('Coresmith found no SQLite files for storefront on forge-01, so there was nothing to back up. If they should be there, restore the newest backup.');
});

test('the nightly run covers them, and leaves out an app that was removed', function () {
    Queue::fake();
    $kept = SqliteDatabase::factory()->for(sqliteApp())->create();
    SqliteDatabase::factory()->for(sqliteApp('gone', server: $kept->server))->create()->application->delete();
    ManagedDatabase::factory()->for($kept->team)->for($kept->server)->create(['name' => 'shop', 'status' => ManagedDatabase::READY]);

    $this->artisan('coresmith:backup-databases')->assertSuccessful();

    Queue::assertPushed(BackupDatabase::class, 2);
    Queue::assertPushed(BackupDatabase::class, fn(BackupDatabase $job): bool => $job->database instanceof SqliteDatabase && $job->database->is($kept));
});

test('a job reads the right kind of database back from the queue', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();

    $job = unserialize(serialize(new BackupDatabase($database, SQLITE_STAMP)));

    expect($job->database)->toBeInstanceOf(SqliteDatabase::class)->name->toBe('storefront.sqlite');
});

test('they stay out of every ordinary list of databases', function () {
    $application = sqliteApp();
    $project = Project::factory()->for($application->team)->create();
    $application->forceFill(['project_id' => $project->id])->save();
    $database = SqliteDatabase::factory()->for($application)->create();
    $owner = sqlitePerson($application);

    expect(ManagedDatabase::query()->count())->toBe(0)
        ->and(ManagedDatabase::query()->find($database->id))->toBeNull()
        ->and($application->server->databases()->count())->toBe(0)
        ->and($application->team->databases()->count())->toBe(0)
        ->and($project->databases()->count())->toBe(0)
        ->and($application->databases()->count())->toBe(0)
        ->and(app(TeamAccess::class)->databases($owner, $application->team)->count())->toBe(0);
});

test('a failed backup is in the attention feed and in the email, with a link to its page', function () {
    Notification::fake();
    $database = SqliteDatabase::factory()->for(sqliteApp())->create(['last_backup_error' => "The last backup of storefront.sqlite didn't run.", 'last_backup_at' => now()->subDay()]);
    $owner = sqlitePerson($database->application);

    app(BackupWatch::class)->look();

    expect($database->fresh()->backupsInTrouble())->toBeTrue()
        ->and(collect(app(FleetSnapshot::class, ['team' => $database->team])->attention())->pluck('summary', 'subject')->all())->toBe(['storefront.sqlite' => 'not backed up']);

    Notification::assertSentTo($owner, BackupsFailedNotification::class, function (BackupsFailedNotification $notification) use ($owner): bool {
        $mail = $notification->toMail($owner);

        return $mail->subject === "storefront.sqlite wasn't backed up" && str_ends_with((string) $mail->actionUrl, '/databases/storefront.sqlite');
    });
});

test('the page shows the files and the backups, and offers nothing a file cannot do', function () {
    Queue::fake();
    $database = SqliteDatabase::factory()->for(sqliteApp(attributes: ['type' => ApplicationType::Ruby, 'framework' => 'rails']))->create([
        'files' => array_map(fn(int $number): array => ['path' => "storage/{$number}.sqlite3", 'bytes' => 2048], range(1, 12)),
        'last_backup_at' => now()->subHours(5),
    ]);

    $this->actingAs(sqlitePerson($database->application))
        ->get(route('servers.databases.show', [$database->server, $database]))
        ->assertOk()
        ->assertInertia(fn($page) => $page
            ->component('databases/Show')
            ->where('database.name', 'storefront.sqlite')
            ->where('database.type', 'sqlite')
            ->where('database.has_password', false)
            ->where('sqlite.app', 'storefront')
            ->where('sqlite.running', true)
            ->where('sqlite.rails', true)
            ->has('sqlite.files', 10)
            ->where('sqlite.files.0', ['path' => 'storage/1.sqlite3', 'size' => Formats::bytes(2048)])
            ->where('sqlite.more', 2)
            ->where('can.backup', true)
            ->where('can.restore', true)
            ->where('can.copy', false)
            ->where('can.delete', false)
            ->where('health', null)
            ->where('tunnel', null)
            ->where('apps', [])
            ->where('schedule.every', 'night'));
});

test('the app and the Databases tab both lead to it', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create(['last_backup_at' => now()->subHours(5)]);
    ManagedDatabase::factory()->for($database->team)->for($database->server)->postgres()->create(['name' => 'accounts', 'status' => ManagedDatabase::READY]);
    $owner = sqlitePerson($database->application);
    $page = route('servers.databases.show', [$database->server, $database]);

    $this->actingAs($owner)->get(route('servers.applications.show', [$database->server, $database->application]))
        ->assertInertia(fn($props) => $props->where('application.sqlite', ['href' => $page, 'last' => Formats::when($database->last_backup_at), 'failing' => false])->where('application.databases', []));

    $this->get(route('servers.databases.index', $database->server))
        ->assertInertia(fn($props) => $props
            ->has('databases', 2)
            ->where('databases.0.name', 'accounts')
            ->where('databases.1.name', 'storefront.sqlite')
            ->where('databases.1.type', 'sqlite')
            ->where('databases.1.app', 'storefront')
            ->where('databases.1.href', $page)
            ->where('notes.sqlite', true)
            ->where('notes.only_sqlite', false));
});

test('who may open, back up and restore one follows the app', function () {
    Queue::fake();
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $server = $database->server;
    $developer = sqlitePerson($database->application, TeamRole::Developer);
    $stranger = User::factory()->create();

    foreach ([$developer, $stranger] as $person) {
        $this->actingAs($person)->get(route('servers.databases.show', [$server, $database]))->assertNotFound();
        $this->actingAs($person)->post(route('servers.databases.backup', [$server, $database]))->assertNotFound();
        $this->actingAs($person)->get(route('servers.databases.backups.download', [$server, $database, SQLITE_STAMP]))->assertNotFound();
    }

    $member = sqlitePerson($database->application, TeamRole::Member);
    $database->team->members()->updateExistingPivot($member->id, ['sees_everything' => true]);

    $this->actingAs($member->fresh())->get(route('servers.databases.show', [$server, $database]))->assertOk()
        ->assertInertia(fn($page) => $page->where('can.backup', false)->where('can.restore', false)->where('can.viewCredentials', false));
    $this->post(route('servers.databases.backup', [$server, $database]))->assertForbidden();

    $database->application->forceFill(['created_by' => $developer->id])->save();

    $this->actingAs($developer->fresh())->get(route('servers.databases.show', [$server, $database]))->assertOk()
        ->assertInertia(fn($page) => $page->where('can.backup', true)->where('can.restore', true)->where('can.viewCredentials', true));
    $this->post(route('servers.databases.backup', [$server, $database]))->assertSessionHas('success', 'Backup started.');
});

test('a file has no password to show, no copy to make, and no delete while it is there', function () {
    Queue::fake();
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $at = [$database->server, $database];
    $this->actingAs(sqlitePerson($database->application));

    $this->post(route('servers.databases.password.show', $at))->assertNotFound();
    $this->put(route('servers.databases.password.update', $at))->assertNotFound();
    $this->post(route('servers.databases.copy', $at), ['stamp' => SQLITE_STAMP])->assertNotFound();
    $this->post(route('servers.databases.own-redis', $at))->assertNotFound();
    $this->delete(route('servers.databases.destroy', $at), ['confirm' => 'storefront.sqlite'])->assertNotFound();

    expect($database->fresh())->not->toBeNull();
});

test('once the files are gone its backups can be stopped', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create(['files' => []]);
    $application = $database->application;
    $this->actingAs(sqlitePerson($application));

    $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn($page) => $page->where('can.delete', true)->where('sqlite.files', []));
    $this->delete(route('servers.databases.destroy', [$database->server, $database]), ['confirm' => 'storefront.sqlite'])
        ->assertRedirect(route('servers.applications.show', [$database->server, $application]));

    expect(SqliteDatabase::withTrashed()->count())->toBe(0)
        ->and(Activity::query()->where('description', 'sqlite_backups_stopped')->sole()->subject->is($application))->toBeTrue();
});

test('a database cannot be created as SQLite from the Databases tab', function () {
    $application = sqliteApp();

    $this->actingAs(sqlitePerson($application))
        ->post(route('servers.databases.store', $application->server), ['type' => 'sqlite', 'application' => $application->id, 'privileges' => 'standard'])
        ->assertSessionHasErrors('type');
});

test('backups are listed and downloaded as archives', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $owner = sqlitePerson($database->application);
    $transport = (new FakeSSHTransport)
        ->respondTo('find ', 'storefront.sqlite-' . SQLITE_STAMP . ".tar.gz\t5\nstorefront.sqlite-20261214023000.sql.gz\t9\n")
        ->respondTo('dd if=', 'files');

    $response = sqliteThrough($transport, function () use ($database, $owner) {
        $response = $this->actingAs($owner)->get(route('servers.databases.backups.download', [$database->server, $database, SQLITE_STAMP]));

        return [$response, $response->streamedContent()];
    });

    expect($response[1])->toBe('files')
        ->and($response[0]->headers->get('Content-Disposition'))->toContain('storefront.sqlite-' . SQLITE_STAMP . '.tar.gz')
        ->and(Activity::query()->where('description', 'database_backup_downloaded')->sole()->subject->is($database->application))->toBeTrue();
});

test('a restore stops the app whatever was asked, puts the files back and starts it again', function () {
    Notification::fake();
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $application = $database->application;
    $owner = sqlitePerson($application);
    $transport = (new FakeSSHTransport)
        ->respondTo('find ', 'storefront.sqlite-' . SQLITE_STAMP . ".tar.gz\t2048\n")
        ->respondTo('finder=', sqliteFound($application));

    sqliteThrough($transport, fn() => $this->actingAs($owner)
        ->post(route('servers.databases.restore', [$database->server, $database]), ['stamp' => SQLITE_STAMP, 'name' => 'storefront.sqlite', 'stop' => []])
        ->assertSessionHas('success'));

    $commands = implode("\n", $transport->commands());
    $at = fn(string $needle): int => strpos($commands, $needle) === false ? -1 : strpos($commands, $needle);

    expect($database->fresh()->restore)->toMatchArray(['state' => 'done', 'error' => null])
        ->and($at('/.restore-' . SQLITE_STAMP . '.tar.gz'))->toBeGreaterThan(0)
        ->and($at('systemctl stop'))->toBeGreaterThan(0)
        ->and($at('gunzip -c'))->toBeGreaterThan($at('systemctl stop'))
        ->and($at('systemctl enable --now'))->toBeGreaterThan($at('gunzip -c'))
        ->and($application->fresh()->power_state)->toBe(PowerState::Active)
        ->and(Activity::query()->where('description', 'database_restored')->sole()->subject->is($application))->toBeTrue();

    Notification::assertSentTo($owner, DatabaseRestoreNotification::class);
});

test('files that went missing can still be restored, without a copy of what is not there, and are backed up at once', function () {
    Notification::fake();
    Queue::fake([BackupDatabase::class]);
    $database = SqliteDatabase::factory()->for(sqliteApp())->create(['files' => []]);
    $owner = sqlitePerson($database->application);
    $transport = (new FakeSSHTransport)->respondTo('finder=', SqliteBackups::NO_FILES . "\n", SqliteBackups::NO_FILES_STATUS);

    sqliteThrough($transport, fn() => app()->call([new RestoreDatabase($database, SQLITE_STAMP, null, 2048, [$database->application_id], (string) $owner->id), 'handle']));

    expect($database->fresh()->restore)->toMatchArray(['state' => 'done', 'safety' => null, 'error' => null]);
    Queue::assertPushed(BackupDatabase::class, fn(BackupDatabase $job): bool => $job->database->is($database) && !$job->offsite);

    $broken = (new FakeSSHTransport)->respondTo('finder=', SqliteBackups::NO_FILES . "\n", SqliteBackups::NO_FILES_STATUS)->respondTo('gunzip -c', 'gzip: unexpected end of file', 1);
    sqliteThrough($broken, fn() => app()->call([new RestoreDatabase($database->fresh(), SQLITE_STAMP, null, 2048, [$database->application_id], (string) $owner->id), 'handle']));

    expect($database->fresh()->restore['state'])->toBe('failed')
        ->and($database->fresh()->restore['error'])->toStartWith("Coresmith couldn't restore the backup from")
        ->not->toContain('copy it took first');
    Queue::assertPushed(BackupDatabase::class, 1);
});

test('a bucket is asked for the archives of the app', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    BackupDestination::factory()->for($database->team)->create(['bucket' => 'my-bucket', 'prefix' => 'backups', 'region' => 'eu-west-1', 'access_key_id' => 'AKIAEXAMPLE0000000000', 'secret_access_key' => 'an-example-secret-access-key']);
    Http::fake(['*' => Http::response('<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>backups/monoven/forge-01/storefront.sqlite/storefront.sqlite-' . SQLITE_STAMP . '.tar.gz</Key><Size>77</Size></Contents><Contents><Key>backups/monoven/forge-01/storefront.sqlite/notes.txt</Key><Size>1</Size></Contents></ListBucketResult>')]);

    $listing = sqliteThrough(new FakeSSHTransport, fn() => app(DatabaseBackups::class)->list($database->fresh()));

    expect($listing->s3Error)->toBeNull()
        ->and($listing->backups)->toHaveCount(1)
        ->and($listing->backups[0])->stamp->toBe(SQLITE_STAMP)->size->toBe(77);
});

test('a week after an app is removed, its backups on the server go with its folder', function () {
    $database = SqliteDatabase::factory()->for(sqliteApp())->create();
    $application = $database->application;
    $application->delete();
    $application->forceFill(['deleted_at' => now()->subDays(RemovedApplicationFolders::KEEP_DAYS + 1)])->saveQuietly();
    $transport = new FakeSSHTransport;

    app(RemovedApplicationFolders::class)->clear((new SSHConnection($database->server, $transport))->connect(), $database->server);

    expect(implode("\n", $transport->commands()))->toContain("rm -rf '/var/coresmith/backups/storefront.sqlite'")
        ->and(SqliteDatabase::withTrashed()->count())->toBe(0);
});

test('the real scripts copy live files whole, leave the rest, and put them back', function () {
    $application = sqliteApp();
    $database = SqliteDatabase::factory()->for($application)->create();
    ['root' => $root, 'shared' => $shared, 'run' => $run] = sqliteSandbox($application);

    try {
        $live = sqliteFile("{$shared}/database/database.sqlite", 'before', wal: true);
        sqliteFile("{$shared}/storage/jobs queue.db", 'queued');
        sqliteFile("{$shared}/storage/framework/cache.sqlite", 'disposable');
        File::put("{$shared}/storage/notes.sqlite", 'not a database');
        File::put("{$shared}/database/empty.sqlite", '');
        symlink("{$shared}/database/database.sqlite", "{$shared}/database/link.sqlite");

        $transport = new FakeSSHTransport;
        $connection = (new SSHConnection($application->server, $transport))->connect();
        $path = app(DatabaseManager::class)->backup($connection, $database, SQLITE_STAMP);
        $backup = $run((string) collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'set -o pipefail')));
        $archive = str_replace('/var/coresmith', $root, $path);

        expect($backup->getErrorOutput())->toBe('')
            ->and($backup->getExitCode())->toBe(0)
            ->and(app(SqliteBackups::class)->files($application, $backup->getOutput()))->toHaveCount(2)
            ->and(array_column(app(SqliteBackups::class)->files($application, $backup->getOutput()), 'path'))->toBe(['database/database.sqlite', 'storage/jobs queue.db'])
            ->and(substr(sprintf('%o', fileperms($archive)), -3))->toBe('600')
            ->and(glob("{$root}/apps/storefront/.sqlite-copy*"))->toBe([]);

        $live->exec("UPDATE notes SET body = 'after'");
        File::delete("{$shared}/storage/jobs queue.db");

        $restore = $run(app(SqliteBackups::class)->putBack($application, $path));
        unset($live);

        expect($restore->getErrorOutput())->toBe('')
            ->and($restore->getExitCode())->toBe(0)
            ->and(sqliteNote("{$shared}/database/database.sqlite"))->toBe('before')
            ->and(sqliteNote("{$shared}/storage/jobs queue.db"))->toBe('queued')
            ->and(file_exists("{$shared}/database/database.sqlite-wal"))->toBeFalse()
            ->and(glob("{$shared}/*/*.restoring"))->toBe([]);
    } finally {
        File::deleteDirectory($root);
    }
});

test('a file that is written to all the time is copied another way, and keeps its WAL setting', function () {
    $application = sqliteApp();
    $database = SqliteDatabase::factory()->for($application)->create();
    ['root' => $root, 'shared' => $shared, 'run' => $run] = sqliteSandbox($application);

    try {
        File::put("{$root}/bin/timeout", "#!/bin/bash\nexit 124\n");
        $live = sqliteFile("{$shared}/database/database.sqlite", 'busy', wal: true);
        $transport = new FakeSSHTransport;
        $path = app(DatabaseManager::class)->backup((new SSHConnection($application->server, $transport))->connect(), $database, SQLITE_STAMP);
        $backup = $run((string) collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'set -o pipefail')));
        (new Process(['tar', '-xzf', str_replace('/var/coresmith', $root, $path), '-C', $root]))->mustRun();

        expect($backup->getExitCode())->toBe(0)
            ->and(sqliteNote("{$root}/database/database.sqlite"))->toBe('busy')
            ->and((new PDO("sqlite:{$root}/database/database.sqlite"))->query('PRAGMA journal_mode')->fetchColumn())->toBe('wal');
    } finally {
        unset($live);
        File::deleteDirectory($root);
    }
});

test('the real scripts say when there is nothing to copy, and refuse an archive that is not theirs', function () {
    $application = sqliteApp();
    $database = SqliteDatabase::factory()->for($application)->create();
    ['root' => $root, 'shared' => $shared, 'run' => $run] = sqliteSandbox($application);

    try {
        $transport = new FakeSSHTransport;
        $path = app(DatabaseManager::class)->backup((new SSHConnection($application->server, $transport))->connect(), $database, SQLITE_STAMP);
        $script = (string) collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'set -o pipefail'));
        $empty = $run($script);

        expect($empty->getExitCode())->toBe(SqliteBackups::NO_FILES_STATUS)->and($empty->getOutput())->toContain(SqliteBackups::NO_FILES)
            ->and(file_exists(str_replace('/var/coresmith', $root, $path)))->toBeFalse();

        sqliteFile("{$shared}/database/database.sqlite", 'kept');
        File::ensureDirectoryExists("{$root}/other/database");
        File::put("{$root}/other/database/database.sqlite", 'not a database');
        (new Process(['bash', '-c', 'cd "$1/other" && tar -cf - . | gzip > "$1/backups/storefront.sqlite/storefront.sqlite-' . SQLITE_STAMP . '.tar.gz"', '_', $root]))->mustRun();

        $refused = $run(app(SqliteBackups::class)->putBack($application, $path));

        expect($refused->getExitCode())->toBe(1)
            ->and($refused->getErrorOutput())->toContain("database/database.sqlite in the backup isn't a SQLite database.")
            ->and(sqliteNote("{$shared}/database/database.sqlite"))->toBe('kept')
            ->and(glob("{$shared}/*/*.restoring"))->toBe([]);
    } finally {
        File::deleteDirectory($root);
    }
});

test('Rails keeps its cache and cable databases out, and Django names its own file', function () {
    $rails = sqliteApp('shop', ['type' => ApplicationType::Ruby, 'framework' => 'rails']);
    ['root' => $root, 'shared' => $shared, 'run' => $run] = sqliteSandbox($rails);
    $find = function (Application $application) use ($run): array {
        $transport = new FakeSSHTransport;
        app(SqliteBackups::class)->find((new SSHConnection($application->server, $transport))->connect(), [$application]);

        return array_column(app(SqliteBackups::class)->files($application, $run((string) last($transport->commands()))->getOutput()), 'path');
    };

    try {
        foreach (['production', 'production_queue', 'production_cache', 'production_cable'] as $name) {
            sqliteFile("{$shared}/storage/{$name}.sqlite3", $name);
        }

        sqliteFile("{$shared}/database/site-data", 'django');

        expect($find($rails))->toBe(['storage/production.sqlite3', 'storage/production_queue.sqlite3']);

        $rails->forceFill(['type' => ApplicationType::Python, 'framework' => 'django', 'stack' => ['sqlite_file' => 'site-data']])->save();

        expect($find($rails->fresh()))->toBe(['database/site-data', 'storage/production.sqlite3', 'storage/production_cable.sqlite3', 'storage/production_cache.sqlite3', 'storage/production_queue.sqlite3']);
    } finally {
        File::deleteDirectory($root);
    }
});
