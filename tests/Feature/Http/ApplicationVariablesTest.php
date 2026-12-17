<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\RenewApplication;
use App\Jobs\RestartAppProcess;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\DatabaseConnections;
use App\Services\Deployment\AppSettings;
use App\Services\Server\ServerReachability;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

function variablesApp(array $attributes = []): Application
{
    $server = Server::factory()->active()->create();

    return Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'shop', 'type' => ApplicationType::Js, 'framework' => 'express', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000', 'env_variables' => "LOG_LEVEL=info\n", ...$attributes]);
}

function variablesUser(Application $application, TeamRole $role = TeamRole::Admin): User
{
    $user = User::factory()->create();
    $application->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

test('saving and restarting sends the new variables to the app at once', function () {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp();

    $this->actingAs(variablesUser($app))
        ->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => "LOG_LEVEL=debug\n", 'restart' => true])
        ->assertSessionHas('success', 'Saved. Restarting shop with the new values.');

    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($app) && $job->names === null);
    $this->get(route('servers.applications.show', [$app->server, $app]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.settings', ['state' => 'restarting', 'error' => null])->where('application.restarts', true));
});

test('values saved while the app restarts with earlier ones are not forgotten', function () {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp(['renewing_at' => now()]);

    $this->actingAs(variablesUser($app))
        ->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => "LOG_LEVEL=debug\n", 'restart' => true])
        ->assertSessionHas('success', 'Saved. Restarting shop with the new values.');
    Queue::assertPushed(RenewApplication::class, 1);
});

test('saving alone leaves the app as it runs and says so until it restarts', function () {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp();

    $this->actingAs(variablesUser($app))
        ->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => "LOG_LEVEL=debug\n"])
        ->assertSessionHas('success', 'Saved. shop still runs with the older values.');
    Queue::assertNothingPushed();
    $this->get(route('servers.applications.show', [$app->server, $app]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.settings', ['state' => 'older', 'error' => null]));

    $this->post(route('servers.applications.env.restart', [$app->server, $app]))->assertSessionHas('success', 'Restarting shop with its new settings.');
    Queue::assertPushed(RenewApplication::class, 1);
});

test('a save says what it changes, and only restarts when something runs with it', function (array $attributes, string $env, string $said, int $restarts) {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp($attributes);

    $this->actingAs(variablesUser($app))
        ->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => $env, 'restart' => true])
        ->assertSessionHas('success', $said);

    Queue::assertPushed(RenewApplication::class, $restarts);
})->with([
    'nothing changed' => [[], "# quieter\nLOG_LEVEL=info\n", 'Saved.', 0],
    'an app that was never deployed' => [['current_release' => null], "LOG_LEVEL=debug\n", 'Saved. shop uses the new values from its next deploy.', 0],
    'a static site' => [['type' => ApplicationType::Static, 'framework' => null], "LOG_LEVEL=debug\n", 'Saved. shop uses the new values from its next deploy.', 0],
    'only a build variable' => [[], "LOG_LEVEL=info\nVITE_TITLE=Shop\n", 'Saved. VITE_TITLE is part of the build, so it changes at the next deploy.', 0],
    'a build variable and another' => [[], "LOG_LEVEL=debug\nVITE_TITLE=Shop\nNEXT_PUBLIC_API=/api\n", 'Saved. Restarting shop with the new values. VITE_TITLE and NEXT_PUBLIC_API are part of the build, so they change at the next deploy.', 1],
]);

test('an app that is off gets the new values in place without starting', function (PowerState $power) {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp(['power_state' => $power]);

    $this->actingAs(variablesUser($app))
        ->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => "LOG_LEVEL=debug\n"])
        ->assertSessionHas('success', 'Saved. shop uses the new values when it starts.');
    Queue::assertPushed(RenewApplication::class, 1);
    $this->get(route('servers.applications.show', [$app->server, $app]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.settings', null)->where('application.restarts', false));
})->with(['stopped' => PowerState::Stopped, 'asleep' => PowerState::Sleeping]);

test('someone who cannot change the app cannot restart it', function () {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp();
    app(AppSettings::class)->change($app, "LOG_LEVEL=debug\n");

    $this->actingAs(variablesUser($app, TeamRole::Member))
        ->post(route('servers.applications.env.restart', [$app->server, $app]))->assertForbidden();
    $this->actingAs(variablesUser($app))
        ->post(route('servers.applications.env.restart', [Server::factory()->for($app->team)->create(), $app]))->assertNotFound();
    Queue::assertNothingPushed();
});

test('restarting every process uses the new settings when some are waiting', function () {
    Queue::fake([RenewApplication::class, RestartAppProcess::class]);
    $app = variablesApp();
    $user = variablesUser($app);
    $restart = fn() => $this->actingAs($user)->post(route('servers.applications.processes.restart-all', [$app->server, $app]));

    $restart()->assertSessionHas('success', 'Restarting every process for shop.');
    Queue::assertPushed(RestartAppProcess::class, 1);

    app(AppSettings::class)->change($app->refresh(), "LOG_LEVEL=debug\n");
    $restart()->assertSessionHas('success', 'Restarting shop with its new settings.');
    Queue::assertPushed(RenewApplication::class, 1);
});

test('a database page names the apps that still run with older settings and restarts them', function () {
    Queue::fake([RenewApplication::class]);
    $app = variablesApp();
    $database = ManagedDatabase::factory()->for($app->server)->for($app->team)->create(['type' => DatabaseType::Postgresql, 'status' => ManagedDatabase::READY]);
    $current = Application::factory()->for($app->server)->for($app->team)->create(['name' => 'blog', 'type' => ApplicationType::Js, 'current_release' => '20261216-090000']);
    $database->applications()->attach([$app->id, $current->id]);
    app(AppSettings::class)->change($app, "LOG_LEVEL=debug\n");
    $page = route('servers.databases.show', [$app->server, $database]);

    $this->actingAs(variablesUser($app))->get($page)->assertInertia(fn(AssertableInertia $page) => $page
        ->where('connected.0.name', 'blog')->where('connected.0.settings', null)
        ->where('connected.1.name', 'shop')->where('connected.1.settings', ['state' => 'older', 'error' => null])->where('connected.1.can_restart', true));

    $this->post(route('servers.databases.apps.restart', [$app->server, $database]))->assertSessionHas('success', 'Restarting shop with the new settings.');
    Queue::assertPushed(RenewApplication::class, 1);
    $this->post(route('servers.databases.apps.restart', [$app->server, $database]))->assertSessionMissing('success');
});

test('an app whose server does not answer is not restarted, and gets a connection that replaced a dead one when the server is back', function (PowerState $power) {
    Queue::fake([RenewApplication::class]);
    Notification::fake();
    $app = variablesApp(['power_state' => $power, 'env_variables' => "LOG_LEVEL=info\nDATABASE_URL=postgresql://shop:old@127.0.0.1:5432/shop\n"]);
    $database = ManagedDatabase::factory()->for($app->server)->for($app->team)->create(['type' => DatabaseType::Postgresql, 'status' => ManagedDatabase::READY, 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'new']);
    $database->applications()->attach($app);
    $app->server->forceFill(['name' => 'web-01', 'unreachable_since' => now(), 'connection_failures' => 3])->save();
    $shown = fn(?bool $follows) => $this->get(route('servers.databases.show', [$app->server, $database]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('connected.0.settings', $follows === null || $power !== PowerState::Active ? null : ['state' => 'away', 'error' => null, 'server' => 'web-01', 'follows' => $follows]));

    $this->actingAs(variablesUser($app));
    $shown(null);
    $this->put(route('servers.applications.env.update', [$app->server, $app]), ['env' => str_replace('info', 'debug', $app->env_variables), 'restart' => true])
        ->assertSessionHas('success', "Saved. web-01 isn't answering, so shop can't have the new values yet.");
    $shown(false);
    $this->post(route('servers.applications.env.restart', [$app->server, $app]))->assertSessionHas('error', "web-01 isn't answering, so shop can't restart now.");
    $this->post(route('servers.databases.apps.restart', [$app->server, $database]))->assertSessionMissing('success');
    app(AppSettings::class)->catchUp($app->server);

    expect(app(DatabaseConnections::class)->restart($database, dead: true))->toBeEmpty();
    $shown(true);
    Queue::assertNothingPushed();

    app(ServerReachability::class)->answered($app->server->fresh());
    Queue::assertPushed(RenewApplication::class, 1);
    app(ServerReachability::class)->answered($app->server->fresh());
    app(ServerReachability::class)->answered($app->server->fresh());

    expect($app->server->fresh()->unreachable_since)->toBeNull();
    Queue::assertPushed(RenewApplication::class, 1);
    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($app) && $job->names === []);
})->with([PowerState::Active, PowerState::Stopped]);
