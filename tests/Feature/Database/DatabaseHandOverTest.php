<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Jobs\SwitchDatabase;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const HAND_OVER_BEFORE = 'DATABASE_URL="postgresql://shop:S3cret@127.0.0.1:5432/shop"' . "\nDEBUG=0\n";

function handOverApp(Server $server, string $name, array $attributes = []): Application
{
    return Application::factory()->for($server)->for($server->team)->create(['name' => $name, 'slug' => $name, 'type' => ApplicationType::Js, 'framework' => 'express', 'domain' => "{$name}.test", 'power_state' => PowerState::Active, 'current_release' => '20261214-090000', 'env_variables' => HAND_OVER_BEFORE, ...$attributes]);
}

/**
 * @return array<string, FakeSSHTransport>
 */
function handOverTransports(Server ...$servers): array
{
    $transports = [];

    foreach ($servers as $server) {
        $transports[$server->name] = (new FakeSSHTransport)->respondTo('command -v wg', "/usr/bin/wg\n")->respondTo('wg pubkey', "{$server->name}=\n")->respondTo('systemctl is-active', "active\n")->respondTo('%{http_code}', '200');
    }

    foreach ($transports as $name => $transport) {
        foreach (array_keys($transports) as $other) {
            $other === $name || $transport->respondTo('latest-handshakes', "{$other}=\t" . now()->getTimestamp() . "\n");
        }
    }

    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name]);

    return $transports;
}

function handOverRun(SwitchDatabase $job): ?Throwable
{
    try {
        app()->call([$job, 'handle']);

        return null;
    } catch (Throwable $e) {
        $job->failed($e);

        return $e;
    }
}

function handOverAt(FakeSSHTransport $transport, string ...$needles): int
{
    $at = collect($transport->commands())->search(fn(string $command): bool => collect($needles)->every(fn(string $needle): bool => str_contains($command, $needle)));

    return $at === false ? -1 : $at;
}

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    $this->team = Team::factory()->create();
    $server = fn(string $name): Server => Server::factory()->for($this->team)->active()->create(['name' => $name, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'ssh_user' => 'root', 'host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => $name === 'forge-01' ? '203.0.113.1' : '203.0.113.2', 'ipv6' => []]]);
    [$this->home, $this->other] = [$server('forge-01'), $server('forge-02')];
    $this->shop = ManagedDatabase::factory()->postgres()->for($this->home)->for($this->team)->create(['name' => 'shop', 'db_user' => 'shop', 'db_password' => 'S3cret', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $this->copy = ManagedDatabase::factory()->postgres()->for($this->other)->for($this->team)->create(['name' => 'shop_copy', 'db_user' => 'shop_copy', 'db_password' => 'An0ther', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'restore' => ['state' => 'done', 'stamp' => '20261214023100', 'copy_of' => 'shop', 'of' => $this->shop->id, 'finished_at' => now()->toIso8601String()]]);
    $this->owner = User::factory()->create(['current_team_id' => $this->team->id]);
    $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
    $this->take = fn() => $this->actingAs($this->owner->fresh())->post(route('servers.databases.take-over', [$this->other, $this->copy]));
    $this->shown = function (): array {
        $shown = [];
        $this->actingAs($this->owner->fresh())->get(route('servers.databases.show', [$this->other, $this->copy]))->assertInertia(function (AssertableInertia $page) use (&$shown) {
            $shown = $page->toArray()['props']['restore']['apps'];
        });

        return $shown;
    };
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('an app gets a link to the copy first, restarts with it, and leaves the first database last', function () {
    $app = handOverApp($this->home, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);

    ($this->take)()->assertSessionHas('success', 'Switching storefront to shop_copy.');
    expect(($this->shown)())->toBe([['name' => 'storefront', 'href' => route('servers.applications.show', [$this->home, $app]), 'state' => 'switching', 'error' => null, 'away' => null]])
        ->and($app->refresh()->env_variables)->toBe(HAND_OVER_BEFORE)
        ->and($this->shop->applications()->count())->toBe(1);

    ($this->take)()->assertSessionMissing('success');
    Queue::assertPushed(SwitchDatabase::class, 1);

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->toBeNull()
        ->and(handOverAt($ssh['forge-01'], 'latest-handshakes'))->toBeGreaterThan(-1)->toBeLessThan(handOverAt($ssh['forge-01'], '/dev/null', 'storefront.env'))
        ->and(handOverAt($ssh['forge-01'], '/dev/null', 'storefront.env'))->toBeLessThan(handOverAt($ssh['forge-01'], 'systemctl restart', 'storefront'))
        ->and(implode("\n", $ssh['forge-01']->uploads()))->toContain('shop_copy:An0ther@10.206.0.')
        ->and($app->refresh()->env_variables)->toContain('/shop_copy"')->toContain('DEBUG=0')
        ->and(app(AppSettings::class)->state($app))->toBeNull()
        ->and($app->databases()->pluck('name')->all())->toBe(['shop_copy'])
        ->and(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED)
        ->and(($this->shown)())->toBe([]);
});

test('an app that cannot run with the copy keeps the first database, and the page says why', function (string $then, string $ending) {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-02']->respondToSequence('systemctl is-active', [["failed\n"], ["{$then}\n"]])->respondTo('journalctl', 'Error: relation "carts" does not exist');
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->not->toBeNull()
        ->and($app->refresh()->env_variables)->toBe(HAND_OVER_BEFORE)
        ->and(app(AppSettings::class)->state($app))->toBeNull()
        ->and($app->databases()->pluck('name')->all())->toBe(['shop'])
        ->and(($this->shown)()[0])->toMatchArray(['name' => 'storefront', 'state' => 'failed'])
        ->and(($this->shown)()[0]['error'])->toBe("The web process didn't start. It logged: Error: relation \"carts\" does not exist. {$ending}");

    ($this->take)()->assertSessionHas('success', 'Switching storefront to shop_copy.');
    expect(($this->shown)()[0])->toMatchArray(['state' => 'switching', 'error' => null]);
})->with([
    'it runs again' => ['active', 'It uses shop again.'],
    'it does not' => ['failed', "It doesn't start with shop either."],
]);

test('variables changed during a switch that fails are kept, with the address of the first database', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-02']->respondTo('systemctl is-active', "failed\n")->onCommand('systemctl is-active', function () use ($app): void {
        $fresh = $app->fresh();
        app(AppSettings::class)->change($fresh, str_replace('DEBUG=0', 'DEBUG=1', (string) $fresh->env_variables));
    });
    ($this->take)();
    handOverRun(Queue::pushed(SwitchDatabase::class)->sole());

    expect($app->refresh()->env_variables)->toContain('DEBUG=1')->toContain('/shop"')->not->toContain('shop_copy')
        ->and(app(AppSettings::class)->state($app)['state'])->toBe('older');
});

test('an app whose server cannot be linked keeps running as it was', function () {
    $app = handOverApp($this->home, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-01']->respondTo('latest-handshakes', '');
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->not->toBeNull()
        ->and($app->refresh()->env_variables)->toBe(HAND_OVER_BEFORE)
        ->and(handOverAt($ssh['forge-01'], 'systemctl restart', 'storefront'))->toBe(-1)
        ->and($app->databases()->pluck('name')->all())->toBe(['shop'])
        ->and(($this->shown)()[0]['error'])->toContain('forge-0');
    Queue::assertPushed(LinkServers::class, fn(LinkServers $job): bool => $job->link->is(ServerLink::query()->sole()));
    expect(Activity::query()->whereIn('description', ['database_connected', 'database_disconnected'])->count())->toBe(0);
});

test('variables changed while the servers are being linked stay changed', function () {
    $app = handOverApp($this->home, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-01']->onCommand('latest-handshakes', function () use ($app): void {
        $fresh = $app->fresh();
        app(AppSettings::class)->change($fresh, str_replace('DEBUG=0', 'DEBUG=1', (string) $fresh->env_variables));
    });
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->toBeNull()
        ->and($app->refresh()->env_variables)->toContain('DEBUG=1')->toContain('/shop_copy"');
});

test('a link is skipped only while an app is really leaving its database', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    ($this->take)();
    expect(app(ServerLinks::class)->needed($app))->toHaveCount(0);

    $this->travel(2)->hours();
    expect(app(ServerLinks::class)->needed($app))->toHaveCount(1);
});

test('a switch that is cut off halfway stays open, and finishes when tried again', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-02']->dropConnectionOn('systemctl restart', 9);
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->not->toBeNull()
        ->and($app->refresh()->env_variables)->toContain('shop_copy')
        ->and($app->databases()->orderBy('name')->pluck('name')->all())->toBe(['shop', 'shop_copy'])
        ->and(app(AppSettings::class)->state($app)['state'])->toBe('failed')
        ->and(($this->shown)()[0]['state'])->toBe('failed');

    handOverTransports($this->home, $this->other);
    ($this->take)();
    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->last()))->toBeNull()
        ->and($app->refresh()->databases()->pluck('name')->all())->toBe(['shop_copy'])
        ->and(app(AppSettings::class)->state($app))->toBeNull();
});

test('an app whose first server is gone switches without that server', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $this->home->forceFill(['unreachable_since' => now()])->save();
    ServerLink::query()->create(['database_server_id' => $this->home->id, 'app_server_id' => $this->other->id, 'state' => ServerLink::FAILED, 'error' => 'forge-01 does not answer.']);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-01']->refuseConnections();
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->toBeNull()
        ->and($ssh['forge-01']->commands())->toBe([])
        ->and($app->refresh()->databases()->pluck('name')->all())->toBe(['shop_copy']);
});

test('an app on a server that does not answer is connected to the copy, and gets it alone once the server is back', function () {
    $away = handOverApp($this->home, 'storefront', ['running_env' => str_replace('DEBUG=0', 'DEBUG=1', HAND_OVER_BEFORE), 'settings_at' => now()]);
    $here = handOverApp($this->other, 'blog');
    $this->shop->applications()->attach([$away->id, $here->id]);
    $this->home->forceFill(['unreachable_since' => now()])->save();

    ($this->take)()->assertSessionHas('success', "Switching blog to shop_copy. storefront gets it once it runs again, since forge-01 isn't answering.");

    Queue::assertPushed(SwitchDatabase::class, fn(SwitchDatabase $job): bool => $job->application->is($here));
    Queue::assertPushed(SwitchDatabase::class, 1);
    expect($away->refresh()->env_variables)->toContain('shop_copy')
        ->and($away->databases()->pluck('name')->all())->toBe(['shop_copy'])
        ->and($away->dead_settings)->toBe(['DATABASE_URL'])
        ->and(array_column(($this->shown)(), 'name'))->toBe(['blog']);

    ServerLink::query()->update(['state' => ServerLink::FAILED, 'error' => 'No route to host']);
    $this->get(route('servers.databases.show', [$this->other, $this->copy]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('connected.0.name', 'storefront')
        ->where('connected.0.link', null)
        ->where('connected.0.settings', ['state' => 'away', 'error' => null, 'server' => 'forge-01', 'follows' => true])->etc());
    $this->get(route('servers.applications.show', [$this->home, $away]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('server.away', true)
        ->where('application.state.label', 'Server not answering')->etc());

    $this->home->forceFill(['unreachable_since' => null])->save();
    app(AppSettings::class)->catchUp($this->home);

    Queue::assertPushed(RenewApplication::class, fn(RenewApplication $job): bool => $job->application->is($away) && $job->names === []);
    expect(app(AppSettings::class)->wanted($away->refresh(), []))->toContain('shop_copy')->toContain('DEBUG=1');
});

test('an app that was never deployed, or has nothing to restart, only gets the settings', function (array $attributes) {
    $app = handOverApp($this->other, 'storefront', $attributes);
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    ($this->take)();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->toBeNull()
        ->and(handOverAt($ssh['forge-02'], 'systemctl restart', 'storefront'))->toBe(-1)
        ->and($app->refresh()->env_variables)->toContain('shop_copy')
        ->and($app->databases()->pluck('name')->all())->toBe(['shop_copy']);
})->with([
    'not deployed yet' => [['current_release' => null]],
    'a static site' => [['type' => ApplicationType::Static, 'framework' => null]],
]);

test('nothing switches while an app moves or the copy is away, and an app does not move while it switches', function () {
    $app = handOverApp($this->home, 'storefront');
    $this->shop->applications()->attach($app);
    $move = ApplicationMove::factory()->create(['application_id' => $app->id, 'team_id' => $this->team->id, 'from_server_id' => $this->home->id, 'to_server_id' => $this->other->id, 'state' => ApplicationMove::COPYING]);

    ($this->take)()->assertSessionHas('error', "storefront is moving to forge-02. Switch once it's there.");
    $move->forceFill(['state' => ApplicationMove::CANCELLED, 'finished_at' => now()])->save();

    $this->other->forceFill(['unreachable_since' => now()])->save();
    ($this->take)()->assertSessionHas('error', "forge-02 isn't answering, so no app can switch to shop_copy now.");
    $this->other->forceFill(['unreachable_since' => null])->save();
    Queue::assertNotPushed(SwitchDatabase::class);

    ($this->take)()->assertSessionHas('success');
    $this->post(route('servers.applications.move.store', [$this->home, $app]), ['server' => $this->other->id])->assertSessionHasErrors(['server' => "storefront is switching to another database. Move it once that's done."]);
});

test('a switch that nobody finishes stops counting as under way', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    ($this->take)();
    $this->travel(2)->hours();

    expect(($this->shown)()[0])->toMatchArray(['state' => 'failed', 'error' => 'The switch stopped before it finished.']);
    ($this->take)()->assertSessionHas('success');
    Queue::assertPushed(SwitchDatabase::class, 2);
});

test('an app that left the first database in the meantime is left alone', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    ($this->take)();
    $this->shop->applications()->detach();

    expect(handOverRun(Queue::pushed(SwitchDatabase::class)->sole()))->toBeNull()
        ->and($ssh['forge-02']->commands())->toBe([])
        ->and($app->refresh()->env_variables)->toBe(HAND_OVER_BEFORE)
        ->and(DB::table('application_database')->count())->toBe(0);
});

test('the activity says which app did not switch', function () {
    $app = handOverApp($this->other, 'storefront');
    $this->shop->applications()->attach($app);
    $ssh = handOverTransports($this->home, $this->other);
    $ssh['forge-02']->respondTo('systemctl is-active', "failed\n");
    ($this->take)();
    handOverRun(Queue::pushed(SwitchDatabase::class)->sole());

    expect(Activity::query()->where('description', 'database_not_switched')->sole()->getProperty('to'))->toBe('shop_copy');
});
