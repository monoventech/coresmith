<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Events\DeploymentSucceeded;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\EncoreServices;
use App\Services\Deployment\ManagedEnvironment;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use Illuminate\Support\Facades\Queue;
use App\Services\Runtime\RepositoryProbe;

function encoreFrontendsFacts(array $frontend, array $package = ['scripts' => ['build' => 'vite build'], 'dependencies' => ['react' => '^19.2.0'], 'devDependencies' => ['vite' => '^7.3.0']]): RepositoryFacts
{
    return new RepositoryFacts(['package.json' => (string) json_encode($package), 'encore.frontend.json' => (string) json_encode($frontend)], lockfiles: ['package-lock.json'], complete: true);
}

function encoreFrontendsApp(Server $server, array $frontend = ['name' => 'web', 'gateways' => ['api']], array $attributes = []): Application
{
    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Js, 'framework' => 'react', 'js_runtime' => 'node', 'web_directory' => '/dist', 'slug' => 'web', 'name' => 'web', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => 'web', 'domain' => 'web.example.com', 'current_release' => '20261228-120000', 'env_variables' => null, 'stack' => ['language_tooling' => ['encore_frontend' => $frontend]], ...$attributes]);
}

function encoreFrontendsGateway(Server $server, string $name = 'api', array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => $name], 'web' => '.', 'encore' => ['service' => $name, 'gateway' => ['routes' => [], 'settings' => [], 'auto' => ['allow_headers' => true, 'expose_headers' => true]]]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => $name, 'name' => $name, 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => $name, 'domain' => "{$name}.example.com", 'current_release' => '20261228-120000', 'env_variables' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreFrontendsBlockers(Application $choice, RepositoryFacts $facts): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Js->language()->checks($choice, 'react', $facts, 'x86_64'));
}

test('a Vite app with encore.frontend.json is an Encore frontend, and its tooling keeps its name and the gateways it calls', function () {
    $facts = encoreFrontendsFacts(['name' => 'web', 'lang' => 'typescript', 'gateways' => ['api', 'edge-api'], 'build' => ['script' => 'build', 'output' => 'dist'], 'not_found' => ['file' => 'index.html']]);
    $choice = new Application(['type' => ApplicationType::Js, 'framework' => 'react', 'js_runtime' => 'node', 'web_directory' => '/dist']);

    expect(ApplicationType::Js->language()->tooling($choice, $facts))->toBe(['encore_frontend' => ['name' => 'web', 'gateways' => ['api', 'edge-api']]])
        ->and(encoreFrontendsBlockers($choice, $facts))->toBe([])
        ->and(ApplicationType::Js->language()->tooling($choice, new RepositoryFacts(['package.json' => '{"scripts": {"build": "vite build"}}'], complete: true)))->toBe([]);
});

test('what an Encore frontend asks for that Coresmith can not do is refused, saying what to change', function (array $frontend, string $web, string $field, string $reason, string $fix) {
    $choice = new Application(['type' => ApplicationType::Js, 'framework' => 'react', 'js_runtime' => 'node', 'web_directory' => $web]);

    expect(encoreFrontendsBlockers($choice, encoreFrontendsFacts($frontend)))->toBe([['field' => $field, 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'a name Encore refuses' => [['name' => 'Web_App', 'gateways' => []], '/dist', 'repository', "encore.frontend.json names the frontend Web_App, which Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter, like web-app.'],
    'a build command' => [['name' => 'web', 'build' => ['cmd' => ['npx', 'vite', 'build']]], '/dist', 'repository', 'encore.frontend.json builds the frontend with a command, and Coresmith builds a frontend with a package.json script.', 'Put the command in the build script in package.json, then remove "cmd" from the build section of encore.frontend.json.'],
    'a web root away from the build output' => [['name' => 'web', 'build' => ['output' => 'public']], '/dist', 'web_directory', 'encore.frontend.json builds the frontend into public, so the web root /dist would be empty.', 'Set the web root to /public.'],
    'redirects' => [['name' => 'web', 'redirects' => [['src' => '/blog/{slug}', 'dst' => '/posts/{slug}']]], '/dist', 'repository', "encore.frontend.json sets redirects, and Coresmith doesn't serve a frontend's redirects yet.", 'Remove redirects, or deploy this frontend with Encore.'],
    'a not found page other than index.html' => [['name' => 'web', 'not_found' => ['file' => '404.html']], '/dist', 'repository', "encore.frontend.json sets not_found to 404.html, and Coresmith serves index.html for a frontend's unknown paths.", 'Remove not_found, or set its file to index.html.'],
]);

test("the build gets each gateway's address under Encore's names and every bundler's prefix", function () {
    $server = Server::factory()->create();
    encoreFrontendsGateway($server);
    encoreFrontendsGateway($server, 'edge-api', ['domain' => 'edge.example.com']);
    $frontend = encoreFrontendsApp($server, ['name' => 'web', 'gateways' => ['api', 'edge-api']]);

    expect(app(ManagedEnvironment::class)->values($frontend))->toMatchArray([
        'ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'VITE_ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'NEXT_PUBLIC_ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'PUBLIC_ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'NUXT_PUBLIC_ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'VUE_APP_ENCORE_GATEWAY_URL_API' => 'https://api.example.com',
        'ENCORE_GATEWAY_URL_EDGE_API' => 'https://edge.example.com',
        'VITE_ENCORE_GATEWAY_URL_EDGE_API' => 'https://edge.example.com',
    ]);
});

test("a frontend whose gateway Coresmith can't find, or can't reach from a browser, is refused at deploy", function () {
    $server = Server::factory()->create();
    $frontend = encoreFrontendsApp($server);
    $facts = encoreFrontendsFacts(['name' => 'web', 'gateways' => ['api']]);

    expect(encoreFrontendsBlockers($frontend, $facts))->toBe([['field' => 'repository', 'reason' => 'encore.frontend.json lists the gateway api, and no app on this team from this repository hosts it.', 'fix' => 'Add the service that hosts api as an app, with Folder set to its folder, then deploy again.']]);

    encoreFrontendsGateway($server, attributes: ['domain' => null]);

    expect(encoreFrontendsBlockers($frontend, $facts))->toBe([['field' => 'repository', 'reason' => "encore.frontend.json lists the gateway api, which has no domain, so the frontend's pages can't reach it from a browser.", 'fix' => 'Give api a domain, then deploy the frontend again.']]);
});

test("a gateway lets in its frontends' origins with credentials, and a service that looks up a frontend gets its address", function () {
    $server = Server::factory()->create();
    $gateway = encoreFrontendsGateway($server);
    encoreFrontendsApp($server, attributes: ['additional_domains' => ['www.example.com']]);
    encoreFrontendsApp($server, ['name' => 'admin', 'gateways' => []], ['slug' => 'admin', 'name' => 'admin', 'directory' => 'admin', 'domain' => 'admin.example.com']);
    $users = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => 'users', 'current_release' => '20261228-120000', 'env_variables' => null, 'stack' => ['language_tooling' => ['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users', 'frontends' => ['web']]]]]);

    expect(app(EncoreInfraConfig::class)->for($gateway)['gateways']['api']['cors']['allow_origins_with_credentials'] ?? null)->toBe(['https://web.example.com', 'https://www.example.com'])
        ->and(app(EncoreInfraConfig::class)->for($users)['frontends'] ?? null)->toBe(['web' => ['origins' => ['https://web.example.com', 'https://www.example.com']]]);
});

test("a service's frontend lookups are kept from its code, and one Coresmith can't answer is refused at deploy", function () {
    $server = Server::factory()->create();
    $users = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => 'users', 'current_release' => null, 'env_variables' => null]);
    $content = "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n\t\"sdk.encore.dev/v2/env\"\n)\n\nvar reset = env.Frontend(\"web\").URL.JoinPath(\"reset\")\n\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n";
    $lines = [];

    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
            $lines[] = [$index + 1, trim($line)];
        }
    }

    $facts = new RepositoryFacts(['go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}'], markers: ['go.sum'], complete: true, goLines: ['main.go' => $lines]);
    $blockers = fn(): array => array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks($users->fresh(), 'encore', $facts, 'x86_64'));

    expect(ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['frontends'])->toBe(['web'])
        ->and($blockers())->toBe([['field' => 'framework', 'reason' => 'This service looks up the frontend web, and no app on this team from this repository is that frontend.', 'fix' => 'Add the frontend as an app, with Folder set to its folder, then deploy again.']]);

    encoreFrontendsApp($server, attributes: ['domain' => null]);

    expect($blockers())->toBe([['field' => 'framework', 'reason' => 'This service looks up the frontend web, which has no domain.', 'fix' => 'Give web a domain, then deploy this service again.']]);
});

test('a plain Vite site with encore.frontend.json is a frontend too, held to the same rules', function () {
    $facts = encoreFrontendsFacts(['name' => 'web', 'gateways' => ['api'], 'build' => ['output' => 'public']], ['scripts' => ['build' => 'vite build'], 'devDependencies' => ['vite' => '^7.3.0']]);
    $choice = new Application(['type' => ApplicationType::Static, 'web_directory' => '/dist']);

    expect(ApplicationType::Static->language()->tooling($choice, $facts))->toBe(['encore_frontend' => ['name' => 'web', 'gateways' => ['api']]])
        ->and(array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Static->language()->checks($choice, '', $facts, 'x86_64')))->toBe([['field' => 'web_directory', 'reason' => 'encore.frontend.json builds the frontend into public, so the web root /dist would be empty.', 'fix' => 'Set the web root to /public.']]);
});

test("a frontend's domain change and its deploys refresh the services that look it up and the gateways it lists, and nothing else", function () {
    Queue::fake();
    $server = Server::factory()->create();
    $gateway = encoreFrontendsGateway($server);
    $other = encoreFrontendsGateway($server, 'admin-api', ['domain' => 'admin-api.example.com']);
    $looker = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => 'users', 'current_release' => '20261228-120000', 'env_variables' => null, 'stack' => ['language_tooling' => ['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users', 'frontends' => ['web']]]]]);
    $frontend = encoreFrontendsApp($server);

    $frontend->update(['domain' => 'shop.example.com']);

    Queue::assertPushed(RefreshEncoreCallers::class, fn(RefreshEncoreCallers $job): bool => $job->target->is($frontend));

    (new RefreshEncoreCallers($frontend))->handle(app(EncoreServices::class));
    event(new DeploymentSucceeded(Deployment::factory()->for($frontend)->create()));

    Queue::assertPushed(RefreshEncoreConfig::class, 2);
    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($gateway));
    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($looker));
    Queue::assertNotPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($other));
    Queue::assertPushed(RefreshEncoreCallers::class, 2);
});
