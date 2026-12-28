<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Events\DeploymentSucceeded;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\EncoreServices;
use App\Services\Deployment\ManagedEnvironment;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use Illuminate\Support\Facades\Queue;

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

    expect(ApplicationType::Js->language()->tooling($choice, $facts))->toBe(['encore_frontend' => ['name' => 'web', 'gateways' => ['api', 'edge-api'], 'fallback' => 'index']])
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
    'a not found page other than index.html' => [['name' => 'web', 'not_found' => ['file' => '404.html']], '/dist', 'repository', "encore.frontend.json sets not_found in a way Coresmith doesn't serve yet.", 'Remove not_found to get Encore\'s default, or set it to {"file": "index.html"}.'],
    'not found as a string' => [['name' => 'web', 'not_found' => 'index.html'], '/dist', 'repository', "encore.frontend.json sets not_found in a way Coresmith doesn't serve yet.", 'Remove not_found to get Encore\'s default, or set it to {"file": "index.html"}.'],
    'a missing name' => [['gateways' => []], '/dist', 'repository', "encore.frontend.json doesn't name the frontend.", 'Add "name" to encore.frontend.json, using lowercase letters, digits and dashes, starting with a letter, like web.'],
    'files left out of the build' => [['name' => 'web', 'build' => ['exclude' => ['/**/*.map']]], '/dist', 'repository', "encore.frontend.json sets build.exclude, and Coresmith doesn't follow it yet.", 'Remove build.exclude, or deploy this frontend with Encore.'],
    'a build hook' => [['name' => 'web', 'build' => ['before' => 'bun run generate']], '/dist', 'repository', "encore.frontend.json sets build.before, and Coresmith doesn't follow it yet.", 'Remove build.before, or deploy this frontend with Encore.'],
    'an output outside the folder' => [['name' => 'web', 'build' => ['output' => '../dist']], '/dist', 'repository', 'encore.frontend.json builds the frontend outside its folder.', 'Set build.output to a folder inside the frontend\'s folder, like dist.'],
    'a gateway named in a way Encore refuses' => [['name' => 'web', 'gateways' => ['API']], '/dist', 'repository', "encore.frontend.json lists the gateway API, which isn't a name Encore accepts.", 'Name each gateway in gateways by its name, like "api".'],
    'a gateway given as an object' => [['name' => 'web', 'gateways' => [['name' => 'api']]], '/dist', 'repository', 'encore.frontend.json lists a gateway that isn\'t a name, and Coresmith reads gateways only by name.', 'Name each gateway in gateways by its name, like "api".'],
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

    expect(encoreFrontendsBlockers($frontend, $facts))->toBe([['field' => 'repository', 'reason' => "encore.frontend.json lists the gateway api, which has no domain a browser can open, so the frontend's pages can't reach it.", 'fix' => 'Give api a domain that isn\'t a wildcard, then deploy the frontend again.']]);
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

    expect(ApplicationType::Static->language()->tooling($choice, $facts))->toBe(['encore_frontend' => ['name' => 'web', 'gateways' => ['api'], 'fallback' => 'encore']])
        ->and(array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Static->language()->checks($choice, '', $facts, 'x86_64')))->toBe([['field' => 'web_directory', 'reason' => 'encore.frontend.json builds the frontend into public, so the web root /dist would be empty.', 'fix' => 'Set the web root to /public.']]);
});

test("a frontend's domain change and its deploys refresh the services that look it up and its repository's gateways, and nothing else", function () {
    Queue::fake();
    $server = Server::factory()->create();
    $gateway = encoreFrontendsGateway($server);
    $other = encoreFrontendsGateway($server, 'admin-api', ['domain' => 'admin-api.example.com', 'repository_url' => 'https://github.com/acme/blog.git']);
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

test('a service whose frontend lost its domain or went away gets an address that answers nothing, not a crash', function () {
    $server = Server::factory()->create();
    $frontend = encoreFrontendsApp($server, attributes: ['domain' => null]);
    $users = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => 'users', 'current_release' => '20261228-120000', 'env_variables' => null, 'stack' => ['language_tooling' => ['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users', 'frontends' => ['web']]]]]);

    expect(app(EncoreInfraConfig::class)->for($users)['frontends'] ?? null)->toBe(['web' => ['origins' => [EncoreServices::UNREACHABLE]]]);

    Queue::fake();
    $frontend->delete();

    Queue::assertPushed(RefreshEncoreCallers::class, fn(RefreshEncoreCallers $job): bool => $job->target->is($frontend));
    expect(app(EncoreInfraConfig::class)->for($users)['frontends'] ?? null)->toBe(['web' => ['origins' => [EncoreServices::UNREACHABLE]]]);
});

test("a gateway trusts only its own frontends: not another branch's, repository's or team's, nor one that hasn't deployed", function () {
    $server = Server::factory()->create();
    $gateway = encoreFrontendsGateway($server);
    encoreFrontendsGateway($server, attributes: ['slug' => 'api-staging', 'name' => 'api staging', 'repository_branch' => 'staging', 'domain' => 'api.staging.example.com']);
    encoreFrontendsApp($server);
    encoreFrontendsApp($server, attributes: ['slug' => 'web-staging', 'name' => 'web staging', 'repository_branch' => 'staging', 'domain' => 'web.staging.example.com']);
    encoreFrontendsApp($server, attributes: ['slug' => 'blog', 'name' => 'blog', 'repository_url' => 'https://github.com/acme/blog.git', 'domain' => 'blog.example.com']);
    encoreFrontendsApp($server, attributes: ['slug' => 'new', 'name' => 'new', 'current_release' => null, 'domain' => 'new.example.com']);
    encoreFrontendsApp(Server::factory()->create(), attributes: ['domain' => 'other-team.example.com']);

    expect(app(EncoreInfraConfig::class)->for($gateway)['gateways']['api']['cors']['allow_origins_with_credentials'] ?? null)->toBe(['https://web.example.com']);
});

test("a gateway address an app's example settings or its own settings leave empty or local doesn't reach the build", function () {
    $server = Server::factory()->create();
    encoreFrontendsGateway($server);
    $facts = new RepositoryFacts(['package.json' => '{}', '.env.example' => "VITE_ENCORE_GATEWAY_URL_API=http://api.localhost:4000\nVITE_TITLE=Shop\n"], complete: true);

    expect(app(StartingEnvironment::class)->variables($facts, ApplicationType::Js, 'react', 'web.example.com'))->not->toHaveKey('VITE_ENCORE_GATEWAY_URL_API')
        ->and(app(ManagedEnvironment::class)->values(encoreFrontendsApp($server, attributes: ['env_variables' => "VITE_ENCORE_GATEWAY_URL_API=\nNEXT_PUBLIC_ENCORE_GATEWAY_URL_API=http://127.0.0.1:4000\nPUBLIC_ENCORE_GATEWAY_URL_API=https://api.example.org\n"])))->toMatchArray(['VITE_ENCORE_GATEWAY_URL_API' => 'https://api.example.com', 'NEXT_PUBLIC_ENCORE_GATEWAY_URL_API' => 'https://api.example.com'])
        ->not->toHaveKey('PUBLIC_ENCORE_GATEWAY_URL_API');
});

test('a frontend is served as Encore serves one: its files, then 404.html, then index.html outside /assets/, and never its dotfiles', function (ApplicationType $type, string $framework, array $frontend, bool $notFoundPage) {
    $application = encoreFrontendsApp(Server::factory()->create(), $frontend, ['type' => $type, 'framework' => $framework]);
    $routes = collect((new CaddyRouteBuilder)->build($application)['handle'][0]['routes']);
    $json = $routes->map(fn(array $route): string => (string) json_encode($route, JSON_UNESCAPED_SLASHES))->values();
    $at = fn(string $needle): int|false => $json->search(fn(string $route): bool => str_contains($route, $needle));

    expect($at('"pattern":"/\\\\."'))->toBeInt()
        ->and($json[$at('"pattern":"/\\\\."')])->toContain('/.well-known/*')
        ->and($at('{http.request.uri.path}/index.html'))->toBeGreaterThan($at('"pattern":"/\\\\."'))
        ->and($at('"uri":"/404.html"') !== false)->toBe($notFoundPage)
        ->and($json[$at('"uri":"/index.html"')])->toContain($notFoundPage ? '/assets/*' : '"uri":"/index.html"');
})->with([
    'a React app, Encore\'s default' => [ApplicationType::Js, 'react', ['name' => 'web', 'gateways' => [], 'fallback' => 'encore'], true],
    'a plain Vite site, Encore\'s default' => [ApplicationType::Static, '', ['name' => 'web', 'gateways' => [], 'fallback' => 'encore'], true],
    'index.html for every unknown path' => [ApplicationType::Js, 'react', ['name' => 'web', 'gateways' => [], 'fallback' => 'index'], false],
]);

test('only an app that serves built files, on Node or Bun, is a frontend', function () {
    $facts = encoreFrontendsFacts(['name' => 'web', 'gateways' => ['api']], ['scripts' => ['build' => 'next build', 'start' => 'next start'], 'dependencies' => ['next' => '^16.0.0']]);

    expect(ApplicationType::Js->language()->tooling(new Application(['type' => ApplicationType::Js, 'framework' => 'next', 'js_runtime' => 'node']), $facts))->toBe([])
        ->and(ApplicationType::Js->language()->tooling(new Application(['type' => ApplicationType::Js, 'framework' => 'react', 'js_runtime' => 'deno']), encoreFrontendsFacts(['name' => 'web'])))->toBe([]);
});

test("a frontend's deploy refreshes every gateway of its repository, so one it stopped listing stops trusting it", function () {
    Queue::fake();
    $server = Server::factory()->create();
    $gateway = encoreFrontendsGateway($server);
    $dropped = encoreFrontendsGateway($server, 'edge-api', ['domain' => 'edge.example.com']);
    $frontend = encoreFrontendsApp($server, ['name' => 'web', 'gateways' => ['api'], 'fallback' => 'encore']);

    (new RefreshEncoreCallers($frontend))->handle(app(EncoreServices::class));

    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($gateway));
    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($dropped));
});
