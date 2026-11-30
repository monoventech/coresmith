<?php

declare(strict_types=1);

use App\Jobs\PointDefaultAddress;
use App\Jobs\ReleaseDefaultAddress;
use App\Jobs\SecureAppDomains;
use App\Models\Application;
use App\Models\Server;
use App\Models\ServerTunnel;
use App\Models\Team;
use App\Services\Address\CloudflareConnection;
use App\Services\Address\CloudflareDns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;

const DEFAULT_ADDRESS_RECORDS_API = 'https://api.cloudflare.test/client/v4';

beforeEach(function () {
    config(['coresmith.address.cloudflare_api' => DEFAULT_ADDRESS_RECORDS_API]);
    CloudflareConnection::connect('cf-token');
});

function defaultAddressRecordsFake(array $records = []): void
{
    Http::fake(function (Request $request) use ($records) {
        return match (true) {
            str_contains($request->url(), '/zones?') => Http::response(['success' => true, 'errors' => [], 'result' => str_contains($request->url(), 'name=example.com') ? [['id' => 'zone-1', 'name' => 'example.com', 'account' => ['id' => 'acc']]] : []]),
            $request->method() === 'GET' && str_contains($request->url(), '/dns_records?') => Http::response(['success' => true, 'errors' => [], 'result' => defaultAddressRecordsMatching($records, $request)]),
            default => Http::response(['success' => true, 'errors' => [], 'result' => ['id' => 'new']]),
        };
    });
}

function defaultAddressRecordsMatching(array $records, Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return array_values(array_filter($records, fn(array $record): bool => $record['name'] === ($query['name'] ?? null) && (!isset($query['type']) || $record['type'] === $query['type'])));
}

function defaultAddressRecordsApp(array $addresses = [], array $attributes = []): Application
{
    $team = Team::factory()->create(['app_domain' => 'apps.example.com']);
    $server = Server::factory()->for($team)->create([
        'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => ['2001:db8::7'], 'private' => [], 'checked_at' => now()->toIso8601String(), ...$addresses],
    ]);

    return Application::factory()->for($team)->for($server)->create(['name' => 'Blog', 'domain' => 'blog.apps.example.com', 'default_domain' => 'blog.apps.example.com', ...$attributes]);
}

function defaultAddressRecordsSent(string $method): array
{
    return Http::recorded(fn(Request $request): bool => $request->method() === $method)
        ->map(fn(array $pair): array => $method === 'DELETE' ? ['id' => basename($pair[0]->url())] : ['type' => $pair[0]->data()['type'] ?? null, 'content' => $pair[0]->data()['content'] ?? null, 'proxied' => $pair[0]->data()['proxied'] ?? null, 'comment' => $pair[0]->data()['comment'] ?? null])
        ->values()
        ->all();
}

test("a default address on a server with public addresses gets an A and an AAAA record in Coresmith's name", function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake();

    PointDefaultAddress::dispatchSync(defaultAddressRecordsApp());

    expect(defaultAddressRecordsSent('POST'))->toBe([
        ['type' => 'A', 'content' => '203.0.113.7', 'proxied' => false, 'comment' => app(CloudflareDns::class)->comment()],
        ['type' => 'AAAA', 'content' => '2001:db8::7', 'proxied' => false, 'comment' => app(CloudflareDns::class)->comment()],
    ]);
});

test("a server whose IPv4 doesn't answer gets only its AAAA record, and an old A record of Coresmith's goes", function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake([['id' => 'old-a', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '203.0.113.7', 'comment' => CloudflareDns::COMMENT]]);

    PointDefaultAddress::dispatchSync(defaultAddressRecordsApp(['ipv4_open' => false]));

    expect(defaultAddressRecordsSent('POST'))->toBe([['type' => 'AAAA', 'content' => '2001:db8::7', 'proxied' => false, 'comment' => app(CloudflareDns::class)->comment()]])
        ->and(defaultAddressRecordsSent('DELETE'))->toBe([['id' => 'old-a']]);
});

test('a server with a tunnel leaves the records to the tunnel', function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake();
    $application = defaultAddressRecordsApp();
    ServerTunnel::query()->create(['server_id' => $application->server_id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'f00d']);

    PointDefaultAddress::dispatchSync($application);

    Http::assertNothingSent();
});

test('an address no longer under the default domain is not pointed', function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake();

    PointDefaultAddress::dispatchSync(defaultAddressRecordsApp(attributes: ['domain' => 'blog.old.example.com', 'default_domain' => 'blog.old.example.com']));

    Http::assertNothingSent();
});

test('a live app is secured once its records are in', function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake();
    $application = defaultAddressRecordsApp(attributes: ['current_release' => '20261129-100000']);

    PointDefaultAddress::dispatchSync($application);

    Queue::assertPushed(SecureAppDomains::class, fn(SecureAppDomains $job): bool => $job->application->is($application));
});

test('letting an address go removes only the records Coresmith made for it', function () {
    defaultAddressRecordsFake([
        ['id' => 'mine-a', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '203.0.113.7', 'comment' => CloudflareDns::COMMENT],
        ['id' => 'mine-cname', 'type' => 'CNAME', 'name' => 'blog.apps.example.com', 'content' => 'f00d.cfargotunnel.com', 'comment' => CloudflareDns::COMMENT],
        ['id' => 'theirs-txt', 'type' => 'TXT', 'name' => 'blog.apps.example.com', 'content' => 'v=spf1 -all', 'comment' => null],
        ['id' => 'theirs-a', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '192.0.2.50', 'comment' => 'mine'],
    ]);

    ReleaseDefaultAddress::dispatchSync('blog.apps.example.com');

    expect(defaultAddressRecordsSent('DELETE'))->toBe([['id' => 'mine-a'], ['id' => 'mine-cname']]);
});

test('an address an app holds again is not let go', function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake([['id' => 'mine-a', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '203.0.113.7', 'comment' => CloudflareDns::COMMENT]]);
    defaultAddressRecordsApp();

    ReleaseDefaultAddress::dispatchSync('blog.apps.example.com');

    expect(defaultAddressRecordsSent('DELETE'))->toBe([]);
});

test("deleting an app lets its address's records go but keeps its name held", function () {
    Queue::fake([ReleaseDefaultAddress::class]);
    $application = defaultAddressRecordsApp();

    $application->delete();

    Queue::assertPushed(ReleaseDefaultAddress::class, fn(ReleaseDefaultAddress $job): bool => $job->host === 'blog.apps.example.com');
    expect(Application::withTrashed()->find($application->getKey())->default_domain)->toBe('blog.apps.example.com');
});

test('a record another Coresmith wrote for the address takes it off the app, and the record stays as it is', function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake([['id' => 'theirs', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '198.51.100.9', 'comment' => 'Managed by Coresmith at dev.coresmith.test (0123456789ab)']]);
    $application = defaultAddressRecordsApp();

    PointDefaultAddress::dispatchSync($application);

    expect(defaultAddressRecordsSent('POST'))->toBe([])
        ->and(defaultAddressRecordsSent('PATCH'))->toBe([])
        ->and(defaultAddressRecordsSent('DELETE'))->toBe([])
        ->and($application->fresh()->default_domain)->toBeNull()
        ->and($application->fresh()->allDomains())->toBe([])
        ->and(Activity::query()->where('description', 'default_domain_taken')->sole()->properties['domain'])->toBe('blog.apps.example.com');
});

test("an older Coresmith record for the address takes this Coresmith's mark the next time it's pointed", function () {
    Queue::fake([SecureAppDomains::class]);
    defaultAddressRecordsFake([['id' => 'old-a', 'type' => 'A', 'name' => 'blog.apps.example.com', 'content' => '203.0.113.7', 'proxied' => false, 'comment' => CloudflareDns::COMMENT]]);

    PointDefaultAddress::dispatchSync(defaultAddressRecordsApp(['ipv6' => []]));

    expect(defaultAddressRecordsSent('PATCH'))->toBe([['type' => 'A', 'content' => '203.0.113.7', 'proxied' => false, 'comment' => app(CloudflareDns::class)->comment()]])
        ->and(defaultAddressRecordsSent('POST'))->toBe([]);
});
