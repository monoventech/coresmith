<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Stacks\OpenApiHeaders;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

function encoreOpenApiProbe(string $directory): RepositoryFacts
{
    $probe = app(RepositoryProbe::class);

    return $probe->parse(Process::env([RepositoryProbe::DIRECTORY_VARIABLE => $directory])->input($probe->script())->run('bash -s')->output());
}

function encoreOpenApiFixture(): RepositoryFacts
{
    return encoreOpenApiProbe(base_path('tests/Fixtures/repositories/encore-openapi'));
}

function encoreOpenApiSpec(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/repositories/encore-openapi/openapi.yaml'));
}

function encoreOpenApiApp(Server $server, string $slug, array $encore = [], array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => $slug], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => ['service' => $slug, ...$encore]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $slug, 'name' => $slug, 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => $slug, 'domain' => null, 'current_release' => '20261228-030000', 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreOpenApiEdge(Server $server, array $cors = [], ?array $auto = ['allow_headers' => true, 'expose_headers' => true], array $routes = [['service' => 'users', 'path' => '/users/{id}']]): Application
{
    return encoreOpenApiApp($server, 'edge', ['gateway' => ['routes' => $routes, 'settings' => $cors === [] ? [] : ['cors' => $cors], ...($auto === null ? [] : ['auto' => $auto])]], ['domain' => 'edge.example.com', 'base_port' => 4430]);
}

function encoreOpenApiUsers(Server $server): Application
{
    return encoreOpenApiApp($server, 'users', ['headers' => [
        ['path' => '/users/{id}', 'request' => ['x-tenant', 'x-api-key'], 'response' => ['x-request-cost']],
        ['path' => '/internal/reindex', 'request' => ['x-admin'], 'response' => ['x-queued']],
    ]], ['base_port' => 4440]);
}

function encoreOpenApiNote(string $spec): string
{
    return "encore: Coresmith couldn't read {$spec} as an OpenAPI 3 document, so gateways won't allow the headers it declares. Check that the file is there, in YAML or JSON and under 256 KB, or list its headers in the gateway's allow_headers and expose_headers.";
}

function encoreOpenApiNotes(array $specs, array $files = []): array
{
    $server = Server::factory()->create();
    $facts = new RepositoryFacts([
        'go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'encore.service.json' => (string) json_encode(['name' => 'users', 'api' => ['specs' => array_map(fn(string $spec): array => ['type' => 'openapi', 'spec' => $spec], $specs)]]),
        ...$files,
    ], complete: true);

    return ApplicationType::Go->language()->deployNotes(encoreOpenApiApp($server, 'users'), $facts);
}

test('an OpenAPI document gives the headers each path declares, through its refs', function () {
    $expected = [['path' => '/users/{id}', 'request' => ['x-tenant', 'x-api-key'], 'response' => ['x-request-cost', 'retry-after']]];

    expect(OpenApiHeaders::read(encoreOpenApiSpec(), 'openapi.yaml'))->toBe($expected)
        ->and(OpenApiHeaders::read((string) json_encode(Yaml::parse(encoreOpenApiSpec())), 'openapi.json'))->toBe($expected);
});

test("a document Coresmith can't read gives nothing", function (string $content, string $path) {
    expect(OpenApiHeaders::read($content, $path))->toBeNull();
})->with([
    'Swagger 2.0' => ["swagger: '2.0'\npaths: {}\n", 'openapi.yaml'],
    'broken YAML' => ["openapi: 3.1.0\npaths: [\n", 'openapi.yaml'],
    'broken JSON' => ['{"openapi": "3.1.0",', 'openapi.json'],
    'a list' => ["- 1\n- 2\n", 'openapi.yaml'],
    'no version' => ["paths: {}\n", 'openapi.yaml'],
    'cut off at the probe limit' => ["openapi: 3.1.0\npaths: {}\n#" . str_repeat('x', RepositoryProbe::MAX_BYTES), 'openapi.yaml'],
]);

test('a spec built to multiply its refs stops early', function () {
    $headers = array_fill_keys(array_map(fn(int $index): string => "X-H{$index}", range(1, 100)), ['schema' => ['type' => 'string']]);
    $operation = ['responses' => array_fill_keys(array_map(strval(...), range(200, 299)), ['$ref' => '#/components/responses/Big'])];
    $document = [
        'openapi' => '3.1.0',
        'components' => ['responses' => ['Big' => ['description' => 'big', 'headers' => $headers]], 'pathItems' => ['Item' => array_fill_keys(['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'], $operation)]],
        'paths' => array_fill_keys(array_map(fn(int $index): string => "/p{$index}", range(1, 500)), ['$ref' => '#/components/pathItems/Item']),
    ];
    $started = microtime(true);

    expect(OpenApiHeaders::read((string) json_encode($document), 'openapi.json'))->toBeNull()
        ->and(microtime(true) - $started)->toBeLessThan(5.0);
});

test('a ref that loops is skipped', function () {
    $spec = "openapi: 3.1.0\ncomponents:\n  parameters:\n    A:\n      \$ref: '#/components/parameters/B'\n    B:\n      \$ref: '#/components/parameters/A'\npaths:\n  /users:\n    get:\n      parameters:\n        - \$ref: '#/components/parameters/A'\n        - name: X-Ok\n          in: header\n";

    expect(OpenApiHeaders::read($spec, 'openapi.yaml'))->toBe([['path' => '/users', 'request' => ['x-ok'], 'response' => []]]);
});

test('a route reaches the endpoints its path can match', function (string $route, string $endpoint, bool $reaches) {
    expect(OpenApiHeaders::covers($route, $endpoint))->toBe($reaches);
})->with([
    'the same path' => ['/users/{id}', '/users/{id}', true],
    'other parameter names' => ['/users/{uid}', '/users/{id}', true],
    'a literal the parameter takes' => ['/users/me', '/users/{id}', true],
    'a parameter the literal takes' => ['/users/{id}', '/users/me', true],
    'a shorter route' => ['/users', '/users/{id}', false],
    'another literal' => ['/teams/{id}', '/users/{id}', false],
    'a catch-all at the root' => ['/{*rest}', '/users/{id}', true],
    'a catch-all under a prefix' => ['/billing/{*rest}', '/billing/invoices/{id}', true],
    'the prefix itself' => ['/billing/{*rest}', '/billing', false],
    'the prefix with its slash' => ['/billing/{*rest}', '/billing/', true],
]);

test('the probe reads the OpenAPI files a service names, and nothing else', function () {
    $facts = encoreOpenApiFixture();
    $service = "{\n    // the public API\n    \"name\": \"users\",\n    \"api\": {\"specs\": [{\"type\": \"openapi\", \"spec\": \"../secret.yaml\"}, {\"type\": \"graphql\", \"spec\": \"./schema.json\"}, {\"type\": \"openapi\", \"spec\": \"./openapi.yaml\"},]}\n}\n";
    $parsed = app(RepositoryProbe::class)->parse(implode("\n", array_map(fn(string $file, string $content): string => "@@file {$file} " . base64_encode($content), ['encore.service.json', '../secret.yaml', 'schema.json', 'other.yaml', 'openapi.yaml'], [$service, 'secret', '{}', 'other', 'spec'])) . "\n");

    expect($facts->has('openapi.yaml'))->toBeTrue()
        ->and($facts->has('notes.yaml'))->toBeFalse()
        ->and($parsed->file('openapi.yaml'))->toBe('spec')
        ->and($parsed->has('../secret.yaml'))->toBeFalse()
        ->and($parsed->has('schema.json'))->toBeFalse()
        ->and($parsed->has('other.yaml'))->toBeFalse();
});

test("the probe's shell reads escaped paths and skips links, dashes and parent folders", function () {
    $root = sys_get_temp_dir() . '/encore-openapi-' . bin2hex(random_bytes(4));
    $service = $root . '/users';
    File::ensureDirectoryExists($service . '/api');
    File::put($root . '/outside.yaml', 'outside');
    File::put($service . '/api/openapi.yaml', 'nested');
    File::put($service . '/real.yaml', 'real');
    File::put($service . '/-api.yaml', 'dash');
    symlink($service . '/real.yaml', $service . '/link.yaml');
    File::put($service . '/encore.service.json', '{"name": "users", "api": {"specs": [{"type": "openapi", "spec": "api\/openapi.yaml"}, {"type": "openapi", "spec": "./link.yaml"}, {"type": "openapi", "spec": "-api.yaml"}, {"type": "openapi", "spec": "../outside.yaml"}]}}');
    $facts = encoreOpenApiProbe($service);
    File::deleteDirectory($root);

    expect($facts->file('api/openapi.yaml'))->toBe('nested')
        ->and($facts->has('link.yaml'))->toBeFalse()
        ->and($facts->has('-api.yaml'))->toBeFalse()
        ->and($facts->has('../outside.yaml'))->toBeFalse();
});

test("a service's tooling keeps the headers its OpenAPI spec declares", function () {
    $tooling = ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), encoreOpenApiFixture());

    expect($tooling['encore']['headers'])->toBe([['path' => '/users/{id}', 'request' => ['x-tenant', 'x-api-key'], 'response' => ['x-request-cost', 'retry-after']]]);
});

test('a gateway allows the headers of the paths it routes, after its own', function () {
    $server = Server::factory()->create();
    encoreOpenApiUsers($server);
    $edge = encoreOpenApiEdge($server, ['allow_origins_without_credentials' => ['*'], 'allow_headers' => ['X-Own', 'X-Api-Key']]);

    expect(app(EncoreInfraConfig::class)->for($edge)['gateways']['edge']['cors'])->toBe([
        'allow_origins_without_credentials' => ['*'],
        'allow_headers' => ['X-Own', 'X-Api-Key', 'x-tenant'],
        'expose_headers' => ['x-request-cost'],
    ]);
});

test("a gateway matches a rewritten route by the service's own path", function () {
    $server = Server::factory()->create();
    encoreOpenApiUsers($server);
    $edge = encoreOpenApiEdge($server, routes: [['service' => 'users', 'path' => '/v1/users/{id}', 'service_path' => '/users/{id}']]);

    expect(app(EncoreInfraConfig::class)->for($edge)['gateways']['edge']['cors'])->toBe(['allow_headers' => ['x-tenant', 'x-api-key'], 'expose_headers' => ['x-request-cost']]);
});

test('a gateway that turns the automatic headers off gets only its own', function (array $cors, ?array $auto, ?array $expected) {
    $server = Server::factory()->create();
    encoreOpenApiUsers($server);

    expect(app(EncoreInfraConfig::class)->for(encoreOpenApiEdge($server, $cors, $auto))['gateways']['edge']['cors'] ?? null)->toBe($expected);
})->with([
    'both off' => [['allow_headers' => ['X-Own']], ['allow_headers' => false, 'expose_headers' => false], ['allow_headers' => ['X-Own']]],
    'request headers off' => [[], ['allow_headers' => false, 'expose_headers' => true], ['expose_headers' => ['x-request-cost']]],
    'response headers off' => [[], ['allow_headers' => true, 'expose_headers' => false], ['allow_headers' => ['x-tenant', 'x-api-key']]],
    'deployed before Coresmith read specs' => [[], null, null],
]);

test("a gateway's automatic header settings are kept, and checked", function () {
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'edge', 'cors' => ['auto_allow_headers' => false]])], complete: true);
    $refused = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'edge', 'cors' => ['auto_expose_headers' => 'no']])], complete: true);
    $checks = fn(RepositoryFacts $facts): array => array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));
    $gateway = ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['gateway'];

    expect($gateway['settings'])->toBe([])
        ->and($gateway['auto'])->toBe(['allow_headers' => false, 'expose_headers' => true])
        ->and($checks($facts))->toBe([])
        ->and($checks($refused))->toBe([['field' => 'framework', 'reason' => "encore.gateway.json sets auto_expose_headers under cors to something Encore doesn't take.", 'fix' => 'Set it to true or false.']]);
});

test("a spec Coresmith can't read says so when the service deploys", function (array $files) {
    expect(encoreOpenApiNotes(['./openapi.yaml'], $files))->toContain(encoreOpenApiNote('openapi.yaml'));
})->with([
    'missing' => [[]],
    'Swagger 2.0' => [['openapi.yaml' => "swagger: '2.0'\n"]],
]);

test('a spec path Coresmith refuses says how to name it', function (string $spec) {
    expect(encoreOpenApiNotes([$spec]))->toContain("encore: Coresmith reads an OpenAPI spec only from a .yaml, .yml or .json file inside the service's folder, with letters, digits, dots, dashes, underscores and slashes in its path, so it skipped {$spec}. Rename or move it, or list its headers in the gateway's allow_headers and expose_headers.")
        ->not->toContain(encoreOpenApiNote($spec));
})->with([
    'a space' => ['open api.yaml'],
    'a parent folder' => ['../openapi.yaml'],
    'a leading dash' => ['-api.yaml'],
    'another kind of file' => ['openapi.txt'],
]);
