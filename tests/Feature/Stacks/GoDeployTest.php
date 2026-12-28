<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Deployment\ReleasePaths;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\NativeGoTools;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Stacks\GoTooling;

const GO_BIN = 'GOTOOLCHAIN=local /opt/asdf-data/installs/go/1.27.4/bin/go';

function goDeployTooling(array $changes = []): GoTooling
{
    return GoTooling::fromArray([...(new GoTooling(['cmd/api' => 'api', 'cmd/worker' => 'worker'], 'cmd/api', false, null, [], null, false, null))->toArray(), ...$changes]);
}

function goDeployStack(?GoTooling $tooling = null): Stack
{
    return new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'go.mod', 'go 1.26', true)], languageTooling: ($tooling ?? goDeployTooling())->toArray());
}

function goDeployApp(array $attributes = [], ?GoTooling $tooling = null): Application
{
    return new Application(['type' => ApplicationType::Go, 'framework' => 'chi', 'slug' => 'shop', 'system_user' => 'coresmith-app-shop', 'go_version' => '1.27.4', 'base_port' => 4400, 'app_size' => 'small', 'stack' => ['language_tooling' => ($tooling ?? goDeployTooling())->toArray()], ...$attributes]);
}

test('modules download with the Go Coresmith installed, never one Go fetches itself, and a vendored module or a workspace downloads nothing up front', function () {
    expect(ApplicationType::Go->language()->install(goDeployApp(), goDeployStack()))->toBe(['case "$(' . GO_BIN . " env GOWORK)\" in ''|off) " . GO_BIN . ' mod download ;; esac'])
        ->and(ApplicationType::Go->language()->install(goDeployApp(), goDeployStack(goDeployTooling(['vendored' => true]))))->toBe([]);
});

test('every package main builds into .coresmith/bin, after templ generates its templates', function (?string $templ, array $generate) {
    expect(ApplicationType::Go->language()->build(goDeployApp(), goDeployStack(goDeployTooling(['templ' => $templ]))))->toBe([
        ...$generate,
        GO_BIN . " build -trimpath -o .coresmith/bin/api './cmd/api'",
        GO_BIN . " build -trimpath -o .coresmith/bin/worker './cmd/worker'",
    ]);
})->with([
    'no templ' => [null, []],
    'templ as a tool' => ['tool', [GO_BIN . ' tool templ generate']],
    'templ as a module' => ['v0.3.857', [GO_BIN . ' run github.com/a-h/templ/cmd/templ@v0.3.857 generate']],
]);

test('a package at the module root builds from the root', function () {
    expect(ApplicationType::Go->language()->build(goDeployApp(), goDeployStack(goDeployTooling(['mains' => ['.' => 'shop'], 'web' => '.']))))->toBe([GO_BIN . " build -trimpath -o .coresmith/bin/shop '.'"]);
});

test("goose runs its migrations only when the app's environment names goose's database", function (string $environment, array $commands) {
    expect(ApplicationType::Go->language()->migrations(goDeployApp(['env_variables' => $environment]), goDeployStack(goDeployTooling(['goose' => 'v3.24.1']))))->toBe($commands);
})->with([
    'both variables' => ["GOOSE_DRIVER=postgres\nGOOSE_DBSTRING=postgres://shop@localhost/shop\n", [GO_BIN . ' run github.com/pressly/goose/v3/cmd/goose@v3.24.1 -dir "${GOOSE_MIGRATION_DIR:-migrations}" up']],
    'no database string' => ["GOOSE_DRIVER=postgres\n", []],
    'nothing' => ['', []],
]);

test("Laravel Go runs its migrations with the app's own binary, and runs none before it knows which binary that is", function (?string $web, array $commands) {
    $tooling = goDeployTooling(['mains' => ['.' => 'app'], 'web' => $web, 'goose' => 'v3.24.1']);
    $application = goDeployApp(['framework' => 'laravel-go', 'env_variables' => "GOOSE_DRIVER=postgres\nGOOSE_DBSTRING=postgres://shop@localhost/shop\n"], $tooling);

    expect(ApplicationType::Go->language()->migrations($application, goDeployStack($tooling)))->toBe($commands);
})->with([
    'its web binary' => ['.', [".coresmith/bin/'app' migrate --force"]],
    'no web binary yet' => [null, []],
]);

test('a Laravel Go web unit listens on SERVER_HOST and SERVER_PORT and runs in production', function () {
    $tooling = goDeployTooling(['mains' => ['.' => 'app'], 'web' => '.']);
    $application = goDeployApp(['framework' => 'laravel-go'], $tooling);
    $builder = app(SystemdUnitBuilder::class);
    $web = $builder->build($application, 'web', (string) $builder->webCommand($application));

    expect($web)->toContain('ExecStart=' . (new ReleasePaths($application))->appDirectory((new ReleasePaths($application))->current()) . '/.coresmith/bin/app' . "\n")
        ->and($web)->toContain('Environment="SERVER_HOST=127.0.0.1"')
        ->and($web)->toContain('Environment="SERVER_PORT=4400"')
        ->and($web)->toContain('Environment="APP_ENV=production"')
        ->and($web)->toContain('Environment="APP_DEBUG=false"');
});

test('the release is checked for the web binary before it goes live', function () {
    $paths = new ReleasePaths(goDeployApp());

    expect(ApplicationType::Go->language()->releaseChecks(goDeployApp(), $paths, '20261114120000'))->toBe([
        '.coresmith/bin/api' => 'test -x ' . escapeshellarg($paths->appDirectory('20261114120000') . '/.coresmith/bin/api'),
    ]);
});

test('the web unit runs the binary with its listen variables, and a worker runs another binary by name', function () {
    $application = goDeployApp([], goDeployTooling(['listen' => ['LISTEN_ADDR' => 'address']]));
    $builder = app(SystemdUnitBuilder::class);
    $web = $builder->build($application, 'web', (string) $builder->webCommand($application));
    $worker = $builder->build($application, 'worker', 'worker');

    expect($web)->toContain('ExecStart=' . (new ReleasePaths($application))->appDirectory((new ReleasePaths($application))->current()) . '/.coresmith/bin/api')
        ->and($web)->toContain('Environment="PORT=4400"')
        ->and($web)->toContain('Environment="LISTEN_ADDR=127.0.0.1:4400"')
        ->and($worker)->toContain('ExecStart=/usr/bin/env worker')
        ->and($worker)->toContain('/.coresmith/bin:');
});

test('a failed build names the file and line, a missing C header names itself, and a private module says to vendor', function (string $phase, string $output, string $explained) {
    expect(ApplicationType::Go->language()->explain($phase, $output, goDeployStack()))->toBe($explained);
})->with([
    'compiler error' => [DeploymentPhases::BUILD, "# github.com/acme/shop/cmd/api\ncmd/api/main.go:14:2: undefined: routes\n", 'The Go build stopped at cmd/api/main.go line 14: undefined: routes. Fix it, then deploy again.'],
    'missing header' => [DeploymentPhases::BUILD, "# github.com/davidbyttow/govips/v2/vips\nfatal error: vips/vips.h: No such file or directory\n", "The build needs the C header vips/vips.h, which isn't on the server. Install the library's development package on the server, then deploy again."],
    'private module' => [DeploymentPhases::DEPENDENCIES, "go: github.com/acme/billing@v1.2.0: reading github.com/acme/billing/go.mod at revision v1.2.0: git ls-remote -q origin: exit status 128:\n\tfatal: could not read Username for 'https://github.com': terminal prompts disabled\n", "Go couldn't download github.com/acme/billing, which looks private. Commit the app's dependencies with go mod vendor, so the deploy needs no access to them, then deploy again."],
]);

test('cgo and the C libraries Go packages build against get their system packages, and pure Go needs none', function () {
    $server = Server::factory()->make(['os_name' => 'ubuntu']);
    $tools = app(NativeGoTools::class);

    expect($tools->needed($server, ''))->toBe([])
        ->and($tools->needed($server, "github.com/davidbyttow/govips\ncgo\n"))->toBe([
            NativeGoTools::COMPILER => ['build-essential'],
            'github.com/davidbyttow/govips' => ['pkg-config', 'libvips-dev'],
            'cgo' => ['gcc'],
        ])
        ->and($tools->find('/var/coresmith/apps/shop/releases/1'))->toContain("'/var/coresmith/apps/shop/releases/1/go.mod'");
});

test('an Encore v2 service gets gcc for the SDK it links through cgo', function () {
    $server = Server::factory()->make(['os_name' => 'ubuntu']);
    $tools = app(NativeGoTools::class);

    expect($tools->needed($server, "sdk.encore.dev/v2\n"))->toBe([
        NativeGoTools::COMPILER => ['build-essential'],
        'sdk.encore.dev/v2' => ['gcc'],
    ])
        ->and($tools->find('/var/coresmith/apps/shop/releases/1'))->toContain('sdk\.encore\.dev\/v2');
});

test("an Encore service's migrations run with golang-migrate against its connected PostgreSQL, and wait until one is connected", function () {
    $server = Server::factory()->create();
    $tooling = goDeployTooling(['mains' => ['.' => 'urls'], 'web' => '.', 'encore' => ['postgres' => 'urls', 'migrations' => 'db/migrations', 'redis' => null, 'secrets' => []]]);
    $application = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'stack' => ['language_tooling' => $tooling->toArray()]]);
    $go = ApplicationType::Go->language();

    expect($go->migrations($application, goDeployStack($tooling)))->toBe([]);

    $application->databases()->attach(ManagedDatabase::factory()->for($server)->for($server->team)->postgres()->create()->getKey());

    expect($go->migrations($application->refresh(), goDeployStack($tooling)))->toBe([
        GO_BIN . " run -tags pgx5 github.com/golang-migrate/migrate/v4/cmd/migrate@v4.20.1 -path 'db/migrations' -database 'pgx5:///' up",
    ]);
});

test('an Encore deploy notes each declared database that has nothing of its kind connected', function () {
    $server = Server::factory()->create();
    $application = Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore']);
    $facts = new RepositoryFacts(['go.mod' => "module urls\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n"], markers: ['go.sum'], complete: true, goLines: ['main.go' => [
        [1, 'package main'], [6, '"sdk.encore.dev/v2/storage/postgres"'], [7, '"sdk.encore.dev/v2/storage/redis"'],
        [10, 'var db = postgres.NewDatabase("urls", postgres.DatabaseConfig{'], [14, 'var Sessions = redis.NewDatabase("sessions", redis.DatabaseConfig{})'],
    ]]);
    $go = ApplicationType::Go->language();
    $declared = fn(Application $application): array => array_values(array_filter($go->deployNotes($application, $facts), fn(string $note): bool => str_contains($note, ' declares ')));

    expect($declared($application))->toBe([
        "encore: the service declares the Postgres database urls, and no PostgreSQL database is connected to the app, so the service can't reach it. Connect one on the app's page, then deploy again.",
        "encore: the service declares the Redis database sessions, and no Redis database is connected to the app, so the service can't reach it. Connect one on the app's page, then deploy again.",
    ]);

    $application->databases()->attach(ManagedDatabase::factory()->for($server)->for($server->team)->postgres()->create()->getKey());

    expect($declared($application->refresh()))->toHaveCount(1);
});

test('an Encore web unit loads its infrastructure config as a credential, and a worker or a service with none does not', function () {
    $declaring = goDeployApp(['framework' => 'encore'], goDeployTooling(['mains' => ['.' => 'urls'], 'web' => '.', 'encore' => ['postgres' => 'urls', 'migrations' => 'migrations', 'redis' => null, 'secrets' => []]]));
    $plain = goDeployApp(['framework' => 'encore'], goDeployTooling(['mains' => ['.' => 'hello'], 'web' => '.']));
    $builder = app(SystemdUnitBuilder::class);
    $lines = ["LoadCredential=encore-infra.json:/etc/coresmith/env/shop.encore.json\n", "Environment=\"ENCORE_INFRA_CONFIG_PATH=/run/credentials/%n/encore-infra.json\"\n"];

    expect($builder->build($declaring, 'web', (string) $builder->webCommand($declaring)))->toContain(...$lines)
        ->and($builder->build($declaring, 'worker', 'sleep infinity'))->not->toContain('LoadCredential=')
        ->and($builder->build($plain, 'web', (string) $builder->webCommand($plain)))->not->toContain('LoadCredential=');
});

test('an Encore web unit listens on ENCORE_LISTEN_ADDR on loopback', function () {
    $tooling = goDeployTooling(['mains' => ['.' => 'hello'], 'web' => '.']);
    $application = goDeployApp(['framework' => 'encore'], $tooling);
    $builder = app(SystemdUnitBuilder::class);
    $web = $builder->build($application, 'web', (string) $builder->webCommand($application));

    expect($web)->toContain('Environment="ENCORE_LISTEN_ADDR=127.0.0.1:4400"')
        ->and($web)->toContain('Environment="PORT=4400"');
});

test('a Laravel Go deploy notes that bootstrap/app.go should trust Coresmith as its proxy, and says nothing once it does or for other apps', function (string $framework, ?string $bootstrap, bool $noted) {
    $facts = new RepositoryFacts($bootstrap === null ? [] : ['bootstrap/app.go' => $bootstrap], complete: true);
    $notes = ApplicationType::Go->language()->deployNotes(goDeployApp(['framework' => $framework]), $facts);

    expect($notes)->toBe($noted ? ['laravel go: bootstrap/app.go trusts no proxy, so the app sees every visitor as 127.0.0.1 and builds http:// links. Add m.Proxies = []string{"127.0.0.1"} to its Middleware option, then deploy.'] : [])
        ->and(RepositoryProbe::FILES)->toContain('bootstrap/app.go');
})->with([
    'no proxy trusted' => ['laravel-go', "\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n\t\t\tm.Web.Append(auth.Session[models.User]{})\n\t\t},\n", true],
    'proxy trusted' => ['laravel-go', "\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n\t\t\tm.Proxies = []string{\"127.0.0.1\"}\n\t\t},\n", false],
    'no bootstrap/app.go to read' => ['laravel-go', null, false],
    'another framework' => ['chi', "package bootstrap\n", false],
]);
