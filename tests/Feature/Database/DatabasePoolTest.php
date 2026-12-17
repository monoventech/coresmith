<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\PoolMode;
use App\Enums\TeamRole;
use App\Events\DeploymentSucceeded;
use App\Jobs\KeepPool;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabasePool;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\Pool\DatabasePools;
use App\Services\Deployment\AppSettings;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const POOL_SETUP = 'password_of(wanted text)';

const POOL_SIGN_IN = 'SELECT 1';

const POOL_REMOVE = 'DROP ROLE IF EXISTS coresmith_pooler';

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function poolDatabase(array $attributes = []): ManagedDatabase
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu']);

    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop_app', 'db_password' => 'sekret', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function poolApplication(ManagedDatabase $database, ApplicationType $type = ApplicationType::Php, array $attributes = []): Application
{
    $application = Application::factory()->for($database->server)->for($database->team)->create(['type' => $type, 'framework' => $type === ApplicationType::Php ? 'laravel' : null, 'env_variables' => '', 'current_release' => '20261216-100000', ...$attributes]);
    $application->databases()->attach($database);
    app(DatabaseConnections::class)->refresh($database);

    return poolRuns($application);
}

function poolRuns(Application $application): Application
{
    $application = $application->fresh();
    $application->current_release === null || app(AppSettings::class)->started($application, (string) $application->env_variables);

    return $application->fresh();
}

function poolMember(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $database->team_id]);
    $database->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function poolTransport(): FakeSSHTransport
{
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function poolAsk(ManagedDatabase $database, array $body = ['mode' => 'session', 'size' => 20]): TestResponse
{
    return test()->post(route('servers.databases.pool.store', [$database->server, $database]), $body);
}

test('turning it on sets it up on the server, and hands the apps its port', function () {
    $database = poolDatabase();
    $laravel = poolApplication($database);
    $node = poolApplication($database, ApplicationType::Js);
    $transport = poolTransport();
    expect($laravel->env_variables)->toContain('DB_PORT="5432"')->and($node->env_variables)->toContain('@127.0.0.1:5432/shop');

    $this->actingAs(poolMember($database));
    poolAsk($database)->assertSessionHasNoErrors()->assertSessionHas('success', 'Setting up connection pooling for shop.');

    $setup = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, POOL_SETUP));
    expect($setup)->toContain("'6432' '0' 'shop 5432 session 20'")->not->toContain('sekret')
        ->and($transport->inputFor(POOL_SIGN_IN))->toBe("127.0.0.1:6432:shop:shop_app:sekret\n")
        ->and(DatabasePool::query()->sole()->only(['state', 'mode', 'size', 'error']))->toBe(['state' => 'on', 'mode' => PoolMode::Session, 'size' => 20, 'error' => null])
        ->and($laravel->fresh()->env_variables)->toContain('DB_PORT="6432"')
        ->and($node->fresh()->env_variables)->toContain('@127.0.0.1:6432/shop')
        ->and(Activity::query()->where('description', 'database_pool_on')->sole()->properties['size'])->toBe(20);
});

test('when it can not be set up, the apps keep connecting as they did and nothing is left behind', function (Closure $set, string $says) {
    $database = poolDatabase();
    $application = poolApplication($database);
    $set($transport = poolTransport());

    $this->actingAs(poolMember($database));
    poolAsk($database);

    expect(DatabasePool::query()->sole()->only(['state', 'error']))->toBe(['state' => 'failed', 'error' => $says])
        ->and($application->fresh()->env_variables)->toContain('DB_PORT="5432"')
        ->and(last($transport->commands()))->toContain(POOL_REMOVE)
        ->and(Activity::query()->where('description', 'database_pool_on')->exists())->toBeFalse();
})->with([
    'the package' => [fn(FakeSSHTransport $transport) => $transport->respondTo(POOL_SETUP, "coresmith-pool: install E: Unable to locate package pgbouncer\n", 3), "The package couldn't be installed on forge-01. It said: E: Unable to locate package pgbouncer"],
    'the port' => [fn(FakeSSHTransport $transport) => $transport->respondTo(POOL_SETUP, "coresmith-pool: port\n", 3), 'Something else on forge-01 already uses port 6432. Stop it, or move it to another port, then try again.'],
    'the start' => [fn(FakeSSHTransport $transport) => $transport->respondTo(POOL_SETUP, "coresmith-pool: down FATAL could not bind\n", 3), "The pool didn't start on forge-01. It said: FATAL could not bind"],
    'the password' => [fn(FakeSSHTransport $transport) => $transport->respondTo(POOL_SIGN_IN, '', 1), "The pool on forge-01 didn't let shop_app in. Rotate the password on this page, then try again."],
]);

test('turning it off restarts the apps on the old port, and the pool stays until every one of them did', function (Closure $finish) {
    Queue::fake([RenewApplication::class]);
    $database = poolDatabase();
    $application = poolApplication($database);
    $asleep = poolApplication($database, attributes: ['current_release' => null]);
    DatabasePool::factory()->for($database, 'database')->create(['switched_at' => now()->subDay()]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    poolRuns($application);
    $transport = poolTransport();
    expect($application->fresh()->env_variables)->toContain('DB_PORT="6432"');

    $this->actingAs(poolMember($database))->delete(route('servers.databases.pool.destroy', [$database->server, $database]))
        ->assertSessionHas('success', "Connection pooling is off. Restarting {$application->name} to connect straight to PostgreSQL.");
    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($application) && in_array('DB_PORT', (array) $job->names, true));
    Queue::assertPushed(RenewApplication::class, 1);

    expect($application->fresh()->env_variables)->toContain('DB_PORT="5432"')->and($asleep->fresh()->env_variables)->toContain('DB_PORT="5432"')
        ->and(DatabasePool::query()->sole()->state)->toBe('ending')
        ->and(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, POOL_SETUP)))->toContain('shop 5432 session 20');

    $transport->respondTo('systemctl is-active', "active\n");
    $finish($application->fresh());
    expect(DatabasePool::query()->exists())->toBeFalse()->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, POOL_REMOVE)))->toBeTrue();
})->with([
    'by restarting' => [function (Application $app): void {
        Sleep::fake();
        app()->call([new RenewApplication($app, array_keys(app(DatabaseConnections::class)->variables($app, $app->databases()->sole()))), 'handle']);
    }],
    'by a deploy' => [fn(Application $app) => event(new DeploymentSucceeded(Deployment::factory()->for(poolRuns($app))->create(['status' => DeploymentStatus::Succeeded, 'release' => $app->current_release, 'started_at' => now()->addMinute(), 'finished_at' => now()->addMinutes(2)])))],
]);

test('changing a pool that apps use keeps them on it, whether the change works or not', function (?string $refusal, ?string $error, PoolMode $mode, int $size) {
    $database = poolDatabase();
    $application = poolApplication($database);
    $pool = DatabasePool::factory()->for($database, 'database')->create(['switched_at' => now()->subDay()]);
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => $application->current_release, 'started_at' => now()->subHour()]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    poolRuns($application);
    $transport = poolTransport();
    $refusal === null || $transport->respondToSequence(POOL_SETUP, [[$refusal, 3], ['', 0]]);

    $this->actingAs($owner = poolMember($database));
    poolAsk($database, ['mode' => 'transaction', 'size' => 30])->assertSessionHas('success', 'Saving connection pooling for shop.');

    expect($pool->fresh()->only(['state', 'changing', 'mode', 'size', 'error']))->toBe(['state' => 'on', 'changing' => false, 'mode' => $mode, 'size' => $size, 'error' => $error])
        ->and($pool->fresh()->switched_at->toDateString())->toBe(now()->subDay()->toDateString())
        ->and(app(DatabasePools::class)->toRestart($pool->fresh()))->toBeEmpty()
        ->and($application->fresh()->env_variables)->toContain('DB_PORT="6432"');

    KeepPool::dispatchSync($database->server);
    expect(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, POOL_SETUP)))->toContain("'shop 5432 {$mode->value} {$size}'")
        ->and($pool->fresh()->error)->toBeNull()
        ->and(Activity::query()->where('description', 'database_pool_changed')->pluck('causer_id')->all())->toBe($refusal === null ? [$owner->id] : [])
        ->and(Activity::query()->where('description', 'database_pool_on')->exists())->toBeFalse();
})->with([
    'it works' => [null, null, PoolMode::Transaction, 30],
    'it is refused' => ["coresmith-pool: refused ERROR:  the database system is starting up\n", 'PostgreSQL on forge-01 refused the setup. It said: ERROR:  the database system is starting up', PoolMode::Session, 20],
]);

test('a pool that was turned off stays while anything may still connect through it', function (Closure $left) {
    $database = poolDatabase();
    $application = poolApplication($database, attributes: ['name' => 'storefront']);
    $pool = DatabasePool::factory()->for($database, 'database')->create(['switched_at' => now()->subHour()]);
    $deployed = fn(string $release, CarbonImmutable $at): Deployment => Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => $release, 'started_at' => $at]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    poolRuns($application);
    $deployed('20261216-100000', CarbonImmutable::now()->subMinute());
    poolTransport();
    Queue::fake([RenewApplication::class]);
    $left($application->fresh(), $database->fresh());

    $this->actingAs(poolMember($database))->delete(route('servers.databases.pool.destroy', [$database->server, $database]));
    $pool->exists() && $pool->fresh()?->forceFill(['switched_at' => now()->subMinutes(30)])->save();
    KeepPool::dispatchSync($database->server);
    expect(DatabasePool::query()->sole()->state)->toBe('ending');
})->with([
    'an app that was disconnected and still names its port' => [fn(Application $application, ManagedDatabase $database) => $application->databases()->detach($database)],
    'an app on its first deploy' => [function (Application $application): void {
        $application->forceFill(['current_release' => null, 'running_env' => null, 'settings_at' => null])->save();
        Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'started_at' => now()->subMinute()]);
    }],
    'an app whose old copy still serves while it moves' => [fn(Application $application) => ApplicationMove::factory()->for($application)->create(['team_id' => $application->team_id, 'from_server_id' => $application->server_id, 'to_server_id' => Server::factory()->for($application->team)->active()->create()->id, 'state' => ApplicationMove::CUT_OVER])],
    'an app that went back to a release from before' => [fn(Application $application) => $application->forceFill(['current_release' => '20261215-090000'])->save()],
]);

test('a setup that was lost can be tried again instead of hanging', function () {
    $database = poolDatabase();
    $pool = DatabasePool::factory()->for($database, 'database')->create(['state' => DatabasePool::STARTING, 'changing' => true, 'switched_at' => null]);
    $this->actingAs(poolMember($database));
    $page = fn(string $state) => $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('pool.state', $state)->etc());
    $page('starting');

    $this->travel(50)->minutes();
    $page('failed');
    poolTransport();
    poolAsk($database)->assertSessionHas('success', 'Setting up connection pooling for shop.');
    expect($pool->fresh()->state)->toBe('on');
});

test("nobody can take the pool's own name", function () {
    $database = poolDatabase();
    Queue::fake();

    $this->actingAs(poolMember($database))->post(route('servers.databases.users.store', [$database->server, $database]), ['name' => 'coresmith_pooler', 'access' => 'read'])->assertSessionHasErrors('name');
    expect(app(DatabaseCreator::class)->freeName($database->server, 'Coresmith Pooler'))->toBe('coresmith_pooler_2')
        ->and(app(DatabaseCreator::class)->freeName($database->server, 'postgres'))->toBe('postgres_2');
});

test('turning it on again before every app left hands them the pool back at once', function () {
    $database = poolDatabase();
    $application = poolApplication($database);
    $pool = DatabasePool::factory()->for($database, 'database')->create(['state' => DatabasePool::ENDING, 'switched_at' => now()->subHour()]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    expect($application->fresh()->env_variables)->toContain('DB_PORT="5432"');
    poolTransport()->respondTo(POOL_SETUP, "coresmith-pool: refused\n", 3);

    $this->actingAs(poolMember($database));
    poolAsk($database)->assertSessionHas('success', 'Connection pooling is back on for shop.');

    expect($pool->fresh()->only(['state', 'changing']))->toBe(['state' => 'on', 'changing' => false])
        ->and($pool->fresh()->error)->toContain('refused the setup')
        ->and($application->fresh()->env_variables)->toContain('DB_PORT="6432"');
});

test('a pool that is still being set up can not be turned off or changed', function (array $attributes) {
    Queue::fake();
    $database = poolDatabase();
    $pool = DatabasePool::factory()->for($database, 'database')->create($attributes);

    $this->actingAs(poolMember($database));
    poolAsk($database)->assertSessionHas('error', 'Coresmith is still setting up the last change. Try again in a minute.');
    $this->delete(route('servers.databases.pool.destroy', [$database->server, $database]))->assertSessionHas('error', 'Coresmith is still setting up the last change. Try again in a minute.');

    expect($pool->fresh()->state)->toBe($attributes['state']);
    Queue::assertNothingPushed();
})->with([
    'the first time' => [['state' => 'starting', 'changing' => true]],
    'a change' => [['state' => 'on', 'changing' => true]],
]);

test('the size leaves PostgreSQL room for everything else', function (int|string $size, bool $fine) {
    Queue::fake();
    $database = poolDatabase();
    $other = poolDatabase();
    $other->forceFill(['server_id' => $database->server_id, 'name' => 'blog'])->save();
    DatabasePool::factory()->for($other, 'database')->create(['size' => 30]);

    $this->actingAs(poolMember($database));
    $answer = poolAsk($database, ['mode' => 'session', 'size' => $size]);
    $fine ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['size' => 'Pick a number from 5 to 50.']);
    $fine ? Queue::assertPushed(KeepPool::class, 1) : Queue::assertNothingPushed();
})->with([[5, true], [50, true], [4, false], [51, false], ['many', false]]);

test('it is offered on PostgreSQL only, to people who may change the database', function () {
    Queue::fake();
    $database = poolDatabase();

    $this->actingAs(poolMember($database, TeamRole::Member));
    poolAsk($database)->assertForbidden();

    $this->actingAs(poolMember($database));
    $mysql = ManagedDatabase::factory()->for($database->server)->for($database->team)->create(['type' => DatabaseType::Mysql, 'status' => ManagedDatabase::READY]);
    poolAsk($mysql)->assertNotFound();
    poolAsk($database, ['mode' => 'statement', 'size' => 20])->assertSessionHasErrors('mode');
    poolAsk($database)->assertSessionHasNoErrors();
    poolAsk($database)->assertSessionHas('error', 'Coresmith is still setting up the last change. Try again in a minute.');
    Queue::assertPushed(KeepPool::class, 1);
});

test('the page says where it stands and who still has to be deployed', function () {
    $database = poolDatabase();
    $application = poolApplication($database, ApplicationType::Js, ['name' => 'storefront']);
    $page = fn(Closure $check): TestResponse => $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('pool', fn($pool): bool => $check(collect($pool)))->etc());
    poolTransport();

    $this->actingAs(poolMember($database));
    $page(fn($pool): bool => $pool->only(['state', 'mode', 'size', 'most', 'can_change'])->all() === ['state' => 'off', 'mode' => 'transaction', 'size' => 20, 'most' => 80, 'can_change' => true]);

    $pool = DatabasePool::factory()->for($database, 'database')->create(['switched_at' => now()]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    $page(fn($pool): bool => $pool['state'] === 'on' && $pool['to_restart'] === ['storefront']);
    poolRuns($application);
    $page(fn($pool): bool => $pool['to_restart'] === []);

    $application->refresh()->forceFill(['running_env' => null, 'settings_at' => null])->save();
    $page(fn($pool): bool => $pool['to_restart'] === ['storefront']);
    $application->forceFill(['settings_at' => now()->addMinute()])->save();
    $page(fn($pool): bool => $pool['to_restart'] === []);
    $application->forceFill(['settings_at' => null])->save();
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => $application->current_release, 'started_at' => now()->addMinute()]);
    $page(fn($pool): bool => $pool['to_restart'] === []);

    $this->actingAs(poolMember($database, TeamRole::Member));
    $pool->delete();
    $this->get(route('servers.databases.show', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('pool', null)->etc());
});

test('a pool that is ending stays for an app that went back to it, whatever else restarts the app', function () {
    $database = poolDatabase();
    $application = poolApplication($database);
    $pool = DatabasePool::factory()->for($database, 'database')->create(['switched_at' => now()->subDay()]);
    app(DatabaseConnections::class)->refresh($database->fresh());
    poolRuns($application);
    $pool->forceFill(['state' => DatabasePool::ENDING, 'switched_at' => now()->subMinute()])->save();
    app(DatabaseConnections::class)->refresh($database->fresh());
    $settings = app(AppSettings::class);
    $settings->give($application->refresh(), ['DB_PASSWORD' => 'rotated'], dead: true);
    poolTransport()->respondTo('systemctl is-active', "active\n");
    Sleep::fake();

    app()->call([new RenewApplication($application, []), 'handle']);
    KeepPool::dispatchSync($database->server);

    expect($settings->running($application->refresh()))->toContain('6432')->toContain('rotated')
        ->and($application->settings_at)->not->toBeNull()
        ->and(app(DatabasePools::class)->toRestart($pool->fresh())->pluck('id')->all())->toBe([$application->id])
        ->and($pool->fresh()?->state)->toBe(DatabasePool::ENDING);
});

test('what the pool is doing is read when asked', function () {
    $database = poolDatabase();
    DatabasePool::factory()->for($database, 'database')->create();
    poolTransport()->respondTo('SHOW POOLS', "coresmith-lookup|coresmith_pooler|0|0|0|0|0|0|0|1|0|0|0|0|0|session|\nshop|shop_app|7|2|0|0|5|0|0|1|2|0|0|0|0|session|\nshop|reader|1|0|0|0|1|0|0|0|0|0|0|0|0|session|\n(3 rows)\n");

    $this->actingAs(poolMember($database))->getJson(route('servers.databases.pool.numbers', [$database->server, $database]))->assertOk()
        ->assertExactJson(['numbers' => ['clients' => 8, 'waiting' => 2, 'busy' => 6, 'open' => 9]]);

    poolTransport()->refuseConnections();
    $this->getJson(route('servers.databases.pool.numbers', [$database->server, $database]))->assertOk()->assertExactJson(['numbers' => null]);
});

test('apps on a linked server reach the pool too, and a deleted database leaves it', function () {
    Queue::fake();
    $database = poolDatabase();
    $elsewhere = Server::factory()->for($database->team)->active()->create();
    $application = Application::factory()->for($elsewhere)->for($database->team)->create();
    $application->databases()->attach($database);
    $links = app(ServerLinks::class);
    expect($links->ports($database->server))->toBe([5432]);

    DatabasePool::factory()->for($database, 'database')->create();
    expect($links->ports($database->server, $elsewhere))->toBe([5432, 6432])->and(app(DatabasePools::class)->most($database->fresh()))->toBe(80);

    $database->delete();
    expect(DatabasePool::query()->exists())->toBeFalse();
    Queue::assertPushed(KeepPool::class, fn(KeepPool $job): bool => $job->server->is($database->server) && $job->starting === null);
});

test('a detached server keeps its pool running, and a database deleted after it went asks nothing of it', function () {
    Queue::fake();
    $database = poolDatabase();
    $pool = DatabasePool::factory()->for($database, 'database')->create();

    $database->server->delete();
    expect($pool->fresh()->state)->toBe('on');

    $database->fresh()->delete();
    expect(DatabasePool::query()->exists())->toBeFalse();
    Queue::assertNotPushed(KeepPool::class);
});
