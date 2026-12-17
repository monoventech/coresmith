<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Jobs\CheckDomainReach;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\MissingExtension;
use App\Services\Database\PostgresExtensions;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Runtime\AsdfManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Bus::fake([CheckDomainReach::class]));

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function missingExtensionApplication(string $system = 'ubuntu', bool $database = true, array $attributes = []): Application
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'os_name' => $system, 'os_version' => '24.04', 'host_key_fingerprint' => null]);
    $application = Application::factory()->for($server)->for($server->team)->create(['type' => ApplicationType::Php, 'framework' => 'laravel', 'php_version' => '8.5.5', 'run_migrations' => true, ...$attributes]);

    if ($database) {
        $application->databases()->attach(ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'status' => ManagedDatabase::READY]));
    }

    return $application;
}

function missingExtensionUser(Application $application, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $application->team_id]);
    $application->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

test('the extension is read from what each framework prints', function (string $output, ?string $name) {
    expect(MissingExtension::name($output))->toBe($name);
})->with([
    'Laravel, not installed' => ['SQLSTATE[0A000]: Feature not supported: 7 ERROR:  extension "vector" is not available', 'vector'],
    'Laravel, not turned on' => ['SQLSTATE[42704]: Undefined object: 7 ERROR:  type "vector" does not exist (Connection: pgsql, SQL: create table "chunks"', 'vector'],
    'Rails' => ["PG::UndefinedObject: ERROR:  type \"citext\" does not exist\nLINE 1: ...", 'citext'],
    'Django' => ['django.db.utils.ProgrammingError: type "geometry" does not exist', 'postgis'],
    'Django, a function' => ['psycopg.errors.UndefinedFunction: function st_makepoint(double precision, double precision) does not exist', 'postgis'],
    'Prisma' => ["Database error code: 42704\n\nDatabase error:\nERROR: type \"halfvec\" does not exist", 'vector'],
    'Go' => ['pq: function uuid_generate_v4() does not exist', 'uuid-ossp'],
    'a random token' => ['ERROR:  function gen_random_bytes(integer) does not exist', 'pgcrypto'],
    'a trigram index' => ['ERROR:  operator class "gin_trgm_ops" does not exist for access method "gin"', 'pg_trgm'],
    'a vector index' => ['ERROR:  operator class "vector_cosine_ops" does not exist for access method "hnsw"', 'vector'],
    'an exclusion' => ['ERROR:  data type integer has no default operator class for access method "gist"', 'btree_gist'],
    'a schema in front' => ['ERROR:  type "public.hstore" does not exist', 'hstore'],
    'one nobody offers' => ['ERROR:  extension "timescaledb" is not available', 'timescaledb'],
    'one for the postgres user only' => ['ERROR:  permission denied to create extension "pg_stat_statements"', 'pg_stat_statements'],
    "the app's own type" => ['ERROR:  type "order_status" does not exist', null],
    "the app's own function" => ['ERROR:  function total(integer) does not exist', null],
    'anything else' => ['ERROR:  relation "users" does not exist', null],
]);

test('every extension that a missing type or function points to is one Coresmith offers', function () {
    $known = array_keys((new ReflectionClass(MissingExtension::class))->getConstant('BY_WHAT_IT_BRINGS'));

    expect(array_diff($known, PostgresExtensions::names()))->toBe([]);
});

test('the reason says where to turn it on, or that it is up to you', function (string $system, bool $database, string $output, string $reason) {
    expect(MissingExtension::reason($output, missingExtensionApplication($system, $database)))->toBe($reason);
})->with([
    'pgvector on Ubuntu' => ['ubuntu', true, 'extension "vector" is not available', "It needs pgvector, a PostgreSQL extension that isn't on in shop. Turn it on under Extensions on that database's page, then deploy again."],
    'one that comes with PostgreSQL, on Rocky' => ['rocky', true, 'type "citext" does not exist', "It needs citext, a PostgreSQL extension that isn't on in shop. Turn it on under Extensions on that database's page, then deploy again."],
    'pgvector on Rocky' => ['rocky', true, 'type "vector" does not exist', "It needs pgvector, a PostgreSQL extension Coresmith can't turn on in shop. On forge-01, install it and run CREATE EXTENSION \"vector\" in shop as the postgres user, then deploy again."],
    'one nobody offers' => ['ubuntu', true, 'extension "timescaledb" is not available', "It needs timescaledb, a PostgreSQL extension Coresmith can't turn on in shop. On forge-01, install it and run CREATE EXTENSION \"timescaledb\" in shop as the postgres user, then deploy again."],
    'a database elsewhere' => ['ubuntu', false, 'type "vector" does not exist', "It needs pgvector, a PostgreSQL extension that isn't on in the app's database. Turn it on there, then deploy again."],
]);

test('a deploy that fails for want of an extension offers to turn it on', function (array $attributes, string $step) {
    $application = missingExtensionApplication(attributes: $attributes);
    $deployment = Deployment::factory()->for($application)->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo($step, "SQLSTATE[42704]: Undefined object: 7 ERROR:  type \"vector\" does not exist\n", 1);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    rescue(fn() => (new DeployApplication($deployment, '20261217090000'))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager)), report: false);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toStartWith("It needs pgvector, a PostgreSQL extension that isn't on in shop.");

    $page = fn(User $viewer, ?string $href) => $this->actingAs($viewer)->get(route('servers.applications.deployments.show', [$application->server, $application, $deployment]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('deployment.missing_extension', ['name' => 'vector', 'label' => 'pgvector'])->where('application.extensions_href', $href)->etc());
    $owner = missingExtensionUser($application);
    $page($owner, route('servers.databases.show', [$application->server, $application->databases()->sole(), 'deploy' => $deployment->id]));
    $page(missingExtensionUser($application, TeamRole::Member), null);
})->with([
    'the migration step' => [[], 'artisan migrate'],
    'a deploy script' => [['custom_blueprint' => "php artisan migrate --force\n"], 'coresmith-blueprint-'],
]);

test('a deploy that failed for another reason, or went well, offers nothing', function (DeploymentStatus $status, string $log) {
    $application = missingExtensionApplication();
    $deployment = Deployment::factory()->for($application)->create(['status' => $status, 'log' => $log]);

    $this->actingAs(missingExtensionUser($application))->get(route('servers.applications.deployments.show', [$application->server, $application, $deployment]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('deployment.missing_extension', null)->etc());
})->with([
    'another reason' => [DeploymentStatus::Failed, 'ERROR:  relation "users" does not exist'],
    'it went well' => [DeploymentStatus::Succeeded, 'NOTICE: type "vector" does not exist, skipping'],
]);

test("the database's page says what the deploy needs and leads back to it", function (array $query, ?string $name, bool $back) {
    $application = missingExtensionApplication();
    $database = $application->databases()->sole();
    $deployment = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Failed]);
    $elsewhere = Deployment::factory()->for(missingExtensionApplication())->create(['status' => DeploymentStatus::Failed]);
    $query = array_map(fn(mixed $value): mixed => match ($value) {
        'its own' => $deployment->id,
        "someone else's" => $elsewhere->id,
        default => $value,
    }, $query);

    $this->actingAs(missingExtensionUser($application))->get(route('servers.databases.show', [$application->server, $database, ...$query]))->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->where('needed_extension', $name === null ? null : [
            'name' => $name,
            'label' => PostgresExtensions::about($name)['label'],
            'deploy_href' => $back ? route('servers.applications.deployments.show', [$application->server, $application, $deployment]) : null,
        ])->etc());
})->with([
    'the deploy it came from' => [['extension' => 'vector', 'deploy' => 'its own'], 'vector', true],
    "another team's deploy" => [['extension' => 'vector', 'deploy' => "someone else's"], 'vector', false],
    'no deploy' => [['extension' => 'citext'], 'citext', false],
    'one nobody offers' => [['extension' => 'timescaledb'], null, false],
    'nonsense' => [['extension' => ['vector'], 'deploy' => ['x']], null, false],
    'nothing' => [[], null, false],
]);

test('someone who may not turn extensions on is not asked to', function () {
    $application = missingExtensionApplication();

    $this->actingAs(missingExtensionUser($application, TeamRole::Member))->get(route('servers.databases.show', [$application->server, $application->databases()->sole(), 'extension' => 'vector']))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('needed_extension', null)->etc());
});
