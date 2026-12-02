<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\TeamRole;
use App\Jobs\SecureAppDomains;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Queue::fake();
    Bus::fake([SyncApplicationRoute::class, SecureAppDomains::class]);
});

function appRedirectsServer(): Server
{
    $team = Team::factory()->create(['slug' => 'monoven', 'app_domain' => null]);

    return Server::factory()->for($team)->create(['name' => 'beelink']);
}

function appRedirectsMember(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

    return $user->fresh();
}

function appRedirectsApp(Server $server, array $attributes = []): Application
{
    return Application::factory()->for($server->team)->for($server)->create(['name' => 'Shop', 'additional_domains' => [], 'current_release' => '20261202-100000', ...$attributes]);
}

function appRedirectsStore(Server $server, array $overrides = []): TestResponse
{
    return test()->actingAs(appRedirectsMember($server))->post(route('servers.applications.store', $server), [
        'name' => 'Shop',
        'type' => ApplicationType::Php->value,
        'framework' => 'laravel',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/public',
        'app_size' => 'small',
        ...$overrides,
    ]);
}

test('Add an app remembers a www redirect left unticked, and keeps it when ticked or never asked', function (array $choice, ?array $off) {
    appRedirectsStore(appRedirectsServer(), ['domain' => 'example.com', ...$choice])->assertSessionHasNoErrors();

    expect(Application::query()->where('name', 'Shop')->sole()->twins_off)->toBe($off);
})->with([
    'unticked' => [['redirect_twin' => '0'], ['example.com']],
    'ticked' => [['redirect_twin' => '1'], null],
    'never asked' => [[], null],
]);

test('Add domain remembers a www redirect left unticked for the new domain only', function () {
    $server = appRedirectsServer();
    $application = appRedirectsApp($server, ['domain' => 'example.org']);

    test()->actingAs(appRedirectsMember($server))
        ->put(route('servers.applications.update', [$server, $application]), ['additional_domains' => ['example.com'], 'redirect_twin' => false])
        ->assertSessionHasNoErrors();

    expect($application->fresh()->twins_off)->toBe(['example.com']);
});

test('removing a domain forgets its redirect choice', function () {
    $server = appRedirectsServer();
    $application = appRedirectsApp($server, ['domain' => 'example.org', 'additional_domains' => ['example.com'], 'twins_off' => ['example.com']]);

    test()->actingAs(appRedirectsMember($server))
        ->delete(route('servers.applications.domains.destroy', [$server, $application]), ['domain' => 'example.com'])
        ->assertSessionHasNoErrors();

    expect($application->fresh()->twins_off)->toBeNull();
});

test('a redirect turned off stops being routed, and turned on again it is routed with its certificate', function () {
    $server = appRedirectsServer();
    $application = appRedirectsApp($server, ['domain' => 'example.com']);
    $owner = appRedirectsMember($server);

    test()->actingAs($owner)->delete(route('servers.applications.redirects.destroy', [$server, $application]), ['domain' => 'example.com'])
        ->assertSessionHas('success', 'www.example.com no longer redirects to example.com.');

    expect($application->fresh()->twins_off)->toBe(['example.com'])
        ->and(Activity::query()->where('description', 'domain_redirect_removed')->sole()->properties->toArray())->toEqual(['domain' => 'example.com', 'twin' => 'www.example.com']);
    Bus::assertDispatched(SyncApplicationRoute::class);

    test()->actingAs($owner)->post(route('servers.applications.redirects.store', [$server, $application]), ['domain' => 'example.com'])
        ->assertSessionHas('success', 'www.example.com now redirects to example.com.');

    expect($application->fresh()->twins_off)->toBeNull()
        ->and(Activity::query()->where('description', 'domain_redirect_added')->sole()->properties->toArray())->toEqual(['domain' => 'example.com', 'twin' => 'www.example.com']);
    Bus::assertChained([SyncApplicationRoute::class, SecureAppDomains::class]);
});

test('a redirect is refused for a domain the app lacks or one with no free twin', function (string $domain, string $error) {
    $server = appRedirectsServer();
    $application = appRedirectsApp($server, ['domain' => 'example.com', 'additional_domains' => ['app.example.org'], 'twins_off' => ['example.com', 'app.example.org']]);

    test()->actingAs(appRedirectsMember($server))
        ->post(route('servers.applications.redirects.store', [$server, $application]), ['domain' => $domain])
        ->assertSessionHasErrors(['domain' => $error]);
})->with([
    'not its domain' => ['example.net', "Shop doesn't answer at example.net."],
    'a subdomain' => ['app.example.org', "There's no address free to redirect to app.example.org."],
]);

test("someone who can't change the app can't change its redirects and isn't offered them", function () {
    $server = appRedirectsServer();
    $application = appRedirectsApp($server, ['domain' => 'example.com', 'twins_off' => ['example.com']]);
    $deployer = appRedirectsMember($server, TeamRole::Member);

    test()->actingAs($deployer)->post(route('servers.applications.redirects.store', [$server, $application]), ['domain' => 'example.com'])->assertForbidden();
    test()->actingAs($deployer)->get(route('servers.applications.show', [$server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.redirect_offers', [])->where('application.redirect_href', null));
    test()->actingAs(appRedirectsMember($server))->get(route('servers.applications.show', [$server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.redirect_offers', [['domain' => 'www.example.com', 'to' => 'example.com']]));
});

test('the twin lookup names the www or apex half of a typed domain, and nothing for other names', function (string $domain, ?string $twin) {
    $server = appRedirectsServer();

    test()->actingAs(appRedirectsMember($server))->getJson(route('servers.domain-twin', ['server' => $server, 'domain' => $domain]))
        ->assertOk()
        ->assertExactJson(['twin' => $twin]);
})->with([
    'an apex' => ['Example.com.', 'www.example.com'],
    'a www name' => ['www.example.com', 'example.com'],
    'a subdomain' => ['app.example.com', null],
    'not a domain' => ['not a domain', null],
]);

test("the twin lookup says nothing about another team's server", function () {
    $server = appRedirectsServer();
    $stranger = User::factory()->create();

    test()->actingAs($stranger)->getJson(route('servers.domain-twin', ['server' => $server, 'domain' => 'example.com']))->assertNotFound();
});
