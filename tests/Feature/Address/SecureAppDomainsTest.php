<?php

declare(strict_types=1);

use App\Events\DeploymentSucceeded;
use App\Events\FleetChanged;
use App\Jobs\SecureAppDomains;
use App\Listeners\CheckNewDomainsAfterDeploy;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerTunnel;
use App\Services\Address\WaitingDomains;
use App\Services\Network\AddressResolver;
use App\Services\Server\CertificateCheck;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00'));
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function secureDomainsApp(array $attributes = []): Application
{
    $server = Server::factory()->active()->create(['name' => 'beelink', 'host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
    ServerTunnel::query()->create(['server_id' => $server->id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'f00d', 'hosts' => ['a.example.com']]);

    return Application::factory()->for($server->team)->for($server)->create(['domain' => 'a.example.com', 'additional_domains' => ['b.example.com'], 'current_release' => '20261129-110000', ...$attributes]);
}

function secureDomainsNotAfter(int $days): string
{
    $moment = CarbonImmutable::now()->addDays($days)->utc();

    return 'notAfter=' . $moment->format('M') . ' ' . str_pad($moment->format('j'), 2, ' ', STR_PAD_LEFT) . ' ' . $moment->format('H:i:s Y') . ' GMT';
}

function secureDomainsRun(Application $application, FakeSSHTransport $transport): void
{
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport->respondTo("echo '== inet6'", "== inet6\n== addresses\n== private\n== direct\n"));

    app()->call([new SecureAppDomains($application), 'handle']);
}

test('a domain that points here without a certificate gets Caddy to ask at once, and is read until it arrives', function () {
    $application = secureDomainsApp();
    $transport = (new FakeSSHTransport)->respondToSequence('@@cert', [
        ["@@cert a.example.com none\n"],
        ["@@cert a.example.com none\n"],
        ['@@cert a.example.com ' . secureDomainsNotAfter(90) . "\n"],
    ]);

    secureDomainsRun($application, $transport);

    $loads = array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '/load'));
    $probes = array_values(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '@@cert')));

    expect($loads)->toHaveCount(1)
        ->and($probes)->toHaveCount(3)
        ->and($probes[0])->not->toContain('b.example.com')
        ->and(app(CertificateCheck::class)->forApplication($application->fresh())['domains']['a.example.com']['state'])->toBe('valid')
        ->and($application->fresh()->domain_reach['b.example.com']['ready'])->toBeNull();
});

test('a domain that already has its certificate is only read once', function () {
    $application = secureDomainsApp();
    $transport = (new FakeSSHTransport)->respondTo('@@cert', '@@cert a.example.com ' . secureDomainsNotAfter(60) . "\n");

    secureDomainsRun($application, $transport);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '/load')))->toBe([])
        ->and(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '@@cert')))->toHaveCount(1);
});

test('the app page hears about a certificate found at once, not only one it waited for', function () {
    Event::fake([FleetChanged::class]);
    $application = secureDomainsApp();
    $transport = (new FakeSSHTransport)->respondTo('@@cert', '@@cert a.example.com ' . secureDomainsNotAfter(60) . "\n");

    secureDomainsRun($application, $transport);

    Event::assertDispatchedTimes(FleetChanged::class, 2);
});

test('a certificate that never comes is read for two minutes, then left to the next look', function () {
    $application = secureDomainsApp();
    $transport = (new FakeSSHTransport)->respondTo('@@cert', "@@cert a.example.com none\n");

    secureDomainsRun($application, $transport);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '@@cert')))->toHaveCount(1 + SecureAppDomains::WAIT_SECONDS / SecureAppDomains::POLL_SECONDS);
});

test('an app that has never gone live is left alone', function () {
    $application = secureDomainsApp(['current_release' => null]);
    $transport = new FakeSSHTransport;

    secureDomainsRun($application, $transport);

    expect($transport->commands())->toBe([]);
});

test('a deploy that finishes with a domain still unconfirmed or without a certificate secures the app', function () {
    $application = secureDomainsApp();
    $deployment = Deployment::factory()->for($application)->create();

    app(CheckNewDomainsAfterDeploy::class)->handle(new DeploymentSucceeded($deployment));

    Queue::assertPushed(SecureAppDomains::class, fn(SecureAppDomains $job): bool => $job->application->is($application));
});

test('a deploy whose domains are all reachable with certificates secures nothing more', function () {
    $application = secureDomainsApp(['additional_domains' => [], 'domain_reach' => ['a.example.com' => ['ready' => true, 'checked_at' => now()->toIso8601String()]]]);
    Cache::put(CertificateCheck::cacheKey($application), ['domains' => ['a.example.com' => ['expires_at' => now()->addDays(60)->toIso8601String(), 'checked_at' => now()->toIso8601String()]]], now()->addDay());
    $deployment = Deployment::factory()->for($application)->create();

    app(CheckNewDomainsAfterDeploy::class)->handle(new DeploymentSucceeded($deployment));

    Queue::assertNotPushed(SecureAppDomains::class);
});

function secureDomainsWaiting(array $answers): void
{
    app()->instance(AddressResolver::class, new class($answers) implements AddressResolver
    {
        public function __construct(private readonly array $answers) {}

        public function addresses(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
}

test('every few minutes, a domain that now points at its server gets its app secured, once in half an hour', function () {
    $server = Server::factory()->active()->create(['host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
    $application = Application::factory()->for($server->team)->for($server)->create([
        'domain' => 'shop.example.com',
        'current_release' => '20261129-110000',
        'domain_reach' => ['shop.example.com' => ['ready' => false, 'checked_at' => now()->subHour()->toIso8601String()]],
    ]);
    secureDomainsWaiting(['shop.example.com' => ['203.0.113.7']]);

    expect(app(WaitingDomains::class)->sweep())->toBe(1)
        ->and(app(WaitingDomains::class)->sweep())->toBe(0);
    Queue::assertPushed(SecureAppDomains::class, fn(SecureAppDomains $job): bool => $job->application->is($application));
});

test('a domain that still points elsewhere, or was last checked over a week ago, is not looked at', function (array $reach, array $answers) {
    $server = Server::factory()->active()->create(['host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
    Application::factory()->for($server->team)->for($server)->create(['domain' => 'shop.example.com', 'current_release' => '20261129-110000', 'domain_reach' => ['shop.example.com' => $reach]]);
    secureDomainsWaiting(['shop.example.com' => $answers]);

    expect(app(WaitingDomains::class)->sweep())->toBe(0);
})->with([
    'points elsewhere' => [['ready' => false, 'checked_at' => '2026-11-29T11:00:00+00:00'], ['192.0.2.50']],
    'nothing yet' => [['ready' => false, 'checked_at' => '2026-11-29T11:00:00+00:00'], []],
    'checked eight days ago' => [['ready' => false, 'checked_at' => '2026-11-21T11:00:00+00:00'], ['203.0.113.7']],
    'already reachable' => [['ready' => true, 'checked_at' => '2026-11-29T11:00:00+00:00'], ['203.0.113.7']],
]);

test('a domain behind Cloudflare counts as pointed, so the full check can decide', function () {
    $server = Server::factory()->active()->create(['host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()]]);
    Application::factory()->for($server->team)->for($server)->create(['domain' => 'shop.example.com', 'current_release' => '20261129-110000', 'domain_reach' => ['shop.example.com' => ['ready' => false, 'checked_at' => now()->toIso8601String()]]]);
    secureDomainsWaiting(['shop.example.com' => ['104.16.1.1', '104.16.2.1']]);

    expect(app(WaitingDomains::class)->sweep())->toBe(1);
});
