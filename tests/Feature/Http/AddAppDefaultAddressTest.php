<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Network\AddressResolver;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return str_ends_with($host, '.apps.example.com') ? ['203.0.113.7'] : [];
        }
    });
});

function addAppDefaultServer(?string $domain = 'apps.example.com', string $ipv4 = '203.0.113.7'): Server
{
    $team = Team::factory()->create(['slug' => 'monoven', 'app_domain' => $domain]);

    return Server::factory()->for($team)->create(['name' => 'beelink', 'public_addresses' => ['ipv4' => $ipv4, 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
}

function addAppDefaultMember(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

    return $user->fresh();
}

function addAppDefaultStore(Server $server, array $overrides = []): TestResponse
{
    return test()->actingAs(addAppDefaultMember($server))->post(route('servers.applications.store', $server), [
        'name' => 'Shop Front',
        'type' => ApplicationType::Php->value,
        'framework' => 'laravel',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/public',
        'app_size' => 'small',
        ...$overrides,
    ]);
}

test('an app added without a domain gets its default address as its primary domain, and Laravel its APP_URL', function () {
    addAppDefaultStore(addAppDefaultServer())->assertSessionHasNoErrors();

    $application = Application::query()->where('name', 'Shop Front')->sole();

    expect($application->domain)->toBe('shop-front.apps.example.com')
        ->and($application->default_domain)->toBe('shop-front.apps.example.com')
        ->and(app(EnvironmentFile::class)->parse((string) $application->env_variables)['APP_URL'] ?? null)->toBe('https://shop-front.apps.example.com');
});

test('an app added with its own domain keeps it as primary and its APP_URL, and gets no default address', function () {
    addAppDefaultStore(addAppDefaultServer(), ['domain' => 'shop.example.org'])->assertSessionHasNoErrors();

    $application = Application::query()->where('name', 'Shop Front')->sole();

    expect($application->allDomains())->toBe(['shop.example.org'])
        ->and($application->default_domain)->toBeNull()
        ->and($application->default_domain_off)->toBeTrue()
        ->and(app(EnvironmentFile::class)->parse((string) $application->env_variables)['APP_URL'] ?? null)->toBe('https://shop.example.org');
});

test('an app added with its own domain gets no default address at its first deploy either, and its page offers one', function () {
    $server = addAppDefaultServer();
    addAppDefaultStore($server, ['domain' => 'shop.example.org'])->assertSessionHasNoErrors();
    $application = Application::query()->where('name', 'Shop Front')->sole();

    Deployment::factory()->for($application)->create(['server_id' => $server->id]);

    expect($application->fresh()->allDomains())->toBe(['shop.example.org']);

    test()->actingAs(addAppDefaultMember($server))->get(route('servers.applications.show', [$server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('application.default_address.address', 'shop-front.apps.example.com')
            ->where('application.default_address.state', 'open'));
});

test("a name whose default address is taken is fine when the app is added with its own domain, since it won't get that address", function () {
    $server = addAppDefaultServer();
    $other = Server::factory()->for(Team::factory()->create(['app_domain' => 'apps.example.com']))->create();
    Application::factory()->for($other)->create(['team_id' => $other->team_id, 'name' => 'Elsewhere', 'domain' => 'shop-front.apps.example.com', 'default_domain' => 'shop-front.apps.example.com']);

    addAppDefaultStore($server)->assertSessionHasErrors('name');
    addAppDefaultStore($server, ['domain' => 'shop.example.org'])->assertSessionHasNoErrors();

    expect(Application::query()->where('name', 'Shop Front')->sole()->allDomains())->toBe(['shop.example.org']);
});

test('a server the default domain does not reach adds the app without one', function () {
    addAppDefaultStore(addAppDefaultServer(ipv4: '198.51.100.4'))->assertSessionHasNoErrors();

    expect(Application::query()->where('name', 'Shop Front')->sole()->allDomains())->toBe([]);
});

test('Add an app says what address the app gets, or how to give apps one', function (?string $domain, string $ipv4, array $expected) {
    $server = addAppDefaultServer($domain, $ipv4);

    $this->actingAs(addAppDefaultMember($server))->get(route('servers.applications.create', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('server.default_domain', $expected));
})->with([
    'reaches this server' => ['apps.example.com', '203.0.113.7', ['domain' => 'apps.example.com', 'usable' => true, 'reason' => null, 'settings' => 'http://localhost/settings#default-domain']],
    'points elsewhere' => ['apps.example.com', '198.51.100.4', ['domain' => 'apps.example.com', 'usable' => false, 'reason' => "apps.example.com isn't set up for beelink yet.", 'settings' => 'http://localhost/settings#default-domain']],
    'none set' => [null, '203.0.113.7', ['domain' => null, 'usable' => false, 'reason' => null, 'settings' => 'http://localhost/settings#default-domain']],
]);

test('a developer on a server of their own is not sent to a setting they cannot change', function () {
    $server = addAppDefaultServer(null);
    $developer = addAppDefaultMember($server, TeamRole::Developer);
    $server->forceFill(['created_by' => $developer->id])->save();

    $this->actingAs($developer)->get(route('servers.applications.create', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('server.default_domain.domain', null)
        ->where('server.default_domain.settings', null));
});
