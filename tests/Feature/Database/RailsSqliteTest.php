<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Database\AppDatabaseState;
use App\Services\Database\RailsDatabases;
use App\Services\Deployment\DatabaseFailure;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Runtime\RepositoryFacts;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\RepositoryFixture;

beforeEach(fn() => Queue::fake());

/**
 * @return array{User, Server}
 */
function railsSqliteServer(): array
{
    $team = Team::factory()->owned()->create();

    return [$team->owner->fresh(), Server::factory()->for($team)->create(['name' => 'web-01'])];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function railsSqliteAdd(User $user, Server $server, array $attributes): TestResponse
{
    return test()->actingAs($user)->post(route('servers.applications.store', $server), [
        'name' => 'Pinpoint',
        'type' => ApplicationType::Ruby->value,
        'framework' => 'rails',
        'repository_url' => 'https://github.com/acme/pinpoint.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'small',
        ...$attributes,
    ]);
}

function railsSqliteApp(): Application
{
    return Application::query()->where('name', 'Pinpoint')->firstOrFail();
}

/**
 * @return array<string, string>
 */
function railsSqliteVariables(Application $application): array
{
    return app(EnvironmentFile::class)->parse((string) $application->env_variables);
}

test('the read suggests sqlite for a rails app whose config/database.yml uses it, and names the databases it leaves without a file', function () {
    $suggestion = app(StartingEnvironment::class)->suggestion(RepositoryFixture::facts('rails-sqlite-no-files'));

    expect($suggestion)->toMatchArray(['database' => null, 'database_setting' => null, 'sqlite' => true, 'unkept' => ['primary', 'cache', 'queue'], 'missing' => ['primary', 'cache', 'queue']]);
});

test('the read names a rails database kept outside storage as unkept, though it has a file', function () {
    $facts = new RepositoryFacts(['config/database.yml' => "production:\n  adapter: sqlite3\n  database: db/production.sqlite3\n"], markers: ['config/database.yml'], complete: true);

    expect(app(StartingEnvironment::class)->suggestion($facts))->toMatchArray(['database' => null, 'sqlite' => true, 'unkept' => ['primary'], 'missing' => []]);
});

test('the read suggests the engine a rails app names in config/database.yml when its env example names none', function () {
    $facts = new RepositoryFacts(['config/database.yml' => "production:\n  adapter: postgresql\n  database: shop_production\n"], markers: ['config/database.yml'], complete: true);

    expect(app(StartingEnvironment::class)->suggestion($facts))->toMatchArray(['database' => 'postgresql', 'database_setting' => 'config/database.yml', 'sqlite' => false, 'unkept' => [], 'missing' => []]);
});

test('an env example that names a database still wins over config/database.yml', function () {
    $facts = new RepositoryFacts([
        '.env.example' => "DATABASE_URL=mysql://root@127.0.0.1/shop\n",
        'config/database.yml' => "production:\n  adapter: sqlite3\n",
    ], markers: ['config/database.yml'], complete: true);

    expect(app(StartingEnvironment::class)->suggestion($facts))->toMatchArray(['database' => 'mysql', 'database_setting' => 'DATABASE_URL', 'sqlite' => true, 'unkept' => [], 'missing' => []]);
});

test('adding a rails app on sqlite gives each production database without a file one in storage, which deploys keep', function () {
    [$owner, $server] = railsSqliteServer();
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/pinpoint.git'), 'main', '/', new RepositoryRead(RepositoryFixture::facts('rails-sqlite-no-files')));

    railsSqliteAdd($owner, $server, ['detection' => $id, 'database' => 'sqlite'])->assertSessionHasNoErrors();

    $application = railsSqliteApp();

    expect(railsSqliteVariables($application))->toMatchArray([
        'DATABASE_URL' => 'sqlite3:storage/production.sqlite3',
        'CACHE_DATABASE_URL' => 'sqlite3:storage/production_cache.sqlite3',
        'QUEUE_DATABASE_URL' => 'sqlite3:storage/production_queue.sqlite3',
    ])
        ->and(((array) $application->stack)['databases'] ?? null)->toEqual(RailsDatabases::fromFacts(RepositoryFixture::facts('rails-sqlite-no-files'))?->toArray())
        ->and(app(AppDatabaseState::class)->database($application))->toBe('sqlite');
});

test('a rails app added with None switches to sqlite in Edit setup, and each production database gets a kept file', function () {
    [$owner, $server] = railsSqliteServer();
    railsSqliteAdd($owner, $server, ['database' => 'none'])->assertSessionHasNoErrors();
    $application = railsSqliteApp();
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/pinpoint.git'), 'main', '/', new RepositoryRead(RepositoryFixture::facts('rails-sqlite-no-files')));

    expect(app(AppDatabaseState::class)->database($application))->toBe('none');

    test()->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), [
        'type' => ApplicationType::Ruby->value,
        'framework' => 'rails',
        'repository_url' => 'https://github.com/acme/pinpoint.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'small',
        'detection' => $id,
        'database' => 'sqlite',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(railsSqliteVariables($application->fresh()))->toMatchArray([
        'DATABASE_URL' => 'sqlite3:storage/production.sqlite3',
        'CACHE_DATABASE_URL' => 'sqlite3:storage/production_cache.sqlite3',
        'QUEUE_DATABASE_URL' => 'sqlite3:storage/production_queue.sqlite3',
    ])
        ->and($application->fresh()->web_directory)->toBe($application->web_directory)
        ->and(app(AppDatabaseState::class)->database($application->fresh()))->toBe('sqlite');
});

test('Edit setup weighs the database picked against what the app used before the new read, so a rails app left on None hears nothing about sqlite', function () {
    [$owner, $server] = railsSqliteServer();
    railsSqliteAdd($owner, $server, ['database' => 'none'])->assertSessionHasNoErrors();
    $application = railsSqliteApp();
    $fixture = RepositoryFixture::facts('rails-sqlite-no-files');
    $facts = new RepositoryFacts([...$fixture->files, 'config/database.yml' => "production:\n  adapter: sqlite3\n  database: storage/production.sqlite3\n"], $fixture->lockfiles, $fixture->locked, $fixture->markers, $fixture->envKeys, $fixture->complete);
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/pinpoint.git'), 'main', '/', new RepositoryRead($facts));

    test()->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), [
        'type' => ApplicationType::Ruby->value,
        'framework' => 'rails',
        'repository_url' => 'https://github.com/acme/pinpoint.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'medium',
        'detection' => $id,
        'database' => 'none',
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Saved. The next deploy uses it.');

    expect(app(AppDatabaseState::class)->database($application->fresh()))->toBe('sqlite');
});

test('sqlite is refused for a rails app whose config/database.yml uses postgresql, so nothing claims a switch that changed nothing', function (bool $editSetup) {
    [$owner, $server] = railsSqliteServer();
    $fixture = RepositoryFixture::facts('rails-sqlite-no-files');
    $facts = new RepositoryFacts([...$fixture->files, 'config/database.yml' => "production:\n  adapter: postgresql\n  database: pinpoint_production\n"], $fixture->lockfiles, $fixture->locked, $fixture->markers, $fixture->envKeys, $fixture->complete);
    $refusal = "config/database.yml uses PostgreSQL in production, so the app wouldn't use SQLite. Pick a PostgreSQL database, or switch config/database.yml to SQLite first.";

    if (!$editSetup) {
        $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/pinpoint.git'), 'main', '/', new RepositoryRead($facts));

        railsSqliteAdd($owner, $server, ['detection' => $id, 'database' => 'sqlite'])->assertSessionHasErrors(['database' => $refusal]);

        expect(Application::query()->where('name', 'Pinpoint')->exists())->toBeFalse();

        return;
    }

    railsSqliteAdd($owner, $server, ['database' => 'none'])->assertSessionHasNoErrors();
    $application = railsSqliteApp();
    $application->forceFill(['stack' => [...(array) $application->stack, 'databases' => RailsDatabases::fromFacts($facts)?->toArray()]])->save();
    $postgres = ManagedDatabase::factory()->for($server)->for($server->team)->postgres()->create(['name' => 'pinpoint', 'db_user' => 'pinpoint']);
    $application->databases()->attach($postgres->getKey());

    test()->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), [
        'type' => ApplicationType::Ruby->value,
        'framework' => 'rails',
        'repository_url' => 'https://github.com/acme/pinpoint.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'small',
        'database' => 'sqlite',
    ])->assertSessionHasErrors(['database' => $refusal]);

    expect(railsSqliteVariables($application->fresh()))->not->toHaveKey('DATABASE_URL')
        ->and(app(AppDatabaseState::class)->connected($application->fresh(), false)?->is($postgres))->toBeTrue();
})->with(['Add an app with a read' => [false], 'Edit setup with what an earlier read stored' => [true]]);

test('a rails app whose config coresmith never read gets its primary database kept', function () {
    [$owner, $server] = railsSqliteServer();

    railsSqliteAdd($owner, $server, ['repository_url' => null, 'database' => 'sqlite'])->assertSessionHasNoErrors();

    expect(railsSqliteVariables(railsSqliteApp()))->toMatchArray(['DATABASE_URL' => 'sqlite3:storage/production.sqlite3'])
        ->and(railsSqliteVariables(railsSqliteApp()))->not->toHaveKey('CACHE_DATABASE_URL');
});

test('a rails app that keeps its sqlite files in storage already needs no settings, and reads as sqlite', function () {
    $application = Application::factory()->create([
        'type' => ApplicationType::Ruby,
        'framework' => 'rails',
        'stack' => ['databases' => [['name' => 'primary', 'adapter' => 'sqlite3', 'file' => 'storage/production.sqlite3']]],
    ]);

    app(AppDatabaseChoice::class)->apply($application, 'sqlite', 'none');

    expect(railsSqliteVariables($application->fresh()))->not->toHaveKey('DATABASE_URL')
        ->and(app(AppDatabaseState::class)->database($application->fresh()))->toBe('sqlite');
});

test('a rails app reads as sqlite only when its settings or its config keep sqlite', function (array $stack, string $variables, string $state) {
    $application = Application::factory()->create(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'stack' => $stack, 'env_variables' => $variables]);

    expect(app(AppDatabaseState::class)->database($application))->toBe($state);
})->with([
    'a sqlite url' => [[], "DATABASE_URL=sqlite3:storage/production.sqlite3\n", 'sqlite'],
    'a postgresql url' => [['databases' => [['name' => 'primary', 'adapter' => 'sqlite3', 'file' => 'storage/production.sqlite3']]], "DATABASE_URL=postgresql://shop@127.0.0.1/shop\n", 'none'],
    'sqlite with no file and no url' => [['databases' => [['name' => 'primary', 'adapter' => 'sqlite3', 'file' => null]]], '', 'none'],
    'nothing known' => [[], '', 'none'],
]);

test('add an app offers sqlite kept across deploys for the frameworks coresmith keeps it for', function () {
    [$owner, $server] = railsSqliteServer();

    test()->actingAs($owner)->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('databases.sqlite', AppDatabaseChoice::SQLITE_FRAMEWORKS));

    expect(AppDatabaseChoice::SQLITE_FRAMEWORKS)->toBe(['laravel', 'rails', 'django']);
});

test('a rails migration that finds a production database with no file explains the fix', function () {
    $output = "bin/rails aborted!\nArgumentError: No database file specified. Missing argument: database (ArgumentError)\n";

    expect(DatabaseFailure::reason($output, ApplicationType::Ruby))->toBe('A production database in config/database.yml has no file, so migrations stopped and nothing was changed. In Edit setup, pick SQLite, kept across deploys, and Coresmith gives each production database a file it keeps.')
        ->and(DatabaseFailure::reason($output, ApplicationType::Php))->toBeNull();
});
