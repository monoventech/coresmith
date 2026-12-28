<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Deployment\EncoreDispatcher;
use App\Services\Deployment\EncoreGateways;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\EncoreServices;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Detection\Blocker;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\GoTooling;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function encoreGatewaysFacts(array $service, string $imports = "\t\"sdk.encore.dev/v2/gateway\"\n", string $main = "\tgateway.Serve()\n", string $body = ''): RepositoryFacts
{
    $content = "package main\n\nimport (\n{$imports})\n\n{$body}\nfunc main() {\n{$main}}\n";
    $lines = [];

    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
            $lines[] = [$index + 1, trim($line)];
        }
    }

    return new RepositoryFacts(
        ['go.mod' => "module edge\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => (string) json_encode($service)],
        markers: ['go.sum'],
        complete: true,
        goLines: ['main.go' => $lines],
    );
}

function encoreGatewaysService(array $service, string $body = ''): RepositoryFacts
{
    return encoreGatewaysFacts($service, "\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n\t\"sdk.encore.dev/v2/env\"\n", "\tencore.Run(http.NewServeMux())\n", $body);
}

function encoreGatewaysTooling(RepositoryFacts $facts): array
{
    return ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore'];
}

function encoreGatewaysBlockers(RepositoryFacts $facts, ?Application $choice = null): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks($choice ?? new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));
}

function encoreGatewaysApp(Server $server, string $slug, array $encore = [], array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => $slug], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => ['service' => $slug, ...$encore]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $slug, 'name' => $slug, 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => $slug, 'domain' => null, 'current_release' => '20261227-120000', 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreGatewaysEdge(Server $server, array $routes = [], array $attributes = [], array $encore = []): Application
{
    return encoreGatewaysApp($server, 'edge', ['gateway' => ['routes' => $routes, 'settings' => []], ...$encore], ['domain' => 'edge.example.com', 'base_port' => 4430, ...$attributes]);
}

test('a service that hosts a gateway records its routes and settings, rewrites included, and has nothing in its way', function () {
    $facts = encoreGatewaysFacts(['name' => 'edge', 'lang' => 'go', 'gateway' => [
        'expose' => [
            ['service' => 'users', 'path' => '/users/{id}'],
            ['service' => 'blog', 'src' => '/blog/{*rest}', 'dst' => '/{*rest}'],
            ['service' => 'users', 'path' => '/users/{id}'],
        ],
        'cors' => ['allow_origins_without_credentials' => ['*'], 'auto_allow_headers' => false, 'local' => ['allow_private_network_access' => true]],
        'csrf' => ['trusted_origins' => ['https://partner.example.com']],
        'paths' => ['duplicate_slashes' => 'normalize'],
    ]]);

    expect(encoreGatewaysTooling($facts))->toMatchArray([
        'service' => 'edge',
        'gateway' => [
            'routes' => [
                ['service' => 'users', 'path' => '/users/{id}'],
                ['service' => 'blog', 'path' => '/blog/{*rest}', 'service_path' => '/{*rest}'],
            ],
            'settings' => [
                'cors' => ['allow_origins_without_credentials' => ['*']],
                'csrf' => ['trusted_origins' => ['https://partner.example.com']],
                'paths' => ['duplicate_slashes' => 'normalize'],
            ],
            'auto' => ['allow_headers' => false, 'expose_headers' => true],
        ],
        'expose' => [],
    ])->and(encoreGatewaysBlockers($facts))->toBe([]);
});

test('a service records the routes it exposes on each gateway and the gateways it looks up', function () {
    $facts = encoreGatewaysService(['name' => 'users', 'api' => ['expose' => [
        ['gateway' => 'edge', 'path' => '/users/{id}'],
        ['gateway' => 'admin', 'src' => '/v1/users', 'dst' => '/users'],
    ]]], "var edge = env.Gateway(\"edge\").URL\n");

    expect(encoreGatewaysTooling($facts))->toMatchArray([
        'gateway' => null,
        'expose' => [
            ['gateway' => 'edge', 'path' => '/users/{id}'],
            ['gateway' => 'admin', 'path' => '/v1/users', 'service_path' => '/users'],
        ],
        'gateways' => ['edge'],
    ])->and(encoreGatewaysBlockers($facts))->toBe([]);
});

test('a gateway Coresmith cannot run is refused before the build, saying what to change', function (RepositoryFacts $facts, string $reason, string $fix) {
    expect(encoreGatewaysBlockers($facts))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'the gateway package without a gateway section' => [
        fn() => encoreGatewaysFacts(['name' => 'edge']),
        "main.go line 4 imports sdk.encore.dev/v2/gateway, and this service's encore.service.json has no gateway section.",
        'Add "gateway": {} to encore.service.json so the service hosts the gateway, or remove the import.',
    ],
    'a gateway section nothing serves' => [
        fn() => encoreGatewaysService(['name' => 'edge', 'gateway' => []]),
        'encore.service.json hosts the gateway edge, and no Go file here calls gateway.Serve.',
        "Call gateway.Serve from the service's main, or remove the gateway section.",
    ],
    'a gateway with an api of its own' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => [], 'api' => ['expose' => [['gateway' => 'edge', 'path' => '/me']]]]),
        "encore.service.json hosts the gateway edge and also declares an api, and a service that hosts a gateway can't have endpoints of its own.",
        'Move the endpoints into another service and expose them on the gateway.',
    ],
    'a rule with no path' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'users']]]]),
        'encore.service.json has an expose rule Coresmith can\'t read: {"service":"users"}.',
        'Write it like {"service": "users", "path": "/users/{id}"}, or with "src" and "dst" to rewrite the path.',
    ],
    'a source with no destination' => [
        fn() => encoreGatewaysService(['name' => 'users', 'api' => ['expose' => [['gateway' => 'edge', 'src' => '/v1/users']]]]),
        'encore.service.json has an expose rule Coresmith can\'t read: {"gateway":"edge","src":"/v1/users"}.',
        'Write it like {"gateway": "api", "path": "/products/{id}"}, or with "src" and "dst" to rewrite the path.',
    ],
    'a parameter cut in half' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'users', 'path' => '/users/u{id}']]]]),
        'encore.service.json has an expose rule Coresmith can\'t read: {"service":"users","path":"/users/u{id}"}.',
        'Write it like {"service": "users", "path": "/users/{id}"}, or with "src" and "dst" to rewrite the path.',
    ],
    'a catch-all before the end' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'blog', 'path' => '/blog/{*rest}/edit']]]]),
        'encore.service.json has an expose rule Coresmith can\'t read: {"service":"blog","path":"/blog/{*rest}/edit"}.',
        'Write it like {"service": "users", "path": "/users/{id}"}, or with "src" and "dst" to rewrite the path.',
    ],
    'a destination parameter the source never names' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'users', 'src' => '/v1/users', 'dst' => '/users/{id}']]]]),
        'encore.service.json has an expose rule Coresmith can\'t read: {"service":"users","src":"/v1/users","dst":"/users/{id}"}.',
        'Write it like {"service": "users", "path": "/users/{id}"}, or with "src" and "dst" to rewrite the path.',
    ],
    'a setting Encore does not have' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['cors' => ['allow_origin' => ['*']]]]),
        "encore.service.json's gateway section has allow_origin under cors, which isn't one of Encore's gateway settings.",
        'Remove it, or correct its name.',
    ],
    'a setting of the wrong kind' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['paths' => ['duplicate_slashes' => 'collapse']]]),
        "encore.service.json's gateway section sets duplicate_slashes under paths to something Encore doesn't take.",
        'Set it to "reject" or "normalize".',
    ],
    'an empty header name' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['cors' => ['allow_headers' => ['']]]]),
        "encore.service.json's gateway section sets allow_headers under cors to something Coresmith can't pass on.",
        'Set it to a list of up to 100 strings, each 1 to 512 characters long.',
    ],
    'CORS turned off' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['cors' => false]]),
        "encore.service.json's gateway section sets \"cors\": false, and the config Coresmith writes for Encore gateways has no setting for that.",
        'Remove "cors": false and list the origins and headers the gateway should allow, or deploy with Encore.',
    ],
    'any origin with credentials' => [
        fn() => encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['cors' => ['allow_origins_with_credentials' => ['*']]]]),
        "encore.service.json's gateway section lists * in allow_origins_with_credentials under cors, which Encore refuses.",
        'List the origins that may send credentials, like https://app.example.com.',
    ],
]);

test('a service that hosts a gateway builds with the gateway runtime and serves it on its port, and other services build as before', function () {
    $gateway = GoTooling::fromArray(['mains' => ['.' => 'edge'], 'web' => '.', 'encore' => ['service' => 'edge', 'gateway' => ['routes' => [], 'settings' => []]]]);
    $plain = GoTooling::fromArray(['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users']]);
    $stack = fn(GoTooling $tooling): Stack => new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'go.mod', 'go 1.27.0', true)], languageTooling: $tooling->toArray());
    $app = fn(GoTooling $tooling): Application => new Application(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'edge', 'system_user' => 'coresmith-app-edge', 'go_version' => '1.27.4', 'base_port' => 4430, 'app_size' => 'small', 'stack' => ['language_tooling' => $tooling->toArray()]]);
    $go = 'GOTOOLCHAIN=local /opt/asdf-data/installs/go/1.27.4/bin/go';
    $builder = app(SystemdUnitBuilder::class);

    expect(ApplicationType::Go->language()->build($app($gateway), $stack($gateway)))->toBe(["{$go} build -tags encore_gateway -trimpath -o .coresmith/bin/edge '.'"])
        ->and(ApplicationType::Go->language()->build($app($plain), $stack($plain)))->toBe(["{$go} build -trimpath -o .coresmith/bin/users '.'"])
        ->and($builder->build($app($gateway), 'web', (string) $builder->webCommand($app($gateway))))->toContain('Environment="ENCORE_GATEWAY_LISTEN=tcp:127.0.0.1:4430"')
        ->and($builder->build($app($plain), 'web', (string) $builder->webCommand($app($plain))))->not->toContain('ENCORE_GATEWAY_LISTEN');
});

test("a gateway's config serves it at its addresses and routes its own rules and the rules its services expose on it", function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server, attributes: ['additional_domains' => ['*.edge.example.com', 'api.example.com']], encore: ['calls' => ['audit'], 'gateway' => [
        'routes' => [
            ['service' => 'users', 'path' => '/users/{id}'],
            ['service' => 'blog', 'path' => '/blog/{*rest}', 'service_path' => '/{*rest}'],
        ],
        'settings' => ['csrf' => ['trusted_origins' => ['https://partner.example.com']]],
    ]]);
    encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'path' => '/users'], ['gateway' => 'admin', 'path' => '/admin/users']]], ['base_port' => 4420]);
    encoreGatewaysApp(Server::factory()->for($server->team)->create(), 'blog', [], ['domain' => 'blog.example.com']);
    encoreGatewaysApp($server, 'audit', [], ['base_port' => 4440]);

    expect(app(EncoreInfraConfig::class)->for($edge))->toBe([
        'metadata' => ['app_id' => 'edge', 'env_name' => 'production', 'env_type' => 'production'],
        'hosted_services' => ['edge'],
        'hosted_gateways' => ['edge'],
        'gateways' => ['edge' => [
            'origins' => ['https://edge.example.com', 'https://api.example.com', '*'],
            'routes' => [
                ['path' => '/users/{id}', 'service' => 'users'],
                ['path' => '/blog/{*rest}', 'service' => 'blog', 'service_path' => '/{*rest}'],
                ['path' => '/users', 'service' => 'users'],
            ],
            'csrf' => ['trusted_origins' => ['https://partner.example.com']],
        ]],
        'service_discovery' => [
            'audit' => ['base_url' => 'http://127.0.0.1:4439/audit'],
            'users' => ['base_url' => 'http://127.0.0.1:4439/users'],
            'blog' => ['base_url' => 'http://127.0.0.1:4439/blog'],
        ],
    ]);
});

test('a gateway with no address of its own still names a URL first, as Encore needs', function () {
    $edge = encoreGatewaysEdge(Server::factory()->create(), [], ['domain' => null]);

    expect(app(EncoreInfraConfig::class)->for($edge)['gateways']['edge']['origins'])->toBe(['http://127.0.0.1:4430', '*']);
});

test("a service that looks up a gateway is told the gateway's addresses, and one Coresmith can't find gets an address nothing answers", function () {
    $server = Server::factory()->create();
    encoreGatewaysEdge($server);
    $users = encoreGatewaysApp($server, 'users', ['gateways' => ['edge', 'admin']]);

    expect(app(EncoreInfraConfig::class)->for($users))->toBe([
        'metadata' => ['app_id' => 'users', 'env_name' => 'production', 'env_type' => 'production'],
        'gateways' => [
            'edge' => ['origins' => ['https://edge.example.com']],
            'admin' => ['origins' => [EncoreServices::UNREACHABLE]],
        ],
    ]);
});

test('a gateway is turned down when it deploys if Coresmith cannot reach a service it routes to, or two services claim one path', function (Closure $others, string $reason, string $fix) {
    $server = Server::factory()->create();
    $others($server);
    $edge = encoreGatewaysEdge($server);
    $facts = encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'users', 'path' => '/users/{id}']]]]);

    expect(encoreGatewaysBlockers($facts, $edge))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'a service that is not on the team' => [
        fn(Server $server) => null,
        'The gateway routes /users/{id} to users, and no app on this team is the users service from this repository.',
        'Add users as an app from this repository, with Folder set to its folder, then deploy again.',
    ],
    'a service on another server with no domain' => [
        fn(Server $server) => encoreGatewaysApp(Server::factory()->for($server->team)->create(), 'users'),
        "The gateway routes /users/{id} to users, which runs on another server and has no domain, so the gateway can't reach it.",
        "Move users to the gateway's server. Giving it a domain also works, but then all of its endpoints are public, outside the gateway.",
    ],
    'two copies of a service' => [
        function (Server $server) {
            encoreGatewaysApp($server, 'users');
            encoreGatewaysApp($server, 'users-copy', ['service' => 'users']);
        },
        'The gateway routes /users/{id} to users, and more than one app on this team is that service from this repository: users and users-copy.',
        'Remove one, or run it from another branch.',
    ],
    'only a service from another repository' => [
        fn(Server $server) => encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'path' => '/users/{id}']]], ['slug' => 'users-elsewhere', 'repository_url' => 'https://github.com/acme/elsewhere']),
        'The gateway routes /users/{id} to users, and no app on this team is the users service from this repository.',
        'Add users as an app from this repository, with Folder set to its folder, then deploy again.',
    ],
    'two services on one path' => [
        function (Server $server) {
            encoreGatewaysApp($server, 'users');
            encoreGatewaysApp($server, 'accounts', ['expose' => [['gateway' => 'edge', 'path' => '/users/{uid}']]]);
        },
        'The gateway has two routes it can\'t tell apart: /users/{id} to users and /users/{uid} to accounts.',
        'Give one a different public path with "src" and "dst", in its gateway section or its service\'s encore.service.json, or remove one.',
    ],
]);

test('a service that looks up a gateway Coresmith cannot find is turned down when it deploys', function () {
    $users = encoreGatewaysApp(Server::factory()->create(), 'users', ['gateways' => ['edge']]);
    $facts = encoreGatewaysService(['name' => 'users'], "var edge = env.Gateway(\"edge\").URL\n");

    expect(encoreGatewaysBlockers($facts, $users))->toBe([['field' => 'framework', 'reason' => 'This service looks up the gateway edge, and no app on this team from this repository hosts it.', 'fix' => 'Add the service that hosts edge as an app, with Folder set to its folder, then deploy again.']]);
});

test("a gateway's deploy notes say what it routes where", function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server);
    encoreGatewaysApp($server, 'users');
    encoreGatewaysApp($server, 'blog', ['expose' => [['gateway' => 'edge', 'path' => '/blog/{*rest}']]]);

    expect(ApplicationType::Go->language()->deployNotes($edge, encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'users', 'path' => '/users/{id}']]]])))
        ->toContain('encore: the gateway edge routes /users/{id} to users and /blog/{*rest} to blog.');
});

test('a gateway that routes to itself is turned down when it deploys', function () {
    $edge = encoreGatewaysEdge(Server::factory()->create());
    $facts = encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'edge', 'path' => '/me']]]]);

    expect(encoreGatewaysBlockers($facts, $edge))->toBe([['field' => 'framework', 'reason' => 'The gateway routes /me to edge, its own service, which serves only the gateway.', 'fix' => 'Route the path to the service that serves it.']]);
});

test('a gateway with nothing to route says so in its deploy notes', function () {
    $edge = encoreGatewaysEdge(Server::factory()->create());

    expect(ApplicationType::Go->language()->deployNotes($edge, encoreGatewaysFacts(['name' => 'edge', 'gateway' => []])))
        ->toContain("encore: the gateway edge has no routes yet, so it answers every request with 404. Expose paths on it in its gateway section or in its services' encore.service.json.");
});

test('a route its gateway already has, or one that clashes with it, is kept once in the config the gateway runs with', function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server, [['service' => 'users', 'path' => '/users/{id}']]);
    encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'path' => '/users/{id}']]]);
    encoreGatewaysApp($server, 'accounts', ['expose' => [['gateway' => 'edge', 'path' => '/users/{uid}']]]);

    expect(app(EncoreInfraConfig::class)->for($edge)['gateways']['edge']['routes'])->toBe([['path' => '/users/{id}', 'service' => 'users']]);
});

test('a deployed gateway is refreshed when a service from its repository changes, and a service that looks it up when it does', function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server);
    $users = encoreGatewaysApp($server, 'users', ['gateways' => ['edge']]);
    encoreGatewaysEdge(Server::factory()->create(), [], ['slug' => 'theirs', 'name' => 'theirs']);
    encoreGatewaysApp($server, 'other', ['gateway' => ['routes' => [], 'settings' => []]], ['repository_url' => 'https://github.com/acme/elsewhere']);
    encoreGatewaysApp($server, 'fresh', ['gateway' => ['routes' => [], 'settings' => []]], ['current_release' => null]);

    expect(app(EncoreServices::class)->callers($users)->map->slug->all())->toBe(['edge'])
        ->and(app(EncoreServices::class)->callers($edge)->map->slug->all())->toBe(['users']);
});

test("a gateway's new domain refreshes its own config as well as the services that look it up", function () {
    Queue::fake();
    $edge = encoreGatewaysEdge(Server::factory()->create());

    $edge->update(['additional_domains' => ['api.example.com']]);

    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($edge));
    Queue::assertPushed(RefreshEncoreCallers::class, fn(RefreshEncoreCallers $job): bool => $job->target->is($edge));
});

test('a gateway reaches its services through a dispatcher on the last port of its block, by service name or by path, keeping the visitor\'s address', function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server, [
        ['service' => 'users', 'path' => '/users/{id}'],
        ['service' => 'blog', 'path' => '/blog/{*rest}', 'service_path' => '/{*rest}'],
        ['service' => 'gone', 'path' => '/gone'],
    ]);
    encoreGatewaysApp($server, 'users', [], ['base_port' => 4420]);
    encoreGatewaysApp(Server::factory()->for($server->team)->create(), 'blog', [], ['domain' => 'blog.example.com']);
    $users = ['handler' => 'reverse_proxy', 'upstreams' => [['dial' => '127.0.0.1:4420']]];
    $blog = ['handler' => 'reverse_proxy', 'headers' => ['request' => ['set' => ['Host' => ['blog.example.com']]]], 'transport' => ['protocol' => 'http', 'tls' => ['server_name' => 'blog.example.com']], 'upstreams' => [['dial' => 'blog.example.com:443']]];
    $gone = ['handler' => 'static_response', 'status_code' => 502, 'body' => "Coresmith can't reach the gone service."];
    $usersGrpc = ['handler' => 'reverse_proxy', 'transport' => ['protocol' => 'http', 'versions' => ['h2c', '2']], 'upstreams' => [['dial' => '127.0.0.1:4420']]];
    $blogGrpc = ['handler' => 'reverse_proxy', 'headers' => ['request' => ['set' => ['Host' => ['blog.example.com']]]], 'transport' => ['protocol' => 'http', 'tls' => ['server_name' => 'blog.example.com'], 'versions' => ['2']], 'upstreams' => [['dial' => 'blog.example.com:443']]];
    $grpc = ['header_regexp' => ['Content-Type' => ['pattern' => '^application/grpc($|\\+|;)']]];

    expect(app(EncoreDispatcher::class)->server($edge))->toBe([
        '@id' => 'coresmith-app-edge-encore',
        'listen' => ['127.0.0.1:4439'],
        'protocols' => ['h1', 'h2c'],
        'automatic_https' => ['disable' => true],
        'trusted_proxies' => ['source' => 'static', 'ranges' => ['127.0.0.1/32', '::1/128']],
        'routes' => [
            ['match' => [['header' => ['X-Encore-Service' => ['users']], ...$grpc]], 'handle' => [$usersGrpc], 'terminal' => true],
            ['match' => [['header' => ['X-Encore-Service' => ['blog']], ...$grpc]], 'handle' => [$blogGrpc], 'terminal' => true],
            ['match' => [['header' => ['X-Encore-Service' => ['gone']], ...$grpc]], 'handle' => [$gone], 'terminal' => true],
            ['match' => [['header' => ['X-Encore-Service' => ['users']]]], 'handle' => [$users], 'terminal' => true],
            ['match' => [['header' => ['X-Encore-Service' => ['blog']]]], 'handle' => [$blog], 'terminal' => true],
            ['match' => [['header' => ['X-Encore-Service' => ['gone']]]], 'handle' => [$gone], 'terminal' => true],
            ['match' => [['path' => ['/users', '/users/*'], ...$grpc]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/users'], $usersGrpc], 'terminal' => true],
            ['match' => [['path' => ['/blog', '/blog/*'], ...$grpc]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/blog'], $blogGrpc], 'terminal' => true],
            ['match' => [['path' => ['/gone', '/gone/*'], ...$grpc]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/gone'], $gone], 'terminal' => true],
            ['match' => [['path' => ['/users', '/users/*']]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/users'], $users], 'terminal' => true],
            ['match' => [['path' => ['/blog', '/blog/*']]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/blog'], $blog], 'terminal' => true],
            ['match' => [['path' => ['/gone', '/gone/*']]], 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => '/gone'], $gone], 'terminal' => true],
            ['handle' => [['handler' => 'static_response', 'status_code' => 404]]],
        ],
    ])->and(app(EncoreDispatcher::class)->server(encoreGatewaysApp($server, 'plain')))->toBeNull();
});

function encoreGatewaysTransport(?string $dispatcher): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo('coresmith-app-edge-encore', $dispatcher ?? "null\n")->respondTo('coresmith-app-plain-encore', $dispatcher ?? "null\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function encoreGatewaysCaddy(FakeSSHTransport $transport, string $method): array
{
    return collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, "-X {$method}") && str_contains($command, '-encore'))->values()->all();
}

test("writing a service's settings before its build leaves Caddy alone, so a deploy that stops early changes no dispatcher", function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $edge = encoreGatewaysEdge($server, [['service' => 'users', 'path' => '/users/{id}']]);
    encoreGatewaysApp($server, 'users', [], ['base_port' => 4420]);

    try {
        $transport = encoreGatewaysTransport(null);
        app(EnvironmentFile::class)->writeEncore(app(SSHConnectionManager::class)->for($server), $edge);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'curl'))->all())->toBe([]);
});

test("a release going live puts its gateway's dispatcher, one that drops the gateway takes it away, and other services ask nothing", function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $edge = encoreGatewaysEdge($server, [['service' => 'users', 'path' => '/users/{id}']]);
    encoreGatewaysApp($server, 'users', [], ['base_port' => 4420]);
    $other = Server::factory()->for($server->team)->create(['host_key_fingerprint' => null]);
    $former = encoreGatewaysEdge($other, attributes: ['slug' => 'plain', 'name' => 'plain']);
    $hosting = $former->stack;
    $dropped = $hosting;
    $dropped['language_tooling']['encore']['gateway'] = null;
    $former->forceFill(['stack' => $dropped])->save();
    $third = Server::factory()->for($server->team)->create(['host_key_fingerprint' => null]);
    $ordinary = encoreGatewaysApp($third, 'ordinary', ['calls' => ['users']]);

    try {
        $transport = encoreGatewaysTransport(null);
        app(EncoreDispatcher::class)->deployed(app(SSHConnectionManager::class)->for($server), $edge, (array) $edge->stack);
        $put = encoreGatewaysCaddy($transport, 'POST');

        $transport = encoreGatewaysTransport('{"listen": ["127.0.0.1:4439"]}');
        app(EncoreDispatcher::class)->deployed(app(SSHConnectionManager::class)->for($other), $former, $hosting);
        $removed = encoreGatewaysCaddy($transport, 'DELETE');
        $read = encoreGatewaysCaddy($transport, 'GET');

        $transport = encoreGatewaysTransport(null);
        app(EncoreDispatcher::class)->deployed(app(SSHConnectionManager::class)->for($third), $ordinary, (array) $ordinary->stack);
        $asked = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'curl'))->all();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($put)->toHaveCount(1)
        ->and($put[0])->toContain('/config/apps/http/servers/coresmith-app-edge-encore')
        ->and($removed)->toHaveCount(1)
        ->and($removed[0])->toContain('/config/apps/http/servers/coresmith-app-plain-encore')
        ->and($read)->toBe([])
        ->and($asked)->toBe([]);
});

test("a gateway's refresh rewrites its dispatcher only when a service's address changed, without restarting the gateway", function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $edge = encoreGatewaysEdge($server, [['service' => 'users', 'path' => '/users/{id}']], ['processes' => [['name' => 'web']]]);
    $users = encoreGatewaysApp($server, 'users', [], ['base_port' => 4420]);
    $config = json_encode(app(EncoreInfraConfig::class)->for($edge), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $before = (string) json_encode(app(EncoreDispatcher::class)->server($edge), JSON_UNESCAPED_SLASHES);
    $users->forceFill(['base_port' => 4450])->save();
    $after = (string) json_encode(app(EncoreDispatcher::class)->server($edge->fresh()), JSON_UNESCAPED_SLASHES);

    try {
        $transport = encoreGatewaysTransport($before)->respondTo('cat ', $config);
        app()->call([new RefreshEncoreConfig($edge->fresh()), 'handle']);
        $changed = encoreGatewaysCaddy($transport, 'POST');
        $restarts = collect($transport->commands())->filter(fn(string $command): bool => str_starts_with($command, 'systemctl restart'))->all();

        $transport = encoreGatewaysTransport($after)->respondTo('cat ', $config);
        app()->call([new RefreshEncoreConfig($edge->fresh()), 'handle']);
        $unchanged = encoreGatewaysCaddy($transport, 'POST');
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($changed)->toHaveCount(1)
        ->and($changed[0])->toContain('127.0.0.1:4450')
        ->and($restarts)->toBe([])
        ->and($unchanged)->toBe([]);
});

test('removing an app that hosted a gateway takes its dispatcher away, even after its framework changed', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $edge = encoreGatewaysEdge($server, attributes: ['framework' => 'chi']);
    $plain = encoreGatewaysApp(Server::factory()->for($server->team)->create(['host_key_fingerprint' => null]), 'plain');

    try {
        $transport = encoreGatewaysTransport('{"listen": ["127.0.0.1:4439"]}');
        app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($server), $edge);
        $removed = encoreGatewaysCaddy($transport, 'DELETE');

        $transport = encoreGatewaysTransport('{"listen": ["127.0.0.1:4439"]}');
        app(ApplicationDetacher::class)->detach(app(SSHConnectionManager::class)->for($plain->server), $plain);
        $untouched = encoreGatewaysCaddy($transport, 'DELETE');
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($removed)->toHaveCount(1)
        ->and($untouched)->toBe([]);
});

test("a gateway's deploy writes the routes it is deploying with, not the ones saved before", function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server);
    encoreGatewaysApp($server, 'users', [], ['base_port' => 4420]);
    $stack = $edge->stack;
    $stack['language_tooling']['encore']['gateway']['routes'] = [['service' => 'users', 'path' => '/users/{id}']];

    $config = app(EncoreInfraConfig::class)->for($edge, $stack);

    expect($config['gateways']['edge']['routes'])->toBe([['path' => '/users/{id}', 'service' => 'users']])
        ->and($config['service_discovery'])->toBe(['users' => ['base_url' => 'http://127.0.0.1:4439/users']]);
});

test('a service that looks up a gateway Coresmith has not read yet is told its address and deploys', function () {
    $server = Server::factory()->create();
    encoreGatewaysApp($server, 'edge', [], ['stack' => null, 'domain' => 'edge.example.com']);
    $users = encoreGatewaysApp($server, 'users', ['gateways' => ['edge']]);

    expect(app(EncoreInfraConfig::class)->for($users)['gateways'])->toBe(['edge' => ['origins' => ['https://edge.example.com']]])
        ->and(encoreGatewaysBlockers(encoreGatewaysService(['name' => 'users'], "var edge = env.Gateway(\"edge\").URL\n"), $users))->toBe([]);
});

test("only services on the gateway's branch add routes to it", function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysEdge($server);
    encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'path' => '/users/{id}']]]);
    encoreGatewaysApp($server, 'accounts', ['expose' => [['gateway' => 'edge', 'path' => '/{*rest}']]], ['repository_branch' => 'feature/accounts']);

    expect(app(EncoreGateways::class)->routes($edge->fresh()))->toBe([['service' => 'users', 'path' => '/users/{id}']]);
});

test('a service is turned down when it deploys if a path it exposes on a gateway clashes with one the gateway already routes', function () {
    $server = Server::factory()->create();
    encoreGatewaysEdge($server, [['service' => 'users', 'path' => '/users/{id}']]);
    $users = encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'src' => '/v1/me', 'dst' => '/me']]]);
    $accounts = encoreGatewaysApp($server, 'accounts');
    $moving = encoreGatewaysService(['name' => 'users', 'api' => ['expose' => [['gateway' => 'edge', 'src' => '/v1/me', 'dst' => '/profile']]]]);

    expect(encoreGatewaysBlockers(encoreGatewaysService(['name' => 'accounts', 'api' => ['expose' => [['gateway' => 'edge', 'path' => '/users/{uid}']]]]), $accounts))->toBe([[
        'field' => 'framework',
        'reason' => 'This service exposes /users/{uid} on the gateway edge, which already routes /users/{id} to users.',
        'fix' => 'Give it a different public path with "src" and "dst", or remove the rule.',
    ]])->and(encoreGatewaysBlockers($moving, $users))->toBe([]);
});

test("a gateway's first deploy takes its name from encore.service.json, even when its folder is named differently", function () {
    $server = Server::factory()->create();
    $edge = encoreGatewaysApp($server, 'edge-gw', [], ['directory' => 'services/edge-gw', 'stack' => null, 'domain' => 'edge.example.com', 'base_port' => 4430]);
    encoreGatewaysApp($server, 'users', ['expose' => [['gateway' => 'edge', 'path' => '/users/{id}']]], ['base_port' => 4420]);
    $deploying = ['language_tooling' => ['mains' => ['.' => 'edge'], 'web' => '.', 'encore' => ['service' => 'edge', 'gateway' => ['routes' => [], 'settings' => []]]]];
    $config = app(EncoreInfraConfig::class)->for($edge, $deploying);

    expect($config['hosted_gateways'])->toBe(['edge'])
        ->and(array_keys($config['gateways']))->toBe(['edge'])
        ->and($config['gateways']['edge']['routes'])->toBe([['path' => '/users/{id}', 'service' => 'users']])
        ->and(encoreGatewaysBlockers(encoreGatewaysFacts(['name' => 'edge', 'gateway' => ['expose' => [['service' => 'edge', 'path' => '/me']]]]), $edge))->toBe([['field' => 'framework', 'reason' => 'The gateway routes /me to edge, its own service, which serves only the gateway.', 'fix' => 'Route the path to the service that serves it.']]);
});

test("a service that looks up a gateway it can't reach, or one two apps host, is turned down when it deploys", function (Closure $make, string $reason, string $fix) {
    $server = Server::factory()->create();
    $make($server);
    $users = encoreGatewaysApp($server, 'users', ['gateways' => ['edge']]);

    expect(encoreGatewaysBlockers(encoreGatewaysService(['name' => 'users'], "var edge = env.Gateway(\"edge\").URL\n"), $users))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'on another server with no domain' => [
        fn(Server $server) => encoreGatewaysEdge(Server::factory()->for($server->team)->create(), attributes: ['domain' => null]),
        "This service looks up the gateway edge, which runs on another server and has no domain, so the service can't reach it.",
        'Give edge a domain, or move it to the same server as this service.',
    ],
    'hosted twice' => [
        function (Server $server) {
            encoreGatewaysEdge($server);
            encoreGatewaysEdge($server, attributes: ['slug' => 'edge-copy', 'name' => 'edge-copy'], encore: ['service' => 'edge']);
        },
        'This service looks up the gateway edge, and more than one app on this team hosts it from this repository: edge and edge-copy.',
        'Remove one, or run it from another branch.',
    ],
]);

test("a service on Encore's API framework says gateways don't route the endpoints its Go code exposes", function () {
    $server = Server::factory()->create();
    $users = encoreGatewaysApp($server, 'users');
    $note = "encore: Coresmith doesn't read Expose lists in Go code, so gateways don't route the endpoints they name. If this service has them, list those routes under api.expose in encore.service.json.";

    expect(ApplicationType::Go->language()->deployNotes($users, encoreGatewaysService(['name' => 'users', 'type' => 'encore-api'])))->toContain($note)
        ->and(ApplicationType::Go->language()->deployNotes($users, encoreGatewaysService(['name' => 'users'])))->not->toContain($note);
});
