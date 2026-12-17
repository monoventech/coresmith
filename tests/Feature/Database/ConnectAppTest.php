<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\AppConnector;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

function connectApp(Server $server, string $name, array $attributes = []): Application
{
    return Application::factory()->for($server)->for($server->team)->create(['name' => $name, 'slug' => $name, 'type' => ApplicationType::Js, 'framework' => 'express', 'power_state' => PowerState::Active, 'current_release' => '20261217-090000', 'env_variables' => "LOG_LEVEL=info\n", ...$attributes]);
}

function connectDatabase(Server $server, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'db_password' => 'sekret', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function connectMember(Team $team, TeamRole $role = TeamRole::Owner, bool $everything = true): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $everything]);

    return $user->fresh();
}

beforeEach(function () {
    Queue::fake();
    $this->team = Team::factory()->create();
    $server = fn(string $name): Server => Server::factory()->for($this->team)->active()->create(['name' => $name, 'os_name' => 'ubuntu']);
    [$this->here, $this->there] = [$server('db-01'), $server('web-01')];
    $this->shop = connectDatabase($this->here, 'shop');
    $this->owner = connectMember($this->team);
    $this->connect = fn(Application $app, bool $restart = true, ?ManagedDatabase $to = null): TestResponse => $this->actingAs($this->owner)
        ->post(route('servers.databases.apps.store', [$this->here, $to ?? $this->shop]), ['app' => $app->id, 'restart' => $restart]);
});

test('the apps to connect are the ones the person can change and that are not connected, nearest first', function () {
    $this->shop->applications()->attach(connectApp($this->here, 'already'));
    $near = connectApp($this->here, 'zebra');
    $near->databases()->attach(connectDatabase($this->here, 'zebra_old'));
    $far = connectApp($this->there, 'apple', ['power_state' => PowerState::Stopped]);
    connectApp(Server::factory()->active()->create(), 'stranger');
    connectApp($this->here, 'leaflet', ['type' => ApplicationType::Static, 'framework' => null]);
    $url = route('servers.databases.apps.index', [$this->here, $this->shop]);

    $this->actingAs($this->owner)->getJson($url)->assertExactJson(['total' => 2, 'apps' => [
        ['id' => $near->id, 'name' => 'zebra', 'server' => null, 'uses' => 'zebra_old', 'runs' => true, 'reason' => null],
        ['id' => $far->id, 'name' => 'apple', 'server' => 'web-01', 'uses' => null, 'runs' => false, 'reason' => null],
    ]]);
    $this->getJson("{$url}?q=APP")->assertJsonPath('total', 1)->assertJsonPath('apps.0.name', 'apple');

    foreach (range(1, 12) as $number) {
        connectApp($this->here, "many-{$number}");
    }

    $this->getJson("{$url}?q=many")->assertJsonPath('total', 12)->assertJsonCount(AppConnector::SHOWN, 'apps');
    $this->actingAs(connectMember($this->team, TeamRole::Member))->getJson($url)->assertForbidden();
    $this->actingAs(connectMember(Team::factory()->create()))->getJson($url)->assertNotFound();
});

test('a connected app gets the address and the password, and restarts with those alone', function () {
    $blog = connectApp($this->there, 'blog', ['running_env' => "LOG_LEVEL=warning\n", 'settings_at' => now()]);

    ($this->connect)($blog)->assertSessionHas('success', 'Connected blog to shop. Restarting blog now.');

    expect($blog->refresh()->env_variables)->toContain('LOG_LEVEL=info')->toMatch('#DATABASE_URL="postgresql://shop:sekret@10\.206\.\d+\.\d+:5432/shop"#')
        ->and($blog->databases()->pluck('name')->all())->toBe(['shop'])
        ->and(Activity::query()->where('description', 'database_connected')->exists())->toBeTrue();
    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($blog) && $job->names === ['DATABASE_URL']);
    Queue::assertPushed(LinkServers::class);
    $this->get(route('servers.databases.show', [$this->here, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('connected.0.name', 'blog')
        ->where('connected.0.settings.state', 'restarting')
        ->where('connected.0.disconnect_href', route('servers.databases.apps.destroy', [$this->here, $this->shop, $blog]))
        ->where('connect_href', route('servers.databases.apps.store', [$this->here, $this->shop]))->etc());
});

test('an app that used another database of the same kind switches, and that one keeps its data', function () {
    $blog = connectApp($this->here, 'blog', ['framework' => 'laravel', 'type' => ApplicationType::Php]);
    $cache = connectDatabase($this->here, 'cache', ['type' => DatabaseType::Redis, 'port' => 6390]);
    $blog->databases()->attach([connectDatabase($this->here, 'blog_old')->id, $cache->id]);

    ($this->connect)($blog, restart: false)->assertSessionHas('success', 'Connected blog to shop. blog keeps its older settings until it restarts or deploys. blog_old keeps its data.');

    expect($blog->databases()->orderBy('name')->pluck('name')->all())->toBe(['cache', 'shop'])
        ->and($blog->refresh()->env_variables)->toContain('DB_DATABASE="shop"');
    Queue::assertNotPushed(RenewApplication::class);
});

test('what happens next depends on how the app runs', function (array $attributes, bool $away, string $said, int $restarts) {
    $blog = connectApp($this->there, 'blog', $attributes);
    $away && $this->there->forceFill(['unreachable_since' => now()])->save();

    ($this->connect)($blog)->assertSessionHas('success', "Connected blog to shop. {$said}");

    expect($blog->databases()->count())->toBe(1);
    Queue::assertPushed(RenewApplication::class, $restarts);
})->with([
    'not deployed yet' => [['current_release' => null], false, 'blog uses it from its next deploy.', 0],
    'stopped' => [['power_state' => PowerState::Stopped], false, 'blog uses it when it starts.', 1],
    'on a server that is silent' => [[], true, "web-01 isn't answering, so blog keeps its older settings for now.", 0],
]);

test('an app that runs Horizon queues on the Redis it is connected to', function () {
    $redis = connectDatabase($this->here, 'cache', ['type' => DatabaseType::Redis, 'port' => 6390]);
    $blog = connectApp($this->here, 'blog', ['framework' => 'laravel', 'type' => ApplicationType::Php, 'stack' => ['packages' => ['horizon' => true]]]);

    ($this->connect)($blog, to: $redis)->assertSessionHasNoErrors();

    expect($blog->refresh()->env_variables)->toContain('REDIS_PORT="6390"')->toContain('QUEUE_CONNECTION="redis"');
    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->names === ['REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD', 'QUEUE_CONNECTION']);
});

test('an app that cannot connect now is told why', function (Closure $arrange, string $said) {
    $blog = connectApp($this->there, 'blog');
    $to = $arrange($blog, $this->shop, $this->here) ?? $this->shop;

    ($this->connect)($blog, to: $to)->assertSessionHasErrors(['app' => $said]);

    Queue::assertNotPushed(RenewApplication::class);
})->with([
    'connected already' => [fn(Application $app, ManagedDatabase $shop) => $shop->applications()->attach($app), 'blog is connected already.'],
    'moving' => [function (Application $app): void {
        ApplicationMove::factory()->for($app)->create(['team_id' => $app->team_id, 'from_server_id' => $app->server_id, 'to_server_id' => $app->server_id, 'state' => ApplicationMove::DEPLOYING]);
    }, "blog is moving to another server. Connect it once it's there."],
    'switching' => [function (Application $app, ManagedDatabase $shop, Server $here): void {
        $app->databases()->attach(connectDatabase($here, 'old'), ['switching_at' => now()]);
    }, 'blog is switching databases. Try again in a minute.'],
    'a Redis without a password, from another server' => [fn(Application $app, ManagedDatabase $shop, Server $here): ManagedDatabase => connectDatabase($here, 'cache', ['type' => DatabaseType::Redis, 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]), 'cache has no password, so only apps on db-01 can use it.'],
    'a database that is being made' => [fn(Application $app, ManagedDatabase $shop) => $shop->forceFill(['status' => ManagedDatabase::CREATING])->save() ? null : null, "shop isn't ready yet."],
    'a database that is being restored' => [fn(Application $app, ManagedDatabase $shop) => $shop->forceFill(['restore' => ['state' => 'running', 'stamp' => '20261217100000']])->save() ? null : null, 'Wait for the restore of shop to finish, then connect blog.'],
    'a database whose server is silent' => [fn(Application $app, ManagedDatabase $shop, Server $here) => $here->forceFill(['unreachable_since' => now()])->save() ? null : null, "db-01 isn't answering, so nothing can connect to shop now."],
]);

test('only apps of the team that the person can change can be connected', function () {
    $this->actingAs($this->owner);
    $stranger = connectApp(Server::factory()->active()->create(), 'stranger');
    $store = route('servers.databases.apps.store', [$this->here, $this->shop]);

    $this->post($store, ['app' => $stranger->id])->assertSessionHasErrors(['app' => 'Pick an app from the list.']);
    $this->post($store, [])->assertSessionHasErrors(['app' => 'Pick an app.']);
    $this->post($store, ['app' => connectApp($this->here, 'leaflet', ['type' => ApplicationType::Static, 'framework' => null])->id])->assertSessionHasErrors('app');

    $sqlite = SqliteDatabase::factory()->for($this->team)->for($this->here)->create(['application_id' => connectApp($this->here, 'files')->id]);
    $this->post(route('servers.databases.apps.store', [$this->here, $sqlite]), ['app' => $stranger->id])->assertNotFound();
    $this->actingAs(connectMember($this->team, TeamRole::Member))->post($store, ['app' => $stranger->id])->assertForbidden();
});

test('a disconnected app keeps its variables, and one that is switching waits', function () {
    $blog = connectApp($this->here, 'blog');
    ($this->connect)($blog);
    $variables = $blog->refresh()->env_variables;
    $url = route('servers.databases.apps.destroy', [$this->here, $this->shop, $blog]);

    $this->shop->applications()->updateExistingPivot($blog->id, ['switching_at' => now()]);
    $this->delete($url)->assertSessionHas('error', 'blog is switching databases. Try again in a minute.');
    $this->shop->applications()->updateExistingPivot($blog->id, ['switching_at' => null]);

    $this->delete($url)->assertSessionHas('success', 'Disconnected blog. Its variables stay as they are, so it keeps using shop until you change them.');
    expect($blog->refresh()->env_variables)->toBe($variables)->and($blog->databases()->count())->toBe(0);
    $this->delete($url)->assertNotFound();
});
