<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Stacks\GoTooling;

function encoreCodelessFacts(array $gateway): RepositoryFacts
{
    return new RepositoryFacts(['encore.gateway.json' => (string) json_encode($gateway)], complete: true);
}

function encoreCodelessTooling(RepositoryFacts $facts): array
{
    return ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts);
}

function encoreCodelessBlockers(RepositoryFacts $facts): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));
}

test('a folder with only encore.gateway.json is an Encore gateway whose program Coresmith writes', function () {
    $facts = encoreCodelessFacts(['name' => 'api', 'expose' => [['service' => 'users', 'path' => '/users/{id}']], 'csrf' => ['trusted_origins' => ['https://partner.example.com']]]);
    $tooling = encoreCodelessTooling($facts);

    expect(ApplicationType::Go->language()->detect($facts))->toMatchArray(['type' => 'go', 'framework' => 'encore', 'sources' => ['type' => 'From encore.gateway.json', 'framework' => 'encore.gateway.json declares a gateway with no code of its own']])
        ->and($tooling)->toMatchArray(['mains' => ['.' => 'api'], 'web' => '.'])
        ->and($tooling['encore'])->toMatchArray([
            'service' => 'api',
            'generated' => true,
            'gateway' => ['routes' => [['service' => 'users', 'path' => '/users/{id}']], 'settings' => ['csrf' => ['trusted_origins' => ['https://partner.example.com']]]],
        ])
        ->and(encoreCodelessBlockers($facts))->toBe([]);
});

test('a gateway with no code gets a module and program Coresmith writes, pinned to the SDK it was proved with, and builds as a gateway', function () {
    $tooling = encoreCodelessTooling(encoreCodelessFacts(['name' => 'api']));
    $stack = new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'default', 'latest', true)], languageTooling: $tooling);
    $application = new Application(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'api', 'go_version' => '1.27.4', 'stack' => ['language_tooling' => $tooling]]);
    $go = 'GOTOOLCHAIN=local /opt/asdf-data/installs/go/1.27.4/bin/go';
    $module = "module coresmith.gateway/api\n\ngo 1.27\n\nrequire sdk.encore.dev/v2 v2.0.6\n";
    $program = "package main\n\nimport (\n\t\"log\"\n\n\t\"sdk.encore.dev/v2/gateway\"\n)\n\nfunc main() {\n\tif err := gateway.Serve(); err != nil {\n\t\tlog.Fatal(err)\n\t}\n}\n";

    expect(ApplicationType::Go->language()->install($application, $stack))->toBe([
        'printf %s ' . escapeshellarg($module) . ' > go.mod',
        'printf %s ' . escapeshellarg($program) . ' > main.go',
        "{$go} mod tidy",
    ])->and(ApplicationType::Go->language()->build($application, $stack))->toBe(["{$go} build -tags encore_gateway -trimpath -o .coresmith/bin/api '.'"]);
});

test('an encore.gateway.json Coresmith cannot run is refused before the build, saying what to change', function (array $gateway, string $reason, string $fix) {
    expect(encoreCodelessBlockers(encoreCodelessFacts($gateway)))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'no name' => [
        ['expose' => []],
        "encore.gateway.json doesn't give the gateway a name Coresmith can use.",
        'Give it a "name" of lowercase letters, digits and dashes that starts with a letter, like "api".',
    ],
    'a name Encore refuses' => [
        ['name' => 'API Gateway'],
        "encore.gateway.json doesn't give the gateway a name Coresmith can use.",
        'Give it a "name" of lowercase letters, digits and dashes that starts with a letter, like "api".',
    ],
    'the old default flag' => [
        ['name' => 'api', 'default' => true],
        "encore.gateway.json has default, which isn't one of Encore's gateway settings.",
        'Remove it, or correct its name.',
    ],
    'gRPC' => [
        ['name' => 'api', 'expose' => [['service' => 'shop', 'grpc' => ['shop.v1.ProductService']]]],
        'encore.gateway.json routes gRPC through the gateway api, and Coresmith routes only HTTP paths through Encore gateways.',
        'Remove the grpc rule, and reach the gRPC service at its own address.',
    ],
]);

test('a folder with neither go.mod nor encore.gateway.json is still not a Go app', function () {
    expect(ApplicationType::Go->language()->detect(new RepositoryFacts(['README.md' => "hi\n"], complete: true)))->toBeNull()
        ->and(GoTooling::fromArray(encoreCodelessTooling(encoreCodelessFacts(['name' => 'api'])))?->encore['generated'])->toBeTrue();
});
