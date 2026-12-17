<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

function createForAppOwner(): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Active, 'name' => 'web']);

    return [$user->fresh(), $server];
}

function createForAppApp(Server $server, string $name, string $slug): Application
{
    return Application::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id, 'name' => $name, 'slug' => $slug, 'env_variables' => "APP_NAME={$name}"]);
}

test("Create a database lists this server's apps first, then the team's other ones, with what each already uses and the names Coresmith would give", function () {
    [$owner, $server] = createForAppOwner();
    $shop = createForAppApp($server, 'Shop', 'shop');
    $blog = createForAppApp($server, 'Blog', 'blog');
    $redis = ManagedDatabase::factory()->redis()->for($server->team)->for($server)->create(['name' => 'blog_redis']);
    $blog->databases()->attach($redis);
    $elsewhere = createForAppApp(Server::factory()->for($server->team)->create(['name' => 'web-02']), 'Admin', 'admin');
    createForAppApp(Server::factory()->create(), 'Stranger', 'stranger');

    $this->actingAs($owner)->get(route('servers.databases.create', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('apps', [
                ['id' => $blog->id, 'name' => 'Blog', 'server' => null, 'uses' => ['sql' => null, 'redis' => 'blog_redis'], 'names' => ['postgresql' => 'blog', 'mysql' => 'blog', 'redis' => 'blog_redis_2']],
                ['id' => $shop->id, 'name' => 'Shop', 'server' => null, 'uses' => ['sql' => null, 'redis' => null], 'names' => ['postgresql' => 'shop', 'mysql' => 'shop', 'redis' => 'shop_redis']],
                ['id' => $elsewhere->id, 'name' => 'Admin', 'server' => 'web-02', 'uses' => ['sql' => null, 'redis' => null], 'names' => null],
            ])
            ->where('add_app_href', route('servers.applications.create', $server)));
});

test("a database created for an app is named after it and its connection is in the app's variables at once", function () {
    Queue::fake();
    [$owner, $server] = createForAppOwner();
    $shop = createForAppApp($server, 'Shop', 'shop');

    $this->actingAs($owner)->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $shop->id, 'privilege_level' => 'extended'])
        ->assertRedirect(route('servers.databases.index', $server))
        ->assertSessionHas('success', "Creating shop for Shop. Its connection is already in Shop's variables, so deploy Shop to use it.");

    $database = ManagedDatabase::query()->sole();

    expect($database)
        ->type->toBe(DatabaseType::Postgresql)
        ->name->toBe('shop')
        ->db_user->toBe('shop')
        ->privilege_level->toBe('extended')
        ->and($shop->fresh()->databases->pluck('id')->all())->toBe([$database->id])
        ->and((string) $shop->fresh()->env_variables)->toContain('DB_DATABASE="shop"');
});

test('an app gets one SQL database and one Redis, so a second of the same kind is refused', function () {
    Queue::fake();
    [$owner, $server] = createForAppOwner();
    $shop = createForAppApp($server, 'Shop', 'shop');
    $existing = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => 'mysql', 'name' => 'shop']);
    $shop->databases()->attach($existing);

    $this->actingAs($owner)->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $shop->id, 'privilege_level' => 'standard'])
        ->assertSessionHasErrors(['application_id' => 'Shop already uses shop.']);
    $this->actingAs($owner)->post(route('servers.databases.store', $server), ['type' => 'redis', 'application_id' => $shop->id])
        ->assertSessionHasNoErrors();

    expect(ManagedDatabase::query()->pluck('name')->sort()->values()->all())->toBe(['shop', 'shop_redis']);
});

test('a database someone cannot see is not named to them', function () {
    Queue::fake();
    [, $server] = createForAppOwner();
    $shop = createForAppApp($server, 'Shop', 'shop');
    $shop->databases()->attach(ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => 'mysql', 'name' => 'payroll']));
    $admin = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => false]);
    app(TeamAccess::class)->sync($server->team, $admin, false, [$server->id], [], withheldDatabaseIds: [ManagedDatabase::query()->sole()->id]);

    $this->actingAs($admin->fresh())->get(route('servers.databases.create', $server))->assertInertia(fn(AssertableInertia $page) => $page->where('apps.0.uses.sql', 'another database')->etc());
    $this->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $shop->id, 'privilege_level' => 'standard'])->assertSessionHasErrors(['application_id' => 'Shop already uses another database.']);
});

test("another team's app, or none at all, is refused", function (Closure $id) {
    Queue::fake();
    [$owner, $server] = createForAppOwner();

    $this->actingAs($owner)->post(route('servers.databases.store', $server), ['type' => 'mysql', 'application_id' => $id($server), 'privilege_level' => 'standard'])
        ->assertSessionHasErrors('application_id');

    expect(ManagedDatabase::query()->count())->toBe(0);
})->with([
    'another team' => [fn(Server $server) => Application::factory()->create()->id],
    'none' => [fn(Server $server) => ''],
]);

test('a server with no app the member can change offers Add an app instead of the form', function () {
    [$owner, $server] = createForAppOwner();

    $this->actingAs($owner)->get(route('servers.databases.create', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('apps', [])->where('add_app_href', route('servers.applications.create', $server)));
});
