<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Detection\Blocker;
use App\Services\Runtime\NativeGoTools;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\RuntimeDetector;
use App\Services\Runtime\Stack;
use App\Stacks\EncoreGateway;
use App\Stacks\GoTooling;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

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
            'gateway' => ['routes' => [['service' => 'users', 'path' => '/users/{id}']], 'settings' => ['csrf' => ['trusted_origins' => ['https://partner.example.com']]], 'auto' => ['allow_headers' => true, 'expose_headers' => true]],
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
    $install = ApplicationType::Go->language()->install($application, $stack);

    expect(array_slice($install, 1))->toBe([
        'printf %s ' . escapeshellarg($module) . ' > go.mod',
        'printf %s ' . escapeshellarg($program) . ' > main.go',
        "GOWORK=off {$go} mod tidy",
    ])->and(ApplicationType::Go->language()->build($application, $stack))->toBe(["GOWORK=off {$go} build -tags encore_gateway -trimpath -o .coresmith/bin/api '.'"]);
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

function encoreCodelessGuard(array $files): ProcessResult
{
    $directory = sys_get_temp_dir() . '/encore-codeless-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($directory);

    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname($directory . '/' . $path));
        File::put($directory . '/' . $path, $content);
    }

    $tooling = encoreCodelessTooling(encoreCodelessFacts(['name' => 'api']));
    $stack = new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'default', 'latest', true)], languageTooling: $tooling);
    $guard = ApplicationType::Go->language()->install(new Application(['type' => ApplicationType::Go, 'framework' => 'encore', 'stack' => ['language_tooling' => $tooling]]), $stack)[0];

    $result = Process::path($directory)->run(['bash', '-c', $guard]);
    File::deleteDirectory($directory);

    return $result;
}

test('the program is written only into a folder that has no Go code of its own, and a retry finds its own file', function () {
    $program = "package main\n\nimport (\n\t\"log\"\n\n\t\"sdk.encore.dev/v2/gateway\"\n)\n\nfunc main() {\n\tif err := gateway.Serve(); err != nil {\n\t\tlog.Fatal(err)\n\t}\n}\n";

    expect(encoreCodelessGuard(['encore.gateway.json' => '{"name": "api"}'])->successful())->toBeTrue()
        ->and(encoreCodelessGuard(['encore.gateway.json' => '{"name": "api"}', 'main.go' => $program])->successful())->toBeTrue()
        ->and(encoreCodelessGuard(['encore.gateway.json' => '{"name": "api"}', 'main.go' => "package main\n\nfunc main() {}\n"])->errorOutput())->toContain('The folder with encore.gateway.json also has Go code, which would clash with the program Coresmith writes for the gateway. Move encore.gateway.json to a folder with no Go code, or host the gateway in a service.')
        ->and(encoreCodelessGuard(['encore.gateway.json' => '{"name": "api"}', 'internal/auth.go' => "package auth\n"])->successful())->toBeFalse()
        ->and(encoreCodelessGuard(['encore.gateway.json' => '{"name": "api"}', 'users/go.mod' => "module users\n", 'users/main.go' => "package main\n", 'testdata/fixture.go' => "package fixture\n"])->successful())->toBeTrue();
});

test("a gateway with no code needs the Go that Encore's SDK release needs, and the compiler it links with", function () {
    $requirement = app(RuntimeDetector::class)->detect(new Application(['type' => ApplicationType::Go]), encoreCodelessFacts(['name' => 'api']))->requirements['go'] ?? null;
    $directory = sys_get_temp_dir() . '/encore-codeless-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($directory);
    File::put($directory . '/encore.gateway.json', '{"name": "api"}');

    $found = trim(Process::run(['bash', '-c', app(NativeGoTools::class)->find($directory)])->output());
    File::deleteDirectory($directory);

    expect($requirement?->constraint)->toBe('>=1.27.4')
        ->and($requirement?->source)->toBe('encore.gateway.json')
        ->and($found)->toBe('sdk.encore.dev/v2');
});

test('the probe reads encore.gateway.json from a real folder', function () {
    $directory = base_path('tests/Fixtures/repositories/encore-gateway');
    $facts = app(RepositoryProbe::class)->parse(Process::env([RepositoryProbe::DIRECTORY_VARIABLE => $directory])->input(app(RepositoryProbe::class)->script())->run('bash -s')->output());

    expect(ApplicationType::Go->language()->detect($facts)['framework'] ?? null)->toBe('encore')
        ->and(encoreCodelessTooling($facts)['encore']['gateway']['routes'])->toBe([['service' => 'users', 'path' => '/users/{id}']]);
});

test('a Go module with encore.gateway.json beside it is not a gateway with no code', function () {
    $facts = new RepositoryFacts(['go.mod' => "module api\n\ngo 1.27.0\n", 'encore.gateway.json' => '{"name": "api"}'], complete: true);

    expect(EncoreGateway::from($facts)->codeless())->toBeFalse();
});

test('an empty or broken encore.gateway.json is still claimed, and refused for its name', function (string $content) {
    $facts = new RepositoryFacts(['encore.gateway.json' => $content], complete: true);

    expect(ApplicationType::Go->language()->detect($facts)['framework'] ?? null)->toBe('encore')
        ->and(encoreCodelessBlockers($facts)[0]['reason'] ?? null)->toBe("encore.gateway.json doesn't give the gateway a name Coresmith can use.");
})->with(['empty' => ['{}'], 'broken' => ['{"name": "api",']]);

test('a gateway with no code runs only as an Encore app', function () {
    $blockers = array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'net-http']), 'net-http', encoreCodelessFacts(['name' => 'api']), 'x86_64'));

    expect($blockers)->toBe([['field' => 'framework', 'reason' => 'encore.gateway.json declares a gateway with no code of its own, which Coresmith runs only as an Encore app.', 'fix' => 'Set Framework to Encore.']]);
});

test('a gateway with no code is checked when it deploys, and its notes name its file and call it a gateway', function () {
    $server = Server::factory()->create();
    $tooling = encoreCodelessTooling(encoreCodelessFacts(['name' => 'api']));
    $api = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'api', 'name' => 'api', 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => 'gateway', 'domain' => 'api.example.com', 'base_port' => 8000, 'current_release' => '20261228-020000', 'stack' => ['language_tooling' => $tooling]]);
    $facts = encoreCodelessFacts(['name' => 'api', 'expose' => [['service' => 'users', 'path' => '/users/{id}']]]);

    expect(array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks($api, 'encore', $facts, 'x86_64')))->toBe([[
        'field' => 'framework',
        'reason' => 'The gateway routes /users/{id} to users, and no app on this team is the users service from this repository.',
        'fix' => 'Add users as an app from this repository, with Folder set to its folder, then deploy again.',
    ]])->and(ApplicationType::Go->language()->deployNotes($api, encoreCodelessFacts(['name' => 'api'])))->toBe([
        "encore: the gateway api has no routes yet, so it answers every request with 404. Expose paths on it in encore.gateway.json or in its services' encore.service.json.",
        "encore: other apps on this server can't open port 8000. Reach this gateway at api.example.com, or test it on the server with sudo.",
    ]);
});

test('a deploy the guard stops gives its reason', function () {
    $clash = 'The folder with encore.gateway.json also has Go code, which would clash with the program Coresmith writes for the gateway. Move encore.gateway.json to a folder with no Go code, or host the gateway in a service.';
    $stack = new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'default', 'latest', true)]);

    expect(ApplicationType::Go->language()->explain(DeploymentPhases::DEPENDENCIES, "{$clash}\n", $stack))->toBe($clash)
        ->and(ApplicationType::Go->language()->explain(DeploymentPhases::BUILD, "{$clash}\n", $stack))->toBeNull();
});

test("a gateway file in a service's folder says the gateway doesn't run", function () {
    $server = Server::factory()->create();
    $users = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'directory' => 'users', 'base_port' => 8010, 'current_release' => '20261228-030000']);
    $facts = new RepositoryFacts(['go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}', 'encore.gateway.json' => '{"name": "api"}'], complete: true);
    $note = "encore: the gateway api in encore.gateway.json doesn't run, because Coresmith deploys this folder as the users service. Move encore.gateway.json to a folder of its own, then add that folder as an app.";

    expect(ApplicationType::Go->language()->deployNotes($users, $facts))->toContain($note)
        ->and(ApplicationType::Go->language()->deployNotes($users, new RepositoryFacts(['go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}'], complete: true)))->not->toContain($note);
});
