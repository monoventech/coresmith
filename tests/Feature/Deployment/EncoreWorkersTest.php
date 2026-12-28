<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Detection\Blocker;
use App\Services\Panel\SmartToggles;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;

function encoreWorkersFacts(array $workers, array $sources = ['cmd/reconciler/main.go' => "package main\n\nfunc main() {}\n", 'tools/reconciler/main.go' => "package main\n\nfunc main() {}\n"]): RepositoryFacts
{
    $files = ['main.go' => "package main\n\nimport encore \"sdk.encore.dev/v2\"\n\nfunc main() {\n\tencore.Run(nil)\n}\n", ...$sources];
    $lines = [];

    foreach ($files as $file => $content) {
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
                $lines[$file][] = [$index + 1, trim($line)];
            }
        }
    }

    return new RepositoryFacts(['go.mod' => "module orders\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => (string) json_encode(['name' => 'orders', 'workers' => $workers])], markers: ['go.sum'], complete: true, goLines: $lines);
}

function encoreWorkersBlockers(Application $choice, RepositoryFacts $facts): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks($choice, 'encore', $facts, 'x86_64'));
}

function encoreWorkersApp(array $workers, array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => 'orders', 'cmd/reconciler' => 'reconciler'], 'web' => '.', 'encore' => ['service' => 'orders', 'workers' => $workers]];

    return Application::factory()->for($server = Server::factory()->create())->for($server->team)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'orders', 'name' => 'orders', 'directory' => 'orders', 'current_release' => '20261228-130000', 'env_variables' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

test("a service's workers are read from encore.service.json and run from the main packages they name", function () {
    $facts = encoreWorkersFacts(['reconciler' => ['package' => './cmd/reconciler', 'args' => ['--queue', 'orders'], 'shutdown_timeout' => '45s', 'instances' => 'one', 'description' => 'Settles orders.', 'dev' => ['cmd' => ['go', 'run', './cmd/reconciler']]]]);

    expect(ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['workers'])->toBe([['name' => 'reconciler', 'binary' => 'reconciler', 'args' => ['--queue', 'orders'], 'stop' => 45]])
        ->and(encoreWorkersBlockers(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts))->toBe([]);
});

test('a worker Coresmith can not run is refused, saying what to change', function (array $workers, string $reason, string $fix) {
    expect(encoreWorkersBlockers(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), encoreWorkersFacts($workers)))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'no package' => [['reconciler' => ['start' => './bin/reconcile']], 'encore.service.json declares the worker reconciler without a package, and Coresmith runs a worker from its main package.', 'Give it "package": "./cmd/reconciler", the folder of its main package.'],
    'a package with no main' => [['reconciler' => ['package' => './internal/reconciler']], 'encore.service.json runs the worker reconciler from ./internal/reconciler, and there is no main package there.', "Put the worker's main package in ./internal/reconciler, or point package at the folder that has it."],
    'its own start command' => [['reconciler' => ['package' => './cmd/reconciler', 'start' => './bin/reconcile']], 'encore.service.json starts the worker reconciler with its own command, and Coresmith runs the binary built from its package.', 'Remove "start" from the worker.'],
    'a name Encore refuses' => [['Reconciler' => ['package' => './cmd/reconciler']], "encore.service.json declares the worker Reconciler, a name Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter, like reconciler.'],
    'a shutdown time Coresmith can not read' => [['reconciler' => ['package' => './cmd/reconciler', 'shutdown_timeout' => 'soon']], "encore.service.json gives the worker reconciler a shutdown_timeout Coresmith can't read.", 'Write it as a number and a unit, like "30s" or "1m".'],
    'the web process' => [['web' => ['package' => './cmd/reconciler']], 'encore.service.json declares the worker web, and Coresmith uses web for a process of its own.', 'Rename the worker.'],
    'the queue worker' => [['queue' => ['package' => './cmd/reconciler']], 'encore.service.json declares the worker queue, and Coresmith uses queue for a process of its own.', 'Rename the worker.'],
    'Inertia SSR' => [['ssr' => ['package' => './cmd/reconciler']], 'encore.service.json declares the worker ssr, and Coresmith uses ssr for a process of its own.', 'Rename the worker.'],
    'Reverb' => [['reverb' => ['package' => './cmd/reconciler']], 'encore.service.json declares the worker reverb, and Coresmith uses reverb for a process of its own.', 'Rename the worker.'],
    'php-fpm' => [['fpm' => ['package' => './cmd/reconciler']], 'encore.service.json declares the worker fpm, and Coresmith uses fpm for a process of its own.', 'Rename the worker.'],
    'a percent sign in an argument' => [['reconciler' => ['package' => './cmd/reconciler', 'args' => ['--dsn=a%2Fb']]], "encore.service.json passes the worker reconciler an argument with spaces, quotes or other characters Coresmith doesn't pass on.", 'Use arguments of letters, digits and _ . / : = @ + , -, like "--queue" and "orders".'],
    'the service\'s own main package' => [['reconciler' => ['package' => '.']], "encore.service.json runs the worker reconciler from the service's own main package.", 'Give the worker a main package of its own, like ./cmd/reconciler.'],
    'a folder Coresmith leaves out of the build' => [['reconciler' => ['package' => './tools/reconciler']], 'encore.service.json runs the worker reconciler from ./tools/reconciler, a folder Coresmith leaves out of the build.', 'Move the worker\'s main package to a folder like ./cmd/reconciler.'],
    'more than a minute to stop' => [['reconciler' => ['package' => './cmd/reconciler', 'shutdown_timeout' => '1h30m']], 'encore.service.json gives the worker reconciler 1h30m to stop, and Coresmith gives a worker at most a minute.', 'Set shutdown_timeout to "60s" or less.'],
    'a shutdown time too large to read' => [['reconciler' => ['package' => './cmd/reconciler', 'shutdown_timeout' => '3000000000000000h']], "encore.service.json gives the worker reconciler a shutdown_timeout Coresmith can't read.", 'Write it as a number and a unit, like "30s" or "1m".'],
    'workers as a list' => [[['package' => './cmd/reconciler']], 'encore.service.json lists its workers in an array, and Encore takes them as an object keyed by name.', 'Write them like "workers": {"reconciler": {"package": "./cmd/reconciler"}}.'],
    'two names that run as one process' => [['re-conciler' => ['package' => './cmd/reconciler'], 'reconciler' => ['package' => './cmd/reconciler']], 'encore.service.json declares the workers re-conciler and reconciler, and Coresmith would run both as the process reconciler.', 'Rename one of them.'],
]);

test('a deploy runs each worker as a process of the app, and drops one the service no longer declares', function () {
    $application = encoreWorkersApp([['name' => 'reconciler', 'binary' => 'reconciler', 'args' => ['--queue', 'orders'], 'stop' => 120]], ['processes' => [['name' => 'mailer', 'command' => 'bin/mailer']]]);

    app(SmartToggles::class)->syncDeployTimeProcesses($application);

    expect($application->fresh()->processes)->toBe([['name' => 'mailer', 'command' => 'bin/mailer'], ['name' => 'reconciler', 'command' => '/var/coresmith/apps/orders/current/orders/.coresmith/bin/reconciler --queue orders', 'encore_worker' => 'reconciler']]);

    $application->forceFill(['stack' => ['language_tooling' => ['mains' => ['.' => 'orders'], 'web' => '.', 'encore' => ['service' => 'orders', 'workers' => []]]]])->save();

    expect(app(SmartToggles::class)->syncDeployTimeProcesses($application))->toContain('reconciler')
        ->and($application->fresh()->processes)->toBe([['name' => 'mailer', 'command' => 'bin/mailer']]);
});

test("a worker's unit reads the service's Encore config and gets its shutdown time", function () {
    $application = encoreWorkersApp([['name' => 'reconciler', 'binary' => 'reconciler', 'args' => [], 'stop' => 45]]);
    $unit = app(SystemdUnitBuilder::class)->build($application, 'reconciler', '/var/coresmith/apps/orders/current/orders/.coresmith/bin/reconciler');

    expect($unit)->toContain('LoadCredential=encore-infra.json:/etc/coresmith/env/orders.encore.json')
        ->and($unit)->toContain('Environment="ENCORE_INFRA_CONFIG_PATH=/run/credentials/%n/encore-infra.json"')
        ->and($unit)->toContain("TimeoutStopSec=50\n")
        ->and(app(EncoreInfraConfig::class)->for($application)['graceful_shutdown'] ?? null)->toBe(['total' => 45])
        ->and(app(SystemdUnitBuilder::class)->build($application, 'mailer', 'bin/mailer'))->not->toContain('LoadCredential')->not->toContain('TimeoutStopSec');
});

test('a worker whose process name one of the app\'s own processes already has is refused at deploy', function () {
    $application = encoreWorkersApp([], ['processes' => [['name' => 'reconciler', 'command' => 'bin/other']]]);

    expect(encoreWorkersBlockers($application, encoreWorkersFacts(['reconciler' => ['package' => './cmd/reconciler']])))->toBe([['field' => 'framework', 'reason' => 'encore.service.json declares the worker reconciler, and the app already has a process named reconciler.', 'fix' => 'Rename the worker, or remove the process from the app.']]);
});

test('worker shutdown times read the way Go writes durations, rounded up to whole seconds', function (string $duration, int $stop) {
    expect(ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), encoreWorkersFacts(['reconciler' => ['package' => 'cmd/reconciler/', 'shutdown_timeout' => $duration]]))['encore']['workers'][0]['stop'] ?? null)->toBe($stop);
})->with([
    'seconds' => ['45s', 45],
    'a fraction of a minute' => ['0.5m', 30],
    'milliseconds' => ['1500ms', 2],
    'seconds and minutes in any order' => ['30s0.25m', 45],
    'nothing at all' => ['0s', 1],
]);
