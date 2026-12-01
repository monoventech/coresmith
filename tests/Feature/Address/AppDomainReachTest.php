<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Events\DeploymentSucceeded;
use App\Jobs\CheckCertificates;
use App\Jobs\CheckDomainReach;
use App\Jobs\DetachApplication;
use App\Jobs\SecureAppDomains;
use App\Jobs\SyncApplicationRoute;
use App\Listeners\CheckNewDomainsAfterDeploy;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerTunnel;
use App\Models\User;
use App\Services\Address\AppDomainReach;
use App\Services\Network\AddressResolver;
use App\Services\Server\CertificateCheck;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    config(['coresmith.address.reach_url' => 'https://get.coresmith.io/v1/reach']);
});

function appReachIpv6(): string
{
    return '2a06:5902:360e:2700:9ec7:d3ff:feb8:32b8';
}

function appReachDns(array $records): void
{
    app()->instance(AddressResolver::class, new class($records) implements AddressResolver
    {
        public function __construct(private readonly array $records) {}

        public function addresses(string $host): array
        {
            return $this->records;
        }
    });
}

function appReachServerOutput(bool $ipv4Open, bool $ipv6 = true): string
{
    return implode("\n", [
        '== inet6',
        ...($ipv6 ? ['2a065902360e27001111222233334444 02 40 00 01     enp1s0', '2a065902360e27009ec7d3fffeb832b8 02 40 00 80     enp1s0'] : []),
        'fe80000000000000020000fffe000001 02 40 20 80     enp1s0',
        '== addresses',
        '127.0.0.1/8',
        '192.168.0.248/24',
        ...($ipv6 ? [appReachIpv6() . '/64'] : []),
        '== direct',
        (string) json_encode(['address' => '203.0.113.7', 'ports' => ['80' => $ipv4Open, '443' => $ipv4Open]]),
    ]);
}

function appReachSsh(string $serverOutput, ?string $hostAnswer = null): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo("echo '== inet6'", $serverOutput);

    if ($hostAnswer !== null) {
        $transport->respondTo('host=', $hostAnswer);
    }

    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function appReachApp(array $attributes = []): Application
{
    $server = Server::factory()->create(['name' => 'beelink', 'host_key_fingerprint' => null]);

    return Application::factory()->for($server->team)->for($server)->create(['domain' => 'notes.example.net', ...$attributes]);
}

function appReachMember(Application $application, TeamRole $role): User
{
    $user = User::factory()->create(['current_team_id' => $application->team_id]);
    $application->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $role !== TeamRole::Developer]);

    return $user->fresh();
}

test('a domain on a server whose IPv4 address answers is told to add an A record', function () {
    $application = appReachApp();
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: true));

    $report = app(AppDomainReach::class)->check($application)['notes.example.net'];

    expect($report->ready)->toBeFalse()
        ->and($report->problems)->toBe(["notes.example.net doesn't point anywhere yet. Add an A record pointing at 203.0.113.7, then check again."]);
});

test('a domain the tunnel left alone says why and what to do next, instead of asking for an address the internet can\'t reach', function () {
    $application = appReachApp(['domain' => 'shop.example.net', 'additional_domains' => []]);
    ServerTunnel::query()->create(['server_id' => $application->server_id, 'state' => ServerTunnel::OPEN, 'hosts' => [], 'skipped' => [['host' => 'shop.example.net', 'reason' => "shop.example.net points at 203.0.113.9, which isn't this server, so Coresmith left it alone."]]]);
    appReachDns(['203.0.113.9']);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['shop.example.net'];

    expect($report->ready)->toBeFalse()
        ->and($report->problems)->toBe([
            "shop.example.net points at 203.0.113.9, which isn't this server, so Coresmith left it alone.",
            "Until shop.example.net goes through this server's Cloudflare tunnel, visitors on IPv4 can't reach it. After you fix that, choose Check again under IPv4 through Cloudflare on the server's Network tab.",
        ])
        ->and($report->records)->toBe([]);
});

test("a domain the tunnel hasn't routed yet reads as on its way, with nothing to fix", function () {
    $application = appReachApp(['domain' => 'shop.example.net', 'additional_domains' => []]);
    ServerTunnel::query()->create(['server_id' => $application->server_id, 'state' => ServerTunnel::OPEN, 'hosts' => [], 'skipped' => []]);
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['shop.example.net'];

    expect($report->ready)->toBeNull()
        ->and($report->problems)->toBe([])
        ->and($report->notes)->toBe(["Coresmith is adding shop.example.net to this server's Cloudflare tunnel. It usually takes a few seconds."])
        ->and($report->records)->toBe([]);
});

test("a domain the tunnel couldn't take says what went wrong", function () {
    $application = appReachApp(['domain' => 'shop.example.net', 'additional_domains' => []]);
    ServerTunnel::query()->create(['server_id' => $application->server_id, 'state' => ServerTunnel::OPEN, 'hosts' => [], 'skipped' => [], 'error' => "Cloudflare didn't accept the change. Try again."]);
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['shop.example.net'];

    expect($report->ready)->toBeFalse()
        ->and($report->problems)->toBe(["Coresmith couldn't add shop.example.net to this server's Cloudflare tunnel. Cloudflare didn't accept the change. Try again."]);
});

test('a name the tunnel cannot carry is never told to turn the tunnel on while it is on', function () {
    $application = appReachApp(['domain' => 'notes.internal', 'additional_domains' => []]);
    ServerTunnel::query()->create(['server_id' => $application->server_id, 'state' => ServerTunnel::OPEN, 'hosts' => [], 'skipped' => []]);
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['notes.internal'];

    expect(implode(' ', $report->problems))->not->toContain('Turn on IPv4 through Cloudflare')
        ->and($report->problems)->not->toBe([]);
});

test('a domain on a home server nobody reaches over IPv4 is told to turn on IPv4 through Cloudflare, with port forwarding for an address of its own', function () {
    $application = appReachApp();
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['notes.example.net'];

    expect($report->problems)->toBe(["notes.example.net doesn't point anywhere yet, and this server's IPv4 address, 203.0.113.7, doesn't answer on ports 80 and 443 from the internet. Turn on IPv4 through Cloudflare on the server's Network tab, then check again. If 203.0.113.7 is yours alone, you can instead forward ports 80 and 443 to 192.168.0.248 and add an A record for it."])
        ->and($report->records)->toBe([
            ['type' => 'A', 'name' => 'notes.example.net', 'value' => '203.0.113.7', 'note' => 'Only if the address is yours and you can forward ports 80 and 443'],
        ]);
});

test('an AAAA record the internet reaches reads as reachable, asked from the server over IPv6', function () {
    $application = appReachApp();
    appReachDns([appReachIpv6()]);
    $transport = appReachSsh(appReachServerOutput(ipv4Open: false), json_encode(['address' => appReachIpv6(), 'http' => ['reachable' => true, 'status' => 308], 'https' => ['reachable' => true, 'status' => 200]]) . "\n200");

    $report = app(AppDomainReach::class)->check($application)['notes.example.net'];
    $asked = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'host='));

    expect($report->ready)->toBeTrue()
        ->and($report->problems)->toBe([])
        ->and($asked)->toContain('curl -6')
        ->and($asked)->toContain("--interface '2a06:5902:360e:2700:9ec7:d3ff:feb8:32b8'")
        ->and($asked)->toContain('host=notes.example.net');
});

test("an AAAA record a home router's IPv6 firewall blocks says to allow ports 80 and 443 there", function () {
    $application = appReachApp();
    appReachDns([appReachIpv6()]);
    appReachSsh(appReachServerOutput(ipv4Open: false), json_encode(['address' => appReachIpv6(), 'http' => ['reachable' => false, 'status' => null], 'https' => ['reachable' => false, 'status' => null]]) . "\n200");

    $report = app(AppDomainReach::class)->check($application)['notes.example.net'];

    expect($report->ready)->toBeFalse()
        ->and($report->problems)->toBe(['notes.example.net points at 2a06:5902:360e:2700:9ec7:d3ff:feb8:32b8, which doesn\'t answer on ports 80 and 443 from the internet. Allow those ports to 2a06:5902:360e:2700:9ec7:d3ff:feb8:32b8 in your router\'s IPv6 firewall, then check again.']);
});

test('a temporary IPv6 address is never offered as the one to point a domain at', function () {
    $application = appReachApp();
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    $report = app(AppDomainReach::class)->check($application)['notes.example.net'];

    expect($report->problems[0])->not->toContain('2a06:5902:360e:2700:1111:2222:3333:4444');
});

test("the check stores each domain's reading on the app", function () {
    $this->travelTo(now()->startOfMinute());
    $application = appReachApp(['additional_domains' => ['www.notes.example.net']]);
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: true));

    app()->call([new CheckDomainReach($application), 'handle']);

    $reach = $application->fresh()->domain_reach;

    expect(array_keys($reach))->toBe(['notes.example.net', 'www.notes.example.net'])
        ->and($reach['notes.example.net']['ready'])->toBeFalse()
        ->and($reach['notes.example.net']['problems'][0])->toStartWith("notes.example.net doesn't point anywhere yet.")
        ->and($reach['notes.example.net']['records'])->toEqual([['type' => 'A', 'name' => 'notes.example.net', 'value' => '203.0.113.7', 'note' => null]])
        ->and($reach['notes.example.net']['checked_at'])->toBe(now()->toIso8601String());
});

test("the check keeps what it learned about the server's addresses, for the next domain added there", function () {
    $this->travelTo(now()->startOfMinute());
    $application = appReachApp();
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: false));

    app()->call([new CheckDomainReach($application), 'handle']);

    expect($application->server->fresh()->public_addresses)->toEqual([
        'ipv4' => '203.0.113.7',
        'ipv4_open' => false,
        'ipv6' => [appReachIpv6()],
        'private' => [],
        'checked_at' => now()->toIso8601String(),
    ])->and($application->server->fresh()->public_addresses['ipv4_open'])->toBeFalse();
});

test('a check that cannot reach the server says so for each domain', function () {
    $application = appReachApp();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());

    app()->call([new CheckDomainReach($application), 'handle']);

    $reading = $application->fresh()->domain_reach['notes.example.net'];

    expect($reading['ready'])->toBeNull()
        ->and($reading['problems'])->toBe([])
        ->and($reading['notes'])->toBe(["Coresmith couldn't reach beelink to check notes.example.net. It checks again after the next deploy, or when you press Check again."]);
});

test('adding a domain to a live app secures it once it is routed', function () {
    Bus::fake();
    $application = appReachApp(['current_release' => '20261113-120000']);
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->put(route('servers.applications.update', [$application->server, $application]), ['additional_domains' => ['www.notes.example.net']])
        ->assertSessionHasNoErrors();

    Bus::assertChained([SyncApplicationRoute::class, SecureAppDomains::class]);
});

test('removing a domain only routes the app again', function () {
    Bus::fake();
    $application = appReachApp(['current_release' => '20261113-120000', 'additional_domains' => ['www.notes.example.net']]);
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->put(route('servers.applications.update', [$application->server, $application]), ['additional_domains' => []])
        ->assertSessionHasNoErrors();

    Bus::assertDispatched(SyncApplicationRoute::class);
    Bus::assertNotDispatched(CheckDomainReach::class);
    Bus::assertNotDispatched(SecureAppDomains::class);
});

test('a deploy secures every app with a domain not yet reachable or without a certificate, and leaves the rest alone', function () {
    Bus::fake([SecureAppDomains::class]);
    $fresh = appReachApp();
    $unreachable = appReachApp(['domain_reach' => ['notes.example.net' => ['ready' => false, 'problems' => ['notes.example.net needs an AAAA record.'], 'notes' => [], 'checked_at' => now()->toIso8601String()]]]);
    $uncertified = appReachApp(['domain_reach' => ['notes.example.net' => ['ready' => true, 'problems' => [], 'notes' => [], 'checked_at' => now()->toIso8601String()]]]);
    $settled = appReachApp(['domain_reach' => ['notes.example.net' => ['ready' => true, 'problems' => [], 'notes' => [], 'checked_at' => now()->toIso8601String()]]]);
    Cache::put(CertificateCheck::cacheKey($settled), ['domains' => ['notes.example.net' => ['expires_at' => now()->addDays(60)->toIso8601String(), 'checked_at' => now()->toIso8601String()]]], now()->addDay());

    foreach ([$fresh, $unreachable, $uncertified, $settled] as $application) {
        app(CheckNewDomainsAfterDeploy::class)->handle(new DeploymentSucceeded(Deployment::factory()->for($application)->create()));
    }

    Bus::assertDispatchedTimes(SecureAppDomains::class, 3);
    Bus::assertNotDispatched(SecureAppDomains::class, fn(SecureAppDomains $job): bool => $job->application->is($settled));
});

test('the deploy listener is wired to successful deploys', function () {
    Event::fake();

    Event::assertListening(DeploymentSucceeded::class, CheckNewDomainsAfterDeploy::class);
});

test('anyone who can change an app can check its domains again, and nobody else can', function () {
    Bus::fake([CheckDomainReach::class]);
    $application = appReachApp();
    $owner = appReachMember($application, TeamRole::Owner);
    $deployer = appReachMember($application, TeamRole::Member);

    $this->actingAs($deployer)->post(route('servers.applications.domains.check', [$application->server, $application]))->assertForbidden();
    $this->actingAs($owner)->post(route('servers.applications.domains.check', [$application->server, $application]))
        ->assertRedirect()
        ->assertSessionHas('success', 'Checking from outside. The results show here in a few seconds.');

    Bus::assertDispatchedTimes(CheckDomainReach::class, 1);
});

test("the app page shows each domain's last reading, the records it asks for, and where to check again", function () {
    $this->travelTo(now()->setTime(12, 0));
    $record = ['type' => 'AAAA', 'name' => 'notes.example.net', 'value' => appReachIpv6()];
    $application = appReachApp([
        'additional_domains' => ['www.notes.example.net'],
        'domain_reach' => [
            'notes.example.net' => ['ready' => false, 'problems' => ['notes.example.net needs an AAAA record.'], 'notes' => [], 'records' => [$record], 'checked_at' => now()->subMinutes(5)->toIso8601String()],
            'www.notes.example.net' => ['ready' => true, 'problems' => [], 'notes' => [], 'checked_at' => now()->subHour()->toIso8601String()],
            'old.example.net' => ['ready' => true, 'problems' => [], 'notes' => [], 'checked_at' => now()->subDay()->toIso8601String()],
        ],
    ]);
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.applications.show', [$application->server, $application]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('application.domain_reach', [
                ['domain' => 'notes.example.net', 'ready' => false, 'problems' => ['notes.example.net needs an AAAA record.'], 'notes' => [], 'records' => [$record], 'checked' => 'today 11:55'],
                ['domain' => 'www.notes.example.net', 'ready' => true, 'problems' => [], 'notes' => [], 'records' => [], 'checked' => 'today 11:00'],
            ])
            ->where('application.domain_check_href', route('servers.applications.domains.check', [$application->server, $application])));
});

test("Add an app shows the server's addresses to point a domain at, from its last reading", function () {
    $application = appReachApp();
    $application->server->forceFill(['public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'checked_at' => '2026-11-13T12:00:00+00:00']])->save();
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.applications.create', $application->server))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->where('server.dns_targets', [['type' => 'A', 'value' => '203.0.113.7', 'closed' => false]]));
});

test("Add an app says how to bring IPv4 visitors in when the server's IPv4 doesn't answer, and stays quiet once a way in is on", function () {
    $application = appReachApp();
    $server = $application->server;
    $server->forceFill(['public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => false, 'ipv6' => ['2001:db8::7'], 'checked_at' => '2026-11-13T12:00:00+00:00']])->save();
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.applications.create', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('server.network', [
            'text' => "Visitors can't reach this server's IPv4 address from the internet, so people without IPv6 can't open the apps here.",
            'action' => 'Bring IPv4 visitors in',
            'href' => route('servers.network', $server),
        ]));

    ServerTunnel::query()->create(['server_id' => $server->id, 'state' => ServerTunnel::OPEN]);

    $this->actingAs($owner)->get(route('servers.applications.create', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('server.network', null));

    $server->tunnel()->delete();
    $server->forceFill(['public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'checked_at' => '2026-11-13T12:00:00+00:00']])->save();

    $this->actingAs($owner)->get(route('servers.applications.create', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('server.network', null));
});

test("the Add a domain dialog shows the server's addresses from its last reading, and nothing before one", function (?array $addresses, array $targets) {
    $application = appReachApp();
    $application->server->forceFill(['public_addresses' => $addresses])->save();
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.applications.show', [$application->server, $application]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->where('application.dns_targets', $targets));
})->with([
    'IPv4 open, with IPv6' => [['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [appReachIpv6()], 'checked_at' => '2026-11-13T12:00:00+00:00'], [['type' => 'A', 'value' => '203.0.113.7', 'closed' => false], ['type' => 'AAAA', 'value' => appReachIpv6(), 'closed' => false]]],
    'IPv4 closed, with IPv6' => [['ipv4' => '203.0.113.7', 'ipv4_open' => false, 'ipv6' => [appReachIpv6()], 'checked_at' => '2026-11-13T12:00:00+00:00'], [['type' => 'AAAA', 'value' => appReachIpv6(), 'closed' => false], ['type' => 'A', 'value' => '203.0.113.7', 'closed' => true]]],
    'no reading yet' => [null, []],
]);

test('a check that finds a domain ready also checks its certificate, and one that finds none ready does not', function (array $records, bool $queued) {
    Queue::fake();
    $application = appReachApp();
    appReachDns($records);
    appReachSsh(appReachServerOutput(ipv4Open: false), json_encode(['address' => appReachIpv6(), 'http' => ['reachable' => true, 'status' => 308], 'https' => ['reachable' => true, 'status' => 200]]) . "\n200");

    app()->call([new CheckDomainReach($application), 'handle']);

    expect($application->fresh()->domain_reach['notes.example.net']['ready'])->toBe($queued);
    $queued
        ? Queue::assertPushed(CheckCertificates::class, fn(CheckCertificates $job): bool => $job->server->is($application->server))
        : Queue::assertNotPushed(CheckCertificates::class);
})->with([
    'ready' => [[appReachIpv6()], true],
    'not pointing anywhere' => [[], false],
]);

function appReachTwin(Application $apex, array $attributes, ?Server $server = null): Application
{
    return Application::factory()->for($apex->team)->for($server ?? $apex->server)->create(['additional_domains' => [], 'current_release' => '20261117-120000', ...$attributes]);
}

test("a www name that doesn't point here yet reads as a note, with the record that would make it work", function () {
    $application = appReachApp(['domain' => 'example.com']);
    appReachDns([]);
    appReachSsh(appReachServerOutput(ipv4Open: true));

    $reports = app(AppDomainReach::class)->check($application);

    expect(array_keys($reports))->toBe(['example.com', 'www.example.com'])
        ->and($reports['example.com']->problems)->toBe(["example.com doesn't point anywhere yet. Add an A record pointing at 203.0.113.7, then check again."])
        ->and($reports['www.example.com']->ready)->toBeFalse()
        ->and($reports['www.example.com']->problems)->toBe([])
        ->and($reports['www.example.com']->notes)->toBe([
            'www.example.com sends visitors to example.com once it points at this server.',
            "www.example.com doesn't point anywhere yet. Add an A record pointing at 203.0.113.7, then check again.",
        ])
        ->and(array_column($reports['www.example.com']->records, 'name'))->toBe(['www.example.com']);
});

test('a www name that already points here reads like any other domain', function () {
    $application = appReachApp(['domain' => 'example.com']);
    appReachDns([appReachIpv6()]);
    appReachSsh(appReachServerOutput(ipv4Open: false), json_encode(['address' => appReachIpv6(), 'http' => ['reachable' => true, 'status' => 308], 'https' => ['reachable' => true, 'status' => 200]]) . "\n200");

    $report = app(AppDomainReach::class)->check($application)['www.example.com'];

    expect($report->ready)->toBeTrue()
        ->and($report->problems)->toBe([])
        ->and($report->notes)->not->toContain('www.example.com sends visitors to example.com once it points at this server.');
});

test('the app page lists the www name Coresmith adds, where it sends visitors, and its reading', function () {
    $note = 'www.example.com sends visitors to example.com once it points at this server.';
    $application = appReachApp(['domain' => 'example.com', 'domain_reach' => ['www.example.com' => ['ready' => false, 'problems' => [], 'notes' => [$note], 'records' => [], 'checked_at' => now()->toIso8601String()]]]);
    $owner = appReachMember($application, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.applications.show', [$application->server, $application]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('application.redirects', [['domain' => 'www.example.com', 'to' => 'example.com']])
            ->where('application.domain_reach.1.domain', 'www.example.com')
            ->where('application.domain_reach.1.notes', [$note]));
});

test("taking another app's www name on the same server reroutes that app first, so Caddy never sees the name twice", function () {
    Bus::fake();
    $apex = appReachApp(['domain' => 'example.com', 'current_release' => '20261117-120000']);
    $taker = appReachTwin($apex, ['domain' => 'shop.example.org']);

    $this->actingAs(appReachMember($taker, TeamRole::Owner))->put(route('servers.applications.update', [$taker->server, $taker]), ['additional_domains' => ['www.example.com']])
        ->assertSessionHasNoErrors();

    Bus::assertChained([
        fn(SyncApplicationRoute $job): bool => $job->application->is($apex),
        fn(SyncApplicationRoute $job): bool => $job->application->is($taker),
        SecureAppDomains::class,
    ]);
});

test("letting go of another app's www name on the same server reroutes that app after this one", function () {
    Bus::fake();
    $apex = appReachApp(['domain' => 'example.com', 'current_release' => '20261117-120000']);
    $holder = appReachTwin($apex, ['domain' => 'shop.example.org', 'additional_domains' => ['www.example.com']]);

    $this->actingAs(appReachMember($holder, TeamRole::Owner))->put(route('servers.applications.update', [$holder->server, $holder]), ['additional_domains' => []])
        ->assertSessionHasNoErrors();

    Bus::assertChained([
        fn(SyncApplicationRoute $job): bool => $job->application->is($holder),
        fn(SyncApplicationRoute $job): bool => $job->application->is($apex),
    ]);
});

test("a team app on another server whose www name is taken is rerouted on its own, so its server can't hold this change up", function () {
    Bus::fake();
    $apex = appReachApp(['domain' => 'example.com', 'current_release' => '20261117-120000']);
    $taker = appReachTwin($apex, ['domain' => 'shop.example.org'], Server::factory()->for($apex->team)->create(['host_key_fingerprint' => null]));

    $this->actingAs(appReachMember($taker, TeamRole::Owner))->put(route('servers.applications.update', [$taker->server, $taker]), ['additional_domains' => ['www.example.com']])
        ->assertSessionHasNoErrors();

    Bus::assertChained([fn(SyncApplicationRoute $job): bool => $job->application->is($taker), SecureAppDomains::class]);
    Bus::assertDispatched(SyncApplicationRoute::class, fn(SyncApplicationRoute $job): bool => $job->application->is($apex) && $job->chained === []);
});

test('removing an app gives its www name back to the app that owns the other half, once its route is gone', function () {
    Bus::fake();
    $apex = appReachApp(['domain' => 'example.com', 'current_release' => '20261117-120000']);
    $holder = appReachTwin($apex, ['domain' => 'www.example.com']);

    $this->actingAs(appReachMember($holder, TeamRole::Owner))->delete(route('servers.applications.destroy', [$holder->server, $holder]))
        ->assertRedirect();

    Bus::assertChained([DetachApplication::class, fn(SyncApplicationRoute $job): bool => $job->application->is($apex)]);
});
