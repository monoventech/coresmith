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
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

function encoreOpenApiFixture(): RepositoryFacts
{
    $probe = app(RepositoryProbe::class);

    return $probe->parse(Process::env([RepositoryProbe::DIRECTORY_VARIABLE => base_path('tests/Fixtures/repositories/encore-openapi')])->input($probe->script())->run('bash -s')->output());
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

function encoreOpenApiEdge(Server $server, array $cors = []): Application
{
    return encoreOpenApiApp($server, 'edge', ['gateway' => ['routes' => [['service' => 'users', 'path' => '/users/{id}']], 'settings' => $cors === [] ? [] : ['cors' => $cors]]], ['domain' => 'edge.example.com', 'base_port' => 4430]);
}

function encoreOpenApiUsers(Server $server): Application
{
    return encoreOpenApiApp($server, 'users', ['headers' => [
        ['path' => '/users/{id}', 'request' => ['x-tenant', 'x-api-key'], 'response' => ['x-request-cost']],
        ['path' => '/internal/reindex', 'request' => ['x-admin'], 'response' => ['x-queued']],
    ]], ['base_port' => 4440]);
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
]);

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
    $service = (string) json_encode(['name' => 'users', 'api' => ['specs' => [['type' => 'openapi', 'spec' => '../secret.yaml'], ['type' => 'graphql', 'spec' => './schema.json'], ['type' => 'openapi', 'spec' => './openapi.yaml']]]]);
    $parsed = app(RepositoryProbe::class)->parse(implode("\n", array_map(fn(string $file, string $content): string => "@@file {$file} " . base64_encode($content), ['encore.service.json', '../secret.yaml', 'schema.json', 'other.yaml', 'openapi.yaml'], [$service, 'secret', '{}', 'other', 'spec'])) . "\n");

    expect($facts->has('openapi.yaml'))->toBeTrue()
        ->and($facts->has('notes.yaml'))->toBeFalse()
        ->and($parsed->file('openapi.yaml'))->toBe('spec')
        ->and($parsed->has('../secret.yaml'))->toBeFalse()
        ->and($parsed->has('schema.json'))->toBeFalse()
        ->and($parsed->has('other.yaml'))->toBeFalse();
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

test('a gateway that turns the automatic headers off gets only its own', function (array $cors, array $expected) {
    $server = Server::factory()->create();
    encoreOpenApiUsers($server);

    expect(app(EncoreInfraConfig::class)->for(encoreOpenApiEdge($server, $cors))['gateways']['edge']['cors'] ?? null)->toBe($expected);
})->with([
    'both off' => [['auto_allow_headers' => false, 'auto_expose_headers' => false, 'allow_headers' => ['X-Own']], ['allow_headers' => ['X-Own']]],
    'request headers off' => [['auto_allow_headers' => false], ['expose_headers' => ['x-request-cost']]],
    'response headers off' => [['auto_expose_headers' => false], ['allow_headers' => ['x-tenant', 'x-api-key']]],
    'both on' => [['auto_allow_headers' => true, 'auto_expose_headers' => true], ['allow_headers' => ['x-tenant', 'x-api-key'], 'expose_headers' => ['x-request-cost']]],
]);

test("a gateway's automatic header settings are kept, and checked", function () {
    $facts = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'edge', 'cors' => ['auto_allow_headers' => false]])], complete: true);
    $refused = new RepositoryFacts(['encore.gateway.json' => (string) json_encode(['name' => 'edge', 'cors' => ['auto_expose_headers' => 'no']])], complete: true);
    $checks = fn(RepositoryFacts $facts): array => array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));

    expect(ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['gateway']['settings'])->toBe(['cors' => ['auto_allow_headers' => false]])
        ->and($checks($facts))->toBe([])
        ->and($checks($refused))->toBe([['field' => 'framework', 'reason' => "encore.gateway.json sets auto_expose_headers under cors to something Encore doesn't take.", 'fix' => 'Set it to true or false.']]);
});

test("a spec Coresmith can't read says so when the service deploys", function (string $spec, array $files) {
    $server = Server::factory()->create();
    $users = encoreOpenApiApp($server, 'users');
    $facts = new RepositoryFacts([
        'go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'encore.service.json' => (string) json_encode(['name' => 'users', 'api' => ['specs' => [['type' => 'openapi', 'spec' => $spec]]]]),
        ...$files,
    ], complete: true);
    $name = str_starts_with($spec, './') ? substr($spec, 2) : $spec;

    expect(ApplicationType::Go->language()->deployNotes($users, $facts))->toContain("encore: Coresmith couldn't read {$name} as an OpenAPI 3 document, so gateways won't allow the headers it declares. Check that the file is there, in YAML or JSON and under 256 KB, or list its headers in the gateway's allow_headers and expose_headers.");
})->with([
    'missing' => ['./openapi.yaml', []],
    'Swagger 2.0' => ['./openapi.yaml', ['openapi.yaml' => "swagger: '2.0'\n"]],
    'a path Coresmith refuses' => ['./open api.yaml', []],
    'a path outside the folder' => ['../openapi.yaml', []],
]);
