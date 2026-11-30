<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\ReleaseDefaultAddress;
use App\Jobs\SecureAppDomains;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Rules\DomainAvailable;
use App\Services\Address\CloudAppDomain;
use App\Services\Address\CloudflareConnection;
use App\Services\Network\AddressResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Queue::fake();
    Bus::fake([SyncApplicationRoute::class, SecureAppDomains::class]);
});

function domainRemovalApp(array $attributes = [], ?string $teamDomain = 'apps.example.com'): Application
{
    $team = Team::factory()->create(['slug' => 'monoven', 'app_domain' => $teamDomain]);
    $server = Server::factory()->for($team)->create(['name' => 'beelink', 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);

    return Application::factory()->for($team)->for($server)->create(['name' => 'Blog', 'current_release' => '20261129-100000', ...$attributes]);
}

function domainRemovalMember(Application $application, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $application->team_id]);
    $application->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

    return $user->fresh();
}

function domainRemovalDrop(Application $application, string $domain, ?User $user = null): TestResponse
{
    return test()->actingAs($user ?? domainRemovalMember($application))->delete(route('servers.applications.domains.destroy', [$application->server, $application]), ['domain' => $domain]);
}

test('removing an extra domain keeps the rest, records it and routes the app again', function () {
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'additional_domains' => ['old.example.com', 'shop.example.com']]);

    domainRemovalDrop($application, 'OLD.example.com')->assertSessionHas('success', 'Removed old.example.com.');

    expect($application->fresh()->allDomains())->toBe(['blog.example.com', 'shop.example.com'])
        ->and(Activity::query()->where('description', 'domain_removed')->sole()->properties->toArray())->toEqual(['domain' => 'old.example.com']);
    Bus::assertChained([SyncApplicationRoute::class]);
});

test('removing the primary domain makes the next one primary', function () {
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'additional_domains' => ['shop.example.com']]);

    domainRemovalDrop($application, 'blog.example.com');

    expect($application->fresh()->domain)->toBe('shop.example.com')
        ->and($application->fresh()->additional_domains)->toBeNull();
});

test('removing the default address keeps it off and lets its records go', function () {
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'additional_domains' => ['blog.apps.example.com'], 'default_domain' => 'blog.apps.example.com']);

    domainRemovalDrop($application, 'blog.apps.example.com');

    expect($application->fresh()->allDomains())->toBe(['blog.example.com'])
        ->and($application->fresh()->default_domain)->toBeNull()
        ->and($application->fresh()->default_domain_off)->toBeTrue();
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.apps.example.com');
});

test('removing the last domain takes the route down', function () {
    $application = domainRemovalApp(['domain' => 'blog.example.com']);

    domainRemovalDrop($application, 'blog.example.com');

    expect($application->fresh()->allDomains())->toBe([]);
    Bus::assertDispatched(SyncApplicationRoute::class, fn(SyncApplicationRoute $job): bool => $job->unroute === true);
});

test('a domain the app does not have is refused, and a deployer cannot remove one', function () {
    $application = domainRemovalApp(['domain' => 'blog.example.com']);

    domainRemovalDrop($application, 'shop.example.com')->assertSessionHasErrors(['domain' => "Blog doesn't answer at shop.example.com."]);
    domainRemovalDrop($application, 'blog.example.com', domainRemovalMember($application, TeamRole::Member))->assertForbidden();

    expect($application->fresh()->allDomains())->toBe(['blog.example.com']);
});

test('the default address comes back when asked, and the app is routed and secured', function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return str_ends_with($host, '.apps.example.com') ? ['203.0.113.7'] : [];
        }
    });
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'default_domain_off' => true]);

    $this->actingAs(domainRemovalMember($application))
        ->post(route('servers.applications.default-domain.restore', [$application->server, $application]))
        ->assertSessionHas('success', 'Added blog.apps.example.com.');

    expect($application->fresh()->allDomains())->toBe(['blog.example.com', 'blog.apps.example.com'])
        ->and($application->fresh()->default_domain_off)->toBeFalse();
    Bus::assertChained([SyncApplicationRoute::class, SecureAppDomains::class]);
});

test('when the server cannot use the domain, bringing the address back says where to look', function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'default_domain_off' => true]);

    $this->actingAs(domainRemovalMember($application))
        ->post(route('servers.applications.default-domain.restore', [$application->server, $application]))
        ->assertSessionHas('error', "Coresmith couldn't give Blog an address on apps.example.com. Settings, General shows what beelink still needs.");
});

test('the app page offers the default address only to an app without one, and names the default one', function () {
    $without = domainRemovalApp(['domain' => 'blog.example.com', 'default_domain_off' => true]);
    $owner = domainRemovalMember($without);

    $this->actingAs($owner)->get(route('servers.applications.show', [$without->server, $without]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.default_domain', null)
        ->where('application.default_address.domain', 'apps.example.com')
        ->where('application.domain_remove_href', route('servers.applications.domains.destroy', [$without->server, $without])));

    $without->forceFill(['additional_domains' => ['blog.apps.example.com'], 'default_domain' => 'blog.apps.example.com', 'default_domain_off' => false])->save();

    $this->actingAs($owner)->get(route('servers.applications.show', [$without->server, $without]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.default_domain', 'blog.apps.example.com')
        ->where('application.default_address', null));
});

test('adding a domain to an app whose only domain is its default address makes the new one primary', function () {
    $application = domainRemovalApp(['domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);

    $this->actingAs(domainRemovalMember($application))
        ->put(route('servers.applications.update', [$application->server, $application]), ['domain' => 'blog.example.com', 'additional_domains' => ['blog.apps.example.com']])
        ->assertSessionHas('success', 'Saved.');

    expect($application->fresh()->allDomains())->toBe(['blog.example.com', 'blog.apps.example.com'])
        ->and($application->fresh()->default_domain)->toBe('blog.apps.example.com');
});

test("another app's default address cannot be added by hand, even after that app is deleted", function () {
    $holder = domainRemovalApp(['domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);
    $server = Server::factory()->create();
    $other = Application::factory()->for($server->team)->for($server)->create(['domain' => null]);
    $holder->delete();
    $user = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($user, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);

    $this->actingAs($user->fresh())
        ->put(route('servers.applications.update', [$server, $other]), ['domain' => 'blog.apps.example.com'])
        ->assertSessionHasErrors(['domain' => 'Another app already uses blog.apps.example.com. Remove it from that app first, or pick another domain.']);
});

function domainRemovalCloud(?string $domain, ?string $token): void
{
    config(['coresmith.edition' => 'cloud']);
    app()->instance(CloudAppDomain::class, new class($domain, $token) implements CloudAppDomain
    {
        public function __construct(private readonly ?string $domain, private readonly ?string $token) {}

        public function domain(): ?string
        {
            return $this->domain;
        }

        public function token(): ?string
        {
            return $this->token;
        }
    });
}

test('on Cloud, nobody adds the domain admin sets, or a name under it, by hand, even while Cloud gives no addresses', function (?string $token, string $domain) {
    domainRemovalCloud('coresmith.app', $token);
    $application = domainRemovalApp(['domain' => null], null);

    $validator = Validator::make(['domain' => $domain], ['domain' => [new DomainAvailable($application)]]);

    expect($validator->errors()->first('domain'))->toBe("Addresses on coresmith.app come from the app's name. Add a domain you own instead.");
})->with([
    'addresses on' => ['cloud-token', 'shop.coresmith.app'],
    'addresses off' => [null, 'shop.coresmith.app'],
    'the domain itself' => ['cloud-token', 'coresmith.app'],
    'two levels down' => [null, 'a.shop.coresmith.app'],
]);

test("on Cloud, bringing the address back names what's missing, since Cloud has no default domain card in Settings", function (bool $seesZone, bool $open, bool $held, string $error) {
    domainRemovalCloud('coresmith.app', 'cloud-token');
    config(['coresmith.address.cloudflare_api' => 'https://api.cloudflare.test/client/v4']);
    Http::fake(fn(Request $request) => Http::response(['success' => true, 'errors' => [], 'result' => $seesZone && str_contains($request->url(), 'name=coresmith.app') ? [['id' => 'zone-1', 'name' => 'coresmith.app', 'account' => ['id' => 'acc']]] : []]));
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'default_domain_off' => true], null);
    $application->team->forceFill(['trial_ends_at' => now()->addDays(14)])->save();
    $application->server->forceFill(['public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => $open, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]])->save();

    if ($held) {
        $other = Server::factory()->create();
        Application::factory()->for($other->team)->for($other)->create(['name' => 'Blog', 'domain' => 'blog.coresmith.app', 'default_domain' => 'blog.coresmith.app']);
    }

    $this->actingAs(domainRemovalMember($application))
        ->post(route('servers.applications.default-domain.restore', [$application->server, $application]))
        ->assertSessionHas('error', $error);

    expect($application->fresh()->default_domain)->toBeNull();
})->with([
    'the server is closed' => [true, false, false, "Coresmith couldn't give Blog an address on coresmith.app. Visitors can't reach beelink on any of its addresses yet, so its apps can't use this domain."],
    "Cloud's token can't see the zone" => [false, true, false, "Coresmith couldn't give Blog an address on coresmith.app. Try again later."],
    'another app took the name since the page loaded' => [true, true, true, "Coresmith couldn't give Blog an address on coresmith.app. Reload the page to see why."],
]);

test('bringing the address back says the name is taken when another Coresmith on the same domain has a record for it', function (bool $cloud) {
    config(['coresmith.address.cloudflare_api' => 'https://api.cloudflare.test/client/v4']);
    $domain = $cloud ? 'coresmith.app' : 'apps.example.com';

    if ($cloud) {
        domainRemovalCloud('coresmith.app', 'cloud-token');
    } else {
        CloudflareConnection::connect('cf-token');
    }

    Http::fake(fn(Request $request) => match (true) {
        str_contains($request->url(), '/zones?') => Http::response(['success' => true, 'errors' => [], 'result' => str_contains($request->url(), 'name=' . ($cloud ? 'coresmith.app' : 'example.com') . '&') || str_ends_with($request->url(), 'name=' . ($cloud ? 'coresmith.app' : 'example.com')) ? [['id' => 'zone-1', 'name' => $cloud ? 'coresmith.app' : 'example.com', 'account' => ['id' => 'acc']]] : []]),
        str_contains($request->url(), "name=blog.{$domain}&") => Http::response(['success' => true, 'errors' => [], 'result' => [['id' => 'r1', 'type' => 'A', 'name' => "blog.{$domain}", 'content' => '198.51.100.9', 'comment' => 'Managed by Coresmith at dev.coresmith.test (0123456789ab)']]]),
        default => Http::response(['success' => true, 'errors' => [], 'result' => []]),
    });
    $application = domainRemovalApp(['domain' => 'blog.example.com', 'default_domain_off' => true], $cloud ? null : 'apps.example.com');
    $application->team->forceFill(['trial_ends_at' => now()->addDays(14)])->save();

    $this->actingAs(domainRemovalMember($application))
        ->post(route('servers.applications.default-domain.restore', [$application->server, $application]))
        ->assertSessionHas('error', "Coresmith couldn't give Blog an address on {$domain}. blog.{$domain} is taken. Rename the app to give it one.");

    expect($application->fresh()->default_domain)->toBeNull();
})->with([
    'on Cloud' => [true],
    'self-hosted' => [false],
]);

test('on Cloud with no domain set in admin, a coresmith.app name is just a domain', function () {
    domainRemovalCloud(null, null);
    $application = domainRemovalApp(['domain' => null], null);

    $validator = Validator::make(['domain' => 'shop.coresmith.app'], ['domain' => [new DomainAvailable($application)]]);

    expect($validator->errors()->has('domain'))->toBeFalse();
});

test('self-hosted Coresmith can serve a name under coresmith.app, since only Cloud keeps that domain', function () {
    $application = domainRemovalApp(['domain' => null], null);

    $validator = Validator::make(['domain' => 'status.coresmith.app'], ['domain' => [new DomainAvailable($application)]]);

    expect($validator->errors()->has('domain'))->toBeFalse();
});
