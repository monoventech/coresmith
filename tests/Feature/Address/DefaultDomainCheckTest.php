<?php

declare(strict_types=1);

use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Models\Team;
use App\Services\Address\CloudflareConnection;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomainReading;
use App\Services\Network\AddressResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const DEFAULT_DOMAIN_CHECK_API = 'https://api.cloudflare.test/client/v4';

beforeEach(function () {
    Queue::fake();
    config(['coresmith.address.cloudflare_api' => DEFAULT_DOMAIN_CHECK_API]);
});

function defaultDomainCheckWildcard(array $answers): void
{
    app()->instance(AddressResolver::class, new class($answers) implements AddressResolver
    {
        public function __construct(private readonly array $answers) {}

        public function addresses(string $host): array
        {
            return str_starts_with($host, 'coresmith-check-') ? $this->answers : [];
        }
    });
}

function defaultDomainCheckZone(string $zone): void
{
    CloudflareConnection::connect('cf-token');
    Http::fake(fn(Request $request) => str_contains($request->url(), '/zones?') && str_contains($request->url(), 'name=' . $zone)
        ? Http::response(['success' => true, 'errors' => [], 'result' => [['id' => 'zone-1', 'name' => $zone, 'account' => ['id' => 'acc']]]])
        : Http::response(['success' => true, 'errors' => [], 'result' => []]));
}

function defaultDomainCheckServer(string $name = 'beelink', ?Team $team = null, array $addresses = []): Server
{
    return Server::factory()->for($team ?? Team::factory()->create())->create([
        'name' => $name,
        'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => ['2001:db8::7'], 'private' => [], 'checked_at' => now()->toIso8601String(), ...$addresses],
    ]);
}

function defaultDomainCheck(Server $server, string $domain = 'apps.example.com', iterable $peers = []): DefaultDomainReading
{
    return app(DefaultDomainCheck::class)->server($server, $domain, $peers);
}

test("with Coresmith's Cloudflare token on the zone, Coresmith adds each app's records itself", function () {
    defaultDomainCheckZone('example.com');

    $reading = defaultDomainCheck(defaultDomainCheckServer());

    expect($reading->usable)->toBeTrue()
        ->and($reading->via)->toBe(DefaultDomainReading::RECORDS)
        ->and($reading->lines)->toBe(["Coresmith adds each app's records in Cloudflare and points them at this server."]);
});

test('through a tunnel, the zone itself works, since free certificates cover one level under it', function () {
    defaultDomainCheckZone('example.com');
    $server = defaultDomainCheckServer();
    ServerTunnel::query()->create(['server_id' => $server->id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'f00d']);

    $reading = defaultDomainCheck($server, 'example.com');

    expect($reading->usable)->toBeTrue()
        ->and($reading->via)->toBe(DefaultDomainReading::TUNNEL);
});

test('through a tunnel, a domain below the zone is refused, since its names would get a certificate error at Cloudflare', function () {
    defaultDomainCheckZone('example.com');
    $server = defaultDomainCheckServer();
    ServerTunnel::query()->create(['server_id' => $server->id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'f00d']);

    $reading = defaultDomainCheck($server);

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toContain('only covers names one level under example.com')
        ->and($reading->lines[0])->toEndWith('Names under apps.example.com would show visitors a certificate error. Use example.com as the default domain.');
});

test('through a door, Coresmith points each app at the door', function () {
    defaultDomainCheckZone('example.com');
    $home = defaultDomainCheckServer();
    $door = defaultDomainCheckServer('door-1', $home->team, ['ipv4' => '198.51.100.4']);
    ServerFrontDoor::query()->create(['server_id' => $home->id, 'door_server_id' => $door->id, 'state' => ServerFrontDoor::OPEN, 'subnet' => '10.205.0.0/24', 'door_address' => '10.205.0.1', 'home_address' => '10.205.0.2']);

    $reading = defaultDomainCheck($home);

    expect($reading->usable)->toBeTrue()
        ->and($reading->via)->toBe(DefaultDomainReading::DOOR)
        ->and($reading->lines[0])->toContain('door-1 passes visitors on to this server');
});

test('a server no visitor can reach cannot use the domain, token or not', function () {
    defaultDomainCheckZone('example.com');

    $reading = defaultDomainCheck(defaultDomainCheckServer(addresses: ['ipv4_open' => false, 'ipv6' => []]));

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toContain("Visitors can't reach beelink");
});

test('a tunnel server needs the token to see the zone, since only Cloudflare can route the names', function () {
    $server = defaultDomainCheckServer();
    ServerTunnel::query()->create(['server_id' => $server->id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'f00d']);

    $reading = defaultDomainCheck($server);

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toContain("Cloudflare token can't see the zone apps.example.com is in");
});

test('without a token, a wildcard pointing at the server is enough', function () {
    defaultDomainCheckWildcard(['203.0.113.7']);

    $reading = defaultDomainCheck(defaultDomainCheckServer());

    expect($reading->usable)->toBeTrue()
        ->and($reading->via)->toBe(DefaultDomainReading::WILDCARD)
        ->and($reading->lines)->toBe(['*.apps.example.com points here.']);
});

test('a wildcard that matches over IPv6 counts, however the address is written', function () {
    defaultDomainCheckWildcard(['2001:0db8:0000:0000:0000:0000:0000:0007']);

    expect(defaultDomainCheck(defaultDomainCheckServer())->usable)->toBeTrue();
});

test('without a wildcard, the check shows the records to add for this server', function () {
    defaultDomainCheckWildcard([]);

    $reading = defaultDomainCheck(defaultDomainCheckServer());

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toBe("Nothing answers for *.apps.example.com yet. Add these records where you manage apps.example.com's DNS, then check again.")
        ->and($reading->records)->toBe([
            ['type' => 'A', 'name' => '*.apps.example.com', 'value' => '203.0.113.7', 'note' => null],
            ['type' => 'AAAA', 'name' => '*.apps.example.com', 'value' => '2001:db8::7', 'note' => null],
        ]);
});

test("a server whose IPv4 doesn't answer is only offered its IPv6 record", function () {
    defaultDomainCheckWildcard([]);

    $reading = defaultDomainCheck(defaultDomainCheckServer(addresses: ['ipv4_open' => false]));

    expect(array_column($reading->records, 'type'))->toBe(['AAAA'])
        ->and($reading->lines[0])->toContain('Add this record');
});

test("a wildcard behind Cloudflare's proxy is usable, with a note that Coresmith can't see where it goes", function () {
    defaultDomainCheckWildcard(['104.16.1.1']);

    $reading = defaultDomainCheck(defaultDomainCheckServer());

    expect($reading->usable)->toBeTrue()
        ->and($reading->via)->toBe(DefaultDomainReading::PROXY)
        ->and($reading->lines[0])->toContain("goes through Cloudflare's proxy");
});

test('a wildcard pointing at another of the team\'s servers says which one', function () {
    defaultDomainCheckWildcard(['198.51.100.4']);
    $server = defaultDomainCheckServer();
    $other = defaultDomainCheckServer('hetzner-1', $server->team, ['ipv4' => '198.51.100.4', 'ipv6' => []]);

    $reading = defaultDomainCheck($server, peers: [$server, $other]);

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toBe("*.apps.example.com points at hetzner-1, so apps on beelink can't use it. Give them a domain of their own, or connect Cloudflare in Settings so Coresmith adds each app's record.");
});

test('a wildcard pointing anywhere else names the address and the records that would fix it', function () {
    defaultDomainCheckWildcard(['192.0.2.50']);

    $reading = defaultDomainCheck(defaultDomainCheckServer());

    expect($reading->usable)->toBeFalse()
        ->and($reading->lines[0])->toBe("*.apps.example.com points at 192.0.2.50, which isn't beelink. Point it here with these records.")
        ->and($reading->records)->toHaveCount(2);
});
