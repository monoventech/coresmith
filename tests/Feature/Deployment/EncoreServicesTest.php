<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Jobs\RefreshEncoreCallers;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\EncoreServices;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Runtime\RepositoryFacts;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function encoreServicesApp(Server $server, string $slug, ?string $service, array $calls = [], array $attributes = []): Application
{
    $encore = ['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => [], 'service' => $service, 'calls' => $calls];
    $tooling = ['mains' => ['.' => $slug], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => $encore];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $slug, 'name' => $slug, 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => $slug, 'domain' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

test('a service finds the app on its team that is the service it calls, from the same repository however its address is written', function () {
    $server = Server::factory()->create();
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing']);
    $billing = encoreServicesApp($server, 'billing', 'billing', [], ['repository_url' => 'git@github.com:acme/shop.git']);
    encoreServicesApp($server, 'stranger', 'billing', [], ['repository_url' => 'https://github.com/acme/elsewhere']);
    encoreServicesApp(Server::factory()->create(), 'theirs', 'billing');

    expect(app(EncoreServices::class)->target($orders, 'billing')?->is($billing))->toBeTrue()
        ->and(app(EncoreServices::class)->target($orders, 'users'))->toBeNull()
        ->and(app(EncoreServices::class)->target($orders, 'orders')?->is($orders))->toBeTrue();
});

test("a service Coresmith hasn't read yet is found by its folder, the name Encore gives a service by default", function () {
    $server = Server::factory()->create();
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing']);
    $billing = encoreServicesApp($server, 'billing-svc', null, [], ['directory' => 'services/billing', 'stack' => null]);

    expect(app(EncoreServices::class)->target($orders, 'billing')?->is($billing))->toBeTrue();
});

test('a service on the same server is called on loopback, and one on another server at its domain', function () {
    $server = Server::factory()->create();
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing', 'users', 'quiet']);
    $billing = encoreServicesApp($server, 'billing', 'billing', [], ['base_port' => 4420]);
    $far = Server::factory()->for($server->team)->create();
    $users = encoreServicesApp($far, 'users', 'users', [], ['domain' => '*.users.example.com', 'additional_domains' => ['users.example.com']]);
    $quiet = encoreServicesApp($far, 'quiet', 'quiet');

    expect(app(EncoreServices::class)->url($orders, $billing))->toBe('http://127.0.0.1:4420')
        ->and(app(EncoreServices::class)->url($orders, $users))->toBe('https://users.example.com')
        ->and(app(EncoreServices::class)->url($orders, $quiet))->toBeNull();
});

test("a calling service's config names the service it runs and where each service it calls answers", function () {
    $server = Server::factory()->create();
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing', 'users']);
    encoreServicesApp($server, 'billing', 'billing', [], ['base_port' => 4420]);
    encoreServicesApp(Server::factory()->for($server->team)->create(), 'users', 'users', [], ['domain' => 'users.example.com']);

    expect(app(EncoreInfraConfig::class)->for($orders))->toBe([
        'metadata' => ['app_id' => 'orders', 'env_name' => 'production', 'env_type' => 'production'],
        'hosted_services' => ['orders'],
        'service_discovery' => [
            'billing' => ['base_url' => 'http://127.0.0.1:4420'],
            'users' => ['base_url' => 'https://users.example.com'],
        ],
    ]);
});

test('a calling service is turned down before the build when Coresmith cannot reach a service it calls', function (Closure $make, string $reason, string $fix) {
    $orders = $make();

    expect(collect(ApplicationType::Go->language()->checks($orders, 'encore', encoreServicesFacts(), 'x86_64'))->map->toArray()->all())->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'no app is the service' => [
        fn() => encoreServicesApp(Server::factory()->create(), 'orders', 'orders', ['billing']),
        'This service calls billing, and no app on this team is the billing service from this repository.',
        'Add billing as an app from this repository, with Folder set to its folder, then deploy again.',
    ],
    'the service is on another server with no domain' => [
        function (): Application {
            $server = Server::factory()->create();
            encoreServicesApp(Server::factory()->for($server->team)->create(), 'billing', 'billing');

            return encoreServicesApp($server, 'orders', 'orders', ['billing']);
        },
        'This service calls billing, which runs on another server and has no domain, so this service can\'t reach it.',
        'Give billing a domain, or move it to the same server as this service.',
    ],
]);

function encoreServicesFacts(): RepositoryFacts
{
    return new RepositoryFacts(
        ['go.mod' => "module orders\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => "{\"name\": \"orders\", \"lang\": \"go\"}\n"],
        markers: ['go.sum'],
        complete: true,
        goLines: ['main.go' => [[1, 'package main'], [6, 'encore "sdk.encore.dev/v2"'], [7, '"sdk.encore.dev/v2/clients"'], [10, 'var billing = clients.NewServiceClient("billing")'], [13, 'encore.Run(http.NewServeMux())']]],
    );
}

test('the services that call a service are the live ones on its team, from its repository', function () {
    $server = Server::factory()->create();
    $billing = encoreServicesApp($server, 'billing', 'billing');
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing'], ['current_release' => '20261227-120000']);
    encoreServicesApp($server, 'stopped', 'stopped', ['billing'], ['current_release' => '20261227-120000', 'power_state' => PowerState::Stopped]);
    encoreServicesApp($server, 'never-deployed', 'fresh', ['billing'], ['current_release' => null]);
    encoreServicesApp($server, 'stranger', 'stranger', ['billing'], ['current_release' => '20261227-120000', 'repository_url' => 'https://github.com/acme/elsewhere']);
    encoreServicesApp($server, 'quiet', 'quiet', ['users'], ['current_release' => '20261227-120000']);

    expect(app(EncoreServices::class)->callers($billing)->map->slug->all())->toBe(['orders']);
});

test("a caller's config is rewritten only when what it would hold has changed", function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $orders = encoreServicesApp($server, 'orders', 'orders', ['billing']);
    encoreServicesApp($server, 'billing', 'billing', [], ['base_port' => 4420]);
    $current = json_encode(app(EncoreInfraConfig::class)->for($orders), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $same = (new FakeSSHTransport)->respondTo("cat '/etc/coresmith/env/orders.encore.json'", $current);
    $stale = (new FakeSSHTransport)->respondTo("cat '/etc/coresmith/env/orders.encore.json'", "{}\n");

    expect(app(EnvironmentFile::class)->refreshEncore((new SSHConnection($server, $same))->connect(), $orders))->toBeFalse()
        ->and($same->uploads())->toBe([])
        ->and(app(EnvironmentFile::class)->refreshEncore((new SSHConnection($server, $stale))->connect(), $orders))->toBeTrue()
        ->and($stale->uploads()['/etc/coresmith/env/orders.encore.json'] ?? null)->toBe($current);
});

test('a service that moves or changes its domain has its callers point at its new address, restarting only the ones that changed', function () {
    Queue::fake();
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $billing = encoreServicesApp($server, 'billing', 'billing', [], ['base_port' => 4420]);
    encoreServicesApp($server, 'orders', 'orders', ['billing'], ['current_release' => '20261227-120000', 'processes' => [['name' => 'web']]]);
    $transport = (new FakeSSHTransport)->respondTo("cat '/etc/coresmith/env/orders.encore.json'", "{}\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new RefreshEncoreCallers($billing), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect(json_decode($transport->uploads()['/etc/coresmith/env/orders.encore.json'] ?? 'null', true)['service_discovery'] ?? null)->toBe(['billing' => ['base_url' => 'http://127.0.0.1:4420']])
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_starts_with($command, 'systemctl restart'))->values()->all())->toBe(["systemctl restart 'coresmith-app-orders-web'"]);
});

test("an Encore service's new domain or server sends its callers its new address, and other changes or apps don't", function () {
    Queue::fake();
    $server = Server::factory()->create();
    $billing = encoreServicesApp($server, 'billing', 'billing');
    $plain = Application::factory()->for($server->team)->for($server)->create(['framework' => 'chi', 'domain' => null]);

    $billing->update(['name' => 'Billing service']);
    $plain->update(['domain' => 'plain.example.com']);
    Queue::assertNotPushed(RefreshEncoreCallers::class);

    $billing->update(['domain' => 'billing.example.com']);
    $billing->update(['server_id' => Server::factory()->for($server->team)->create()->getKey()]);
    Queue::assertPushed(RefreshEncoreCallers::class, 2);
});
