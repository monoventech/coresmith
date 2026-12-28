<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\Deployment\EncoreDispatcher;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Stacks\Route;

function encoreGrpcService(array $service, string $imports = '', string $body = ''): RepositoryFacts
{
    $content = "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n{$imports})\n\n{$body}\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n";
    $lines = [];

    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
            $lines[] = [$index + 1, trim($line)];
        }
    }

    return new RepositoryFacts(
        ['go.mod' => "module shop\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => (string) json_encode($service)],
        markers: ['go.sum'],
        complete: true,
        goLines: ['main.go' => $lines],
    );
}

function encoreGrpcTooling(RepositoryFacts $facts): array
{
    return ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore'];
}

function encoreGrpcBlockers(RepositoryFacts $facts): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));
}

test("a gateway's gRPC rules become routes for each method or whole service", function () {
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'api', 'expose' => [['service' => 'users', 'grpc' => ['users.v1.UserService.GetUser', 'users.v1.UserService.GetUser', 'billing.v1.Ledger']]]])], complete: true);

    expect(encoreGrpcTooling($facts)['gateway']['routes'])->toBe([
        ['service' => 'users', 'path' => '/users.v1.UserService/GetUser'],
        ['service' => 'users', 'path' => '/billing.v1.Ledger/{*method}'],
    ])->and(encoreGrpcBlockers($facts))->toBe([]);
});

test('a service exposes its gRPC methods on a gateway', function () {
    $facts = encoreGrpcService(['name' => 'users', 'api' => ['specs' => [['type' => 'grpc', 'protos' => './proto']], 'expose' => [['gateway' => 'api', 'grpc' => ['users.v1.UserService']]]]]);

    expect(encoreGrpcTooling($facts)['expose'])->toBe([['gateway' => 'api', 'path' => '/users.v1.UserService/{*method}']])
        ->and(encoreGrpcBlockers($facts))->toBe([]);
});

test("a gRPC rule Coresmith can't read says how to write one", function (mixed $grpc) {
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'api', 'expose' => [['service' => 'users', 'grpc' => $grpc]]])], complete: true);
    $json = json_encode(['service' => 'users', 'grpc' => $grpc], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect(encoreGrpcBlockers($facts))->toBe([[
        'field' => 'framework',
        'reason' => "encore.gateway.json has an expose rule Coresmith can't read: {$json}.",
        'fix' => 'Write it like {"service": "users", "grpc": ["users.v1.UserService.GetUser"]}, naming each gRPC service or method in full.',
    ]]);
})->with([
    'an empty list' => [[]],
    'a name on its own' => ['users.v1.UserService'],
    'a name with a space' => [['users v1.UserService']],
    'a name with no package' => [['UserService']],
]);

test('a service can use generated gRPC and stream clients', function () {
    $facts = encoreGrpcService(['name' => 'orders'], "\n\t\"sdk.encore.dev/v2/clients/grpcclient\"\n\t\"sdk.encore.dev/v2/clients/streamclient\"\n", "var _ = grpcclient.NewTransport\nvar _ streamclient.Receiver[int]\n");

    expect(encoreGrpcBlockers($facts))->toBe([]);
});

test("an Encore app's domain sends gRPC to it over h2c, before anything can compress it, and the rest as before", function () {
    $app = Application::factory()->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'base_port' => 4440, 'domain' => 'users.example.com', 'directory' => '/']);
    $subroutes = collect((new CaddyRouteBuilder)->build($app)['handle'][0]['routes']);
    $grpc = $subroutes->search(fn(array $route): bool => isset($route['match'][0]['header_regexp']));
    $encode = $subroutes->search(fn(array $route): bool => collect($route['handle'])->contains('handler', 'encode'));

    expect($grpc)->toBeInt()->toBeLessThan($encode)
        ->and($subroutes[$grpc])->toBe([
            'match' => [['header_regexp' => ['Content-Type' => ['pattern' => '^application/grpc($|\\+|;)']]]],
            'handle' => [
                ['handler' => 'headers', 'request' => ['delete' => ['X-Encore-Cron-Execution', 'X-Encore-Cron-Trigger', 'X-Encore-Meta-Ctx-*']]],
                ['handler' => 'reverse_proxy', 'transport' => ['protocol' => 'http', 'versions' => ['h2c', '2']], 'upstreams' => [['dial' => '127.0.0.1:4440']]],
            ],
            'terminal' => true,
        ])->and($subroutes->last())->toBe(['handle' => [['handler' => 'reverse_proxy', 'upstreams' => [['dial' => '127.0.0.1:4440']]]]]);
});

test('an Encore app that serves only gRPC keeps h2c for everything, and others get the split', function () {
    $route = fn(bool $grpc): Route => ApplicationType::Go->language()->route(new Application(['type' => ApplicationType::Go, 'framework' => 'encore', 'stack' => ['language_tooling' => ['mains' => ['.' => 'users'], 'web' => '.', 'grpc' => $grpc, 'encore' => ['service' => 'users']]]]));

    expect($route(true))->toBe(Route::ReverseProxyHttp2)
        ->and($route(false))->toBe(Route::ReverseProxyWithGrpc);
});

test('a gRPC name whose casing leaves it unclear routes both ways', function (string $name, array $paths) {
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'api', 'expose' => [['service' => 'users', 'grpc' => [$name]]]])], complete: true);

    expect(array_column(encoreGrpcTooling($facts)['gateway']['routes'], 'path'))->toBe($paths);
})->with([
    'a lowercase method' => ['users.v1.UserService.getUser', ['/users.v1.UserService/getUser', '/users.v1.UserService.getUser/{*method}']],
    'a capitalised package' => ['Acme.Billing.Ledger', ['/Acme.Billing/Ledger', '/Acme.Billing.Ledger/{*method}']],
    'a plain method' => ['users.v1.UserService.GetUser', ['/users.v1.UserService/GetUser']],
    'a plain service' => ['billing.v1.Ledger', ['/billing.v1.Ledger/{*method}']],
]);

test('a gateway that would route more than Coresmith can carry is refused', function () {
    $names = array_map(fn(int $index): string => "users.v1.UserService.Get{$index}", range(1, 200));
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'api', 'expose' => [['service' => 'users', 'grpc' => $names], ['service' => 'users', 'path' => '/users/{id}']]])], complete: true);

    expect(encoreGrpcBlockers($facts))->toBe([[
        'field' => 'framework',
        'reason' => 'encore.gateway.json exposes 201 routes, and Coresmith routes up to 200 through one gateway.',
        'fix' => 'Expose fewer routes, or list whole gRPC services instead of each of their methods.',
    ]]);
});

test('gRPC goes over h2c, and gRPC-Web stays on the usual route', function (string $type, bool $grpc) {
    expect(preg_match('~' . EncoreDispatcher::GRPC['header_regexp']['Content-Type']['pattern'] . '~', $type))->toBe($grpc ? 1 : 0);
})->with([
    'gRPC' => ['application/grpc', true],
    'gRPC with protobuf' => ['application/grpc+proto', true],
    'gRPC with a parameter' => ['application/grpc;charset=utf-8', true],
    'gRPC-Web' => ['application/grpc-web', false],
    'gRPC-Web text' => ['application/grpc-web-text', false],
]);
