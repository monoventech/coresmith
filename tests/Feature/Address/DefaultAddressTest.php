<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\PointDefaultAddress;
use App\Jobs\ReleaseDefaultAddress;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Address\CloudAppDomain;
use App\Services\Address\CloudflareConnection;
use App\Services\Address\CloudflareDns;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use App\Services\Network\AddressResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const DEFAULT_ADDRESS_API = 'https://api.cloudflare.test/client/v4';

beforeEach(function () {
    Queue::fake();
    config(['coresmith.address.cloudflare_api' => DEFAULT_ADDRESS_API, 'app.url' => 'https://coresmith.example.net']);
});

function defaultAddressDns(array $wildcard, array $exact = []): object
{
    $resolver = new class($wildcard, $exact) implements AddressResolver
    {
        public int $asked = 0;

        public function __construct(private readonly array $wildcard, private readonly array $exact) {}

        public function addresses(string $host): array
        {
            $this->asked++;

            if (array_key_exists($host, $this->exact)) {
                return $this->exact[$host];
            }

            foreach ($this->wildcard as $suffix => $addresses) {
                if (str_ends_with($host, '.' . $suffix)) {
                    return $addresses;
                }
            }

            return [];
        }
    };

    app()->instance(AddressResolver::class, $resolver);

    return $resolver;
}

function defaultAddressCloudflare(string $zone, array $records = []): void
{
    CloudflareConnection::connect('cf-token');
    Http::fake(function (Request $request) use ($zone, $records) {
        return match (true) {
            str_contains($request->url(), '/zones?') => Http::response(['success' => true, 'errors' => [], 'result' => str_contains($request->url(), 'name=' . $zone) ? [['id' => 'zone-1', 'name' => $zone, 'account' => ['id' => 'acc']]] : []]),
            str_contains($request->url(), '/dns_records?') => Http::response(['success' => true, 'errors' => [], 'result' => array_values(array_filter($records, fn(array $record): bool => str_contains($request->url(), 'name=' . $record['name'])))]),
            default => Http::response(['success' => true, 'errors' => [], 'result' => ['id' => 'new']]),
        };
    });
}

function defaultAddressTeam(string $slug = 'monoven', ?string $domain = 'apps.example.com'): Team
{
    return Team::factory()->create(['slug' => $slug, 'app_domain' => $domain]);
}

function defaultAddressApp(array $attributes = [], ?Team $team = null): Application
{
    $team ??= defaultAddressTeam();
    $server = Server::factory()->for($team)->create([
        'name' => 'beelink',
        'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => ['2001:db8::7'], 'private' => [], 'checked_at' => now()->toIso8601String()],
    ]);

    return Application::factory()->for($team)->for($server)->create(['name' => 'Blog', ...$attributes]);
}

function defaultAddressEnsure(Application $application): ?string
{
    return app(DefaultAddress::class)->ensure($application);
}

function defaultAddressCloud(?string $domain = 'coresmith.app', ?string $token = 'cloud-token'): void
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

test('an app with no domain gets its name under the default domain as its primary domain', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp();

    expect(defaultAddressEnsure($application))->toBe('blog.apps.example.com')
        ->and($application->fresh()->domain)->toBe('blog.apps.example.com')
        ->and($application->fresh()->additional_domains)->toBeNull()
        ->and($application->fresh()->default_domain)->toBe('blog.apps.example.com');
    Queue::assertNotPushed(PointDefaultAddress::class);
});

test('a domain the person typed stays primary, and the default address answers beside it', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['domain' => 'blog.example.org']);

    defaultAddressEnsure($application);

    expect($application->fresh()->domain)->toBe('blog.example.org')
        ->and($application->fresh()->additional_domains)->toBe(['blog.apps.example.com'])
        ->and($application->fresh()->allDomains())->toBe(['blog.example.org', 'blog.apps.example.com']);
});

test("another team's app has the name, so this one gets no address, and nothing else stands in for it", function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    defaultAddressApp(['default_domain' => 'blog.apps.example.com', 'domain' => 'blog.apps.example.com'], defaultAddressTeam('acme'));
    $application = defaultAddressApp();

    expect(defaultAddressEnsure($application))->toBeNull()
        ->and($application->fresh()->default_domain)->toBeNull()
        ->and($application->fresh()->allDomains())->toBe([]);
});

test("Coresmith's own address is never handed to an app", function () {
    config(['app.url' => 'https://blog.apps.example.com']);
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBeNull();
});

test('a name that already has its own DNS record is left to whoever made it', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']], ['blog.apps.example.com' => ['192.0.2.50']]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBeNull();
});

test('with the token, a name with a record Coresmith did not make is taken, so the app gets no address and no records', function () {
    defaultAddressCloudflare('example.com', [['id' => 'r1', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '192.0.2.50', 'comment' => null]]);
    defaultAddressDns([]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBeNull();
    Queue::assertNotPushed(PointDefaultAddress::class);
});

test("an older Coresmith record for the name doesn't block it when it points at one of the team's servers", function (string $content, ?string $given) {
    defaultAddressCloudflare('example.com', [['id' => 'r1', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => $content, 'comment' => CloudflareDns::COMMENT]]);
    defaultAddressDns([]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBe($given);
})->with([
    "the team's server" => ['203.0.113.7', 'blog.apps.example.com'],
    'a server elsewhere' => ['198.51.100.9', null],
]);

test("a record this Coresmith wrote doesn't block the name, and one another Coresmith wrote takes it", function (string $by, ?string $given) {
    $comment = $by === 'this' ? app(CloudflareDns::class)->comment() : 'Managed by Coresmith at dev.coresmith.test (0123456789ab)';
    defaultAddressCloudflare('example.com', [['id' => 'r1', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '198.51.100.9', 'comment' => $comment]]);
    defaultAddressDns([]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBe($given);

    if ($given === null) {
        Queue::assertNotPushed(PointDefaultAddress::class);
    }
})->with([
    'this Coresmith' => ['this', 'blog.apps.example.com'],
    'another Coresmith on the same domain' => ['other', null],
]);

test("a deleted app's address is held for 30 days from other teams, then released", function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $gone = defaultAddressApp(['default_domain' => 'blog.apps.example.com', 'domain' => 'blog.apps.example.com'], defaultAddressTeam('acme'));
    $gone->delete();
    Application::withTrashed()->whereKey($gone->getKey())->update(['deleted_at' => now()->subDays(10)]);

    expect(defaultAddressEnsure(defaultAddressApp()))->toBeNull();

    Application::withTrashed()->whereKey($gone->getKey())->update(['deleted_at' => now()->subDays(31)]);
    $later = defaultAddressApp([], defaultAddressTeam('zeta'));

    expect(defaultAddressEnsure($later))->toBe('blog.apps.example.com')
        ->and(Application::withTrashed()->find($gone->getKey())->default_domain)->toBeNull();
});

test('the same team gets a deleted app\'s address straight back', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $team = defaultAddressTeam();
    $gone = defaultAddressApp(['default_domain' => 'blog.apps.example.com', 'domain' => 'blog.apps.example.com'], $team);
    $gone->delete();

    expect(defaultAddressEnsure(defaultAddressApp([], $team)))->toBe('blog.apps.example.com');
});

test('a server the domain does not reach gets no address', function () {
    defaultAddressDns(['apps.example.com' => ['192.0.2.50']]);
    $application = defaultAddressApp();

    expect(defaultAddressEnsure($application))->toBeNull()
        ->and($application->fresh()->allDomains())->toBe([]);
});

test('an app whose default address was removed does not get it back on its own', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);

    expect(defaultAddressEnsure(defaultAddressApp(['default_domain_off' => true])))->toBeNull();
});

test('a new default domain moves the address at the next ensure, and the old records are let go', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['domain' => 'blog.example.org', 'additional_domains' => ['blog.old.example.com'], 'default_domain' => 'blog.old.example.com']);

    expect(defaultAddressEnsure($application))->toBe('blog.apps.example.com')
        ->and($application->fresh()->allDomains())->toBe(['blog.example.org', 'blog.apps.example.com']);
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.old.example.com');
});

test('clearing the default domain drops the address, and the next domain becomes primary', function () {
    defaultAddressDns([]);
    $team = defaultAddressTeam(domain: null);
    $application = defaultAddressApp(['domain' => 'blog.apps.example.com', 'additional_domains' => ['blog.example.org'], 'default_domain' => 'blog.apps.example.com'], $team);

    expect(defaultAddressEnsure($application))->toBeNull()
        ->and($application->fresh()->domain)->toBe('blog.example.org')
        ->and($application->fresh()->additional_domains)->toBeNull()
        ->and($application->fresh()->default_domain)->toBeNull();
});

test('an app that already has its address is left alone without looking anything up', function () {
    $resolver = defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com']);

    expect(defaultAddressEnsure($application))->toBeNull()
        ->and($resolver->asked)->toBe(0);
});

test('queuing a deploy gives an app that has no address yet its default address', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp();

    Deployment::factory()->for($application)->create();

    expect($application->fresh()->default_domain)->toBe('blog.apps.example.com');
});

test('on Cloud, every app gets its name under the domain admin sets, with records Coresmith makes', function () {
    defaultAddressCloud();
    Http::fake(fn(Request $request) => match (true) {
        str_contains($request->url(), '/zones?') => Http::response(['success' => true, 'errors' => [], 'result' => str_contains($request->url(), 'name=coresmith.app') ? [['id' => 'zone-app', 'name' => 'coresmith.app', 'account' => ['id' => 'acc']]] : []]),
        default => Http::response(['success' => true, 'errors' => [], 'result' => []]),
    });
    defaultAddressDns([]);
    $application = defaultAddressApp([], defaultAddressTeam(domain: null));

    expect(defaultAddressEnsure($application))->toBe('blog.coresmith.app');
    Http::assertSent(fn(Request $request): bool => $request->hasHeader('Authorization', 'Bearer cloud-token'));
    Queue::assertPushed(PointDefaultAddress::class);
});

test('on Cloud without a token or a domain, no app gets an address', function (?string $domain, ?string $token) {
    defaultAddressCloud($domain, $token);
    defaultAddressDns(['coresmith.app' => ['203.0.113.7']]);

    expect(defaultAddressEnsure(defaultAddressApp([], defaultAddressTeam(domain: 'apps.example.com'))))->toBeNull();
})->with([
    'no token' => ['coresmith.app', null],
    'no domain' => [null, 'cloud-token'],
    'nothing set, as without the admin' => [null, null],
]);

test("on Cloud, the domain is the one admin sets, whatever a team's own setting says", function () {
    defaultAddressCloud('apps.example.org');

    expect(app(DefaultDomains::class)->for(defaultAddressTeam(domain: 'apps.example.com')))->toBe('apps.example.org')
        ->and(app(DefaultDomains::class)->for(null))->toBe('apps.example.org');
});

test('a renamed app moves its address to the new name, lets the old one go, and APP_URL follows', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['env_variables' => "APP_NAME=Blog\nAPP_URL=https://blog.apps.example.com\n"]);
    defaultAddressEnsure($application);

    $application->update(['name' => 'Shop Front']);

    expect(defaultAddressEnsure($application))->toBe('shop-front.apps.example.com')
        ->and($application->fresh()->allDomains())->toBe(['shop-front.apps.example.com'])
        ->and((string) $application->fresh()->env_variables)->toBe("APP_NAME=Blog\nAPP_URL=https://shop-front.apps.example.com\n");
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.apps.example.com');
});

test('an APP_URL that points somewhere else stays as it is when the address moves', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['domain' => 'blog.example.org', 'env_variables' => "APP_URL=https://blog.example.org\n"]);
    defaultAddressEnsure($application);

    $application->update(['name' => 'Shop']);
    defaultAddressEnsure($application);

    expect((string) $application->fresh()->env_variables)->toBe("APP_URL=https://blog.example.org\n")
        ->and($application->fresh()->allDomains())->toBe(['blog.example.org', 'shop.apps.example.com']);
});

test("an address from before names were enforced moves to the app's name when it's free", function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['domain' => 'blog-monoven.apps.example.com', 'default_domain' => 'blog-monoven.apps.example.com']);

    expect(defaultAddressEnsure($application))->toBe('blog.apps.example.com')
        ->and($application->fresh()->allDomains())->toBe(['blog.apps.example.com']);
});

test("an address from before names were enforced goes away when the app's name is taken", function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    defaultAddressApp(['default_domain' => 'blog.apps.example.com', 'domain' => 'blog.apps.example.com'], defaultAddressTeam('acme'));
    $application = defaultAddressApp(['domain' => 'blog-monoven.apps.example.com', 'default_domain' => 'blog-monoven.apps.example.com']);

    expect(defaultAddressEnsure($application))->toBeNull()
        ->and($application->fresh()->default_domain)->toBeNull()
        ->and($application->fresh()->allDomains())->toBe([]);
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog-monoven.apps.example.com');
});

function defaultAddressOwner(Team $team): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return $user->fresh();
}

function defaultAddressPick(User $user, Application $application, string $label): TestResponse
{
    return test()->actingAs($user)->put(route('servers.applications.default-domain.update', [$application->server, $application]), ['label' => $label]);
}

test('a name with dots gets dashes in its address, and an older address without them moves at the next ensure', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $team = defaultAddressTeam();
    $fresh = defaultAddressApp(['name' => 'dev.coresmith.io'], $team);
    $older = defaultAddressApp(['name' => 'app.coresmith.io', 'domain' => 'appcoresmithio.apps.example.com', 'default_domain' => 'appcoresmithio.apps.example.com'], $team);

    expect(defaultAddressEnsure($fresh))->toBe('dev-coresmith-io.apps.example.com')
        ->and(defaultAddressEnsure($older))->toBe('app-coresmith-io.apps.example.com')
        ->and(DefaultAddress::preview('dev.coresmith.io', 'coresmith.app'))->toBe('dev-coresmith-io.coresmith.app');
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'appcoresmithio.apps.example.com');
});

test('picking a name puts the new address where the old one was, lets the old one go, and APP_URL follows', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp(['env_variables' => "APP_URL=https://blog.apps.example.com\n"]);
    defaultAddressEnsure($application);
    $application->forceFill(['additional_domains' => ['blog.example.org']])->save();

    defaultAddressPick(defaultAddressOwner($application->team), $application, 'Journal')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved. Blog now answers at journal.apps.example.com.');

    expect($application->fresh())
        ->default_domain->toBe('journal.apps.example.com')
        ->address_label->toBe('journal')
        ->and($application->fresh()->allDomains())->toBe(['journal.apps.example.com', 'blog.example.org'])
        ->and((string) $application->fresh()->env_variables)->toBe("APP_URL=https://journal.apps.example.com\n");
    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.apps.example.com');
});

test('a picked address stays through deploys and renames, and picking the name again follows the name', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp();
    defaultAddressEnsure($application);
    $owner = defaultAddressOwner($application->team);
    defaultAddressPick($owner, $application, 'journal')->assertSessionHasNoErrors();

    Deployment::factory()->for($application->fresh())->create();
    $application->fresh()->update(['name' => 'Notebook']);

    expect(defaultAddressEnsure($application->fresh()))->toBe(null)
        ->and($application->fresh()->default_domain)->toBe('journal.apps.example.com');

    defaultAddressPick($owner, $application->fresh(), 'notebook')->assertSessionHasNoErrors();

    expect($application->fresh())->default_domain->toBe('notebook.apps.example.com')->address_label->toBeNull();
});

test('a reserved, taken or badly formed name is refused next to the field, and the address stays', function (string $label, string $message) {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    defaultAddressApp(['name' => 'Shop', 'domain' => 'shop.apps.example.com', 'default_domain' => 'shop.apps.example.com'], defaultAddressTeam('acme'));
    $application = defaultAddressApp();
    defaultAddressEnsure($application);

    defaultAddressPick(defaultAddressOwner($application->team), $application, $label)->assertSessionHasErrors(['label' => $message]);

    expect($application->fresh())->default_domain->toBe('blog.apps.example.com')->address_label->toBeNull();
})->with([
    'reserved' => ['www', 'www is reserved. Pick another name.'],
    'taken' => ['shop', 'shop.apps.example.com is taken. Pick another name.'],
    'a dash at the start' => ['-blog', 'Use letters, numbers and dashes, and start and end with a letter or number.'],
    'a dot' => ['my.blog', 'Use letters, numbers and dashes, and start and end with a letter or number.'],
    'empty' => ['', 'Type the name you want before .apps.example.com.'],
]);

test('only people who can change the app can pick its address, and only when the team has a default domain', function () {
    defaultAddressDns(['apps.example.com' => ['203.0.113.7']]);
    $application = defaultAddressApp();
    $member = User::factory()->create();
    $application->team->members()->attach($member, ['role' => TeamRole::Member->value]);

    defaultAddressPick($member->fresh(), $application, 'journal')->assertForbidden();

    $plain = defaultAddressApp([], defaultAddressTeam('plain', null));

    defaultAddressPick(defaultAddressOwner($plain->team), $plain, 'journal')->assertNotFound();
});

test("a name the server can't use yet leaves the app as it was, address turned off included", function () {
    defaultAddressDns([]);
    $application = defaultAddressApp(['default_domain_off' => true]);

    defaultAddressPick(defaultAddressOwner($application->team), $application, 'journal')
        ->assertSessionHas('error', "Coresmith couldn't give Blog journal.apps.example.com. Settings, General shows what beelink still needs.");

    expect($application->fresh())
        ->default_domain->toBeNull()
        ->default_domain_off->toBeTrue()
        ->address_label->toBeNull();
});
