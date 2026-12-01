<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\TeamRole;
use App\Jobs\ReleaseDefaultAddress;
use App\Models\Application;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Rules\AppAddressName;
use App\Services\Address\CloudAppDomain;
use App\Services\Address\CloudflareConnection;
use App\Services\Network\AddressResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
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

function appNameAddressServer(?string $domain = 'apps.example.com', string $slug = 'monoven'): Server
{
    $team = Team::factory()->create(['slug' => $slug, 'app_domain' => $domain]);

    return Server::factory()->for($team)->create(['name' => 'beelink', 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
}

function appNameAddressOwner(Server $server): User
{
    $user = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($user, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);

    return $user->fresh();
}

function appNameAddressStore(Server $server, string $name): TestResponse
{
    return test()->actingAs(appNameAddressOwner($server))->post(route('servers.applications.store', $server), [
        'name' => $name,
        'type' => ApplicationType::Php->value,
        'framework' => 'laravel',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/public',
        'app_size' => 'small',
    ]);
}

function appNameAddressApp(Server $server, array $attributes = []): Application
{
    return Application::factory()->for($server->team)->for($server)->create(['name' => 'Blog', ...$attributes]);
}

test('Add an app refuses a name whose address another app has, or one that slugs like an app already in the team', function (string $name, string $error) {
    $other = appNameAddressServer(slug: 'acme');
    appNameAddressApp($other, ['name' => 'Shop Front', 'domain' => 'shop-front.apps.example.com', 'default_domain' => 'shop-front.apps.example.com']);
    $server = appNameAddressServer();
    appNameAddressApp($server, ['name' => 'Ledger']);

    appNameAddressStore($server, $name)->assertSessionHasErrors(['name' => $error]);
})->with([
    'another team has the address' => ['Shop Front', 'shop-front.apps.example.com is taken. Pick another name.'],
    'an app in this team has the name' => ['ledger', 'ledger.apps.example.com is taken. Pick another name.'],
]);

test('Add an app refuses a name kept out of addresses, or one with no letters or numbers', function (string $name, string $error) {
    appNameAddressStore(appNameAddressServer(), $name)->assertSessionHasErrors(['name' => $error]);
})->with([
    'a mail name' => ['Mail', "mail.apps.example.com isn't available. Pick another name."],
    'no letters' => ['!!!', "Use a letter or number in the name. It becomes the app's address on apps.example.com."],
]);

test('without a default domain, names are as free as before', function () {
    $server = appNameAddressServer(null);
    appNameAddressApp($server, ['name' => 'Shop Front']);

    appNameAddressStore($server, 'Shop Front')->assertSessionHasNoErrors();
});

test('on Cloud, a name is checked against every team as soon as admin sets the domain, even before addresses are on', function () {
    config(['coresmith.edition' => 'cloud']);
    app()->instance(CloudAppDomain::class, new class implements CloudAppDomain
    {
        public function domain(): ?string
        {
            return 'coresmith.app';
        }

        public function token(): ?string
        {
            return null;
        }
    });
    $other = appNameAddressServer(null, 'acme');
    appNameAddressApp($other, ['name' => 'Orbit', 'domain' => 'orbit.coresmith.app', 'default_domain' => 'orbit.coresmith.app']);
    $team = Team::factory()->create(['slug' => 'monoven']);
    $check = fn(string $name) => Validator::make(['name' => $name], ['name' => [new AppAddressName($team)]])->errors()->first('name');

    expect($check('Orbit'))->toBe('orbit.coresmith.app is taken. Pick another name.')
        ->and($check('Admin'))->toBe("admin.coresmith.app isn't available. Pick another name.")
        ->and($check('Nova'))->toBe('');
});

test('renaming an app moves its address to the new name at once and lets the old one go', function () {
    $server = appNameAddressServer();
    $application = appNameAddressApp($server, ['domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);

    $this->actingAs(appNameAddressOwner($server))->put(route('servers.applications.update', [$server, $application]), ['name' => 'Shop Front'])->assertSessionHasNoErrors();

    expect($application->fresh()->default_domain)->toBe('shop-front.apps.example.com')
        ->and($application->fresh()->allDomains())->toBe(['shop-front.apps.example.com']);
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.apps.example.com');
});

test('renaming to a name whose address is taken is refused, and the address stays', function () {
    $server = appNameAddressServer();
    appNameAddressApp($server, ['name' => 'Shop', 'domain' => 'shop.apps.example.com', 'default_domain' => 'shop.apps.example.com']);
    $application = appNameAddressApp($server, ['domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);

    $this->actingAs(appNameAddressOwner($server))->put(route('servers.applications.update', [$server, $application]), ['name' => 'Shop'])
        ->assertSessionHasErrors(['name' => 'shop.apps.example.com is taken. Pick another name.']);

    expect($application->fresh()->name)->toBe('Blog')
        ->and($application->fresh()->default_domain)->toBe('blog.apps.example.com');
});

test('a name that only changes case or spacing keeps its address, and other settings save past an older duplicate', function () {
    $server = appNameAddressServer();
    appNameAddressApp($server, ['name' => 'Blog']);
    $application = appNameAddressApp($server, ['name' => 'Blog', 'domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);
    $owner = appNameAddressOwner($server);

    $this->actingAs($owner)->put(route('servers.applications.update', [$server, $application]), ['name' => 'BLOG'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->put(route('servers.applications.update', [$server, $application]), ['run_migrations' => true])->assertSessionHasNoErrors();

    expect($application->fresh()->default_domain)->toBe('blog.apps.example.com');
});

test('an app with its default address turned off can take any name', function () {
    $server = appNameAddressServer();
    appNameAddressApp($server, ['name' => 'Shop', 'domain' => 'shop.apps.example.com', 'default_domain' => 'shop.apps.example.com']);
    $application = appNameAddressApp($server, ['domain' => 'blog.example.org', 'default_domain_off' => true]);

    $this->actingAs(appNameAddressOwner($server))->put(route('servers.applications.update', [$server, $application]), ['name' => 'Shop'])->assertSessionHasNoErrors();

    expect($application->fresh()->name)->toBe('Shop')
        ->and($application->fresh()->default_domain)->toBeNull();
});

test("the app page offers the app's own address, or says why it can't have one", function (array $holder, bool $off, string $state) {
    $server = appNameAddressServer();

    if ($holder !== []) {
        appNameAddressApp(appNameAddressServer(slug: 'acme'), $holder);
    }

    $application = appNameAddressApp($server, ['domain' => 'blog.example.org', 'default_domain_off' => $off]);

    $this->actingAs(appNameAddressOwner($server))->get(route('servers.applications.show', [$server, $application]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.default_address.address', 'blog.apps.example.com')
        ->where('application.default_address.state', $state));
})->with([
    'free, after its address was removed' => [[], true, 'open'],
    'taken by another team' => [['name' => 'Blog', 'domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com'], false, 'taken'],
]);

test('the app page offers no address the app already answers at', function () {
    $server = appNameAddressServer();
    $application = appNameAddressApp($server, ['domain' => 'Blog.Apps.Example.com', 'additional_domains' => ['blog.example.org']]);

    $this->actingAs(appNameAddressOwner($server))->get(route('servers.applications.show', [$server, $application]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.default_address', null));
});

function appNameAddressCloudflare(array $records, bool $reachable = true): void
{
    config(['coresmith.address.cloudflare_api' => 'https://api.cloudflare.test/client/v4']);
    CloudflareConnection::connect('cf-token');
    Http::fake(fn(Request $request) => match (true) {
        str_contains($request->url(), '/zones?') => Http::response(['success' => true, 'errors' => [], 'result' => str_contains($request->url(), 'name=example.com') ? [['id' => 'zone-1', 'name' => 'example.com', 'account' => ['id' => 'acc']]] : []]),
        !$reachable => Http::failedConnection(),
        str_contains($request->url(), '/dns_records?') => Http::response(['success' => true, 'errors' => [], 'result' => array_values(array_filter($records, fn(array $record): bool => str_contains($request->url(), 'name=' . $record['name'] . '&')))]),
        default => Http::response(['success' => true, 'errors' => [], 'result' => ['id' => 'new']]),
    });
}

test("Add an app refuses a name whose address has a record Coresmith didn't write here, like one from another Coresmith on the same domain", function (?string $comment) {
    appNameAddressCloudflare([['id' => 'r1', 'type' => 'A', 'name' => 'shop.apps.example.com', 'content' => '198.51.100.9', 'comment' => $comment]]);

    appNameAddressStore(appNameAddressServer(), 'Shop')->assertSessionHasErrors(['name' => 'shop.apps.example.com is taken. Pick another name.']);
})->with([
    'another Coresmith' => ['Managed by Coresmith at dev.coresmith.test (0123456789ab)'],
    'someone by hand' => [null],
]);

test("a name stays allowed when Cloudflare can't be reached to look at its records", function () {
    appNameAddressCloudflare([], reachable: false);

    appNameAddressStore(appNameAddressServer(), 'Shop')->assertSessionDoesntHaveErrors(['name']);
});
