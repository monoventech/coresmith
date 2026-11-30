<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Exceptions\SSHCommandFailedException;
use App\Jobs\CheckDomainReach;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Tests\Support\FakeSSHTransport;
use Tests\Support\ProbeOutput;

beforeEach(fn() => Bus::fake([CheckDomainReach::class]));

const DEPLOY_REUSE_LIVE = '20261130-090000';

const DEPLOY_REUSE_RELEASE = '20261130-110000';

const DEPLOY_REUSE_COPY = '/var/coresmith/apps/reuse-shop/releases/' . DEPLOY_REUSE_LIVE . '/vendor';

function deployReuseApp(?string $live = DEPLOY_REUSE_LIVE): Application
{
    $application = Application::factory()->create([
        'slug' => 'reuse-shop',
        'domain' => 'shop.example.com',
        'type' => ApplicationType::Php,
        'framework' => 'laravel',
        'php_version' => '8.4.5',
        'repository_url' => 'https://github.com/monoven/example.git',
        'repository_branch' => 'main',
        'run_migrations' => false,
        'base_port' => 8000,
        'current_release' => $live,
    ]);

    if ($live !== null) {
        Deployment::factory()->for($application)->create(['release' => $live, 'status' => DeploymentStatus::Succeeded, 'stack' => ['runtimes' => [], 'files' => ['composer.json']]]);
    }

    return $application;
}

function deployReuseRun(Deployment $deployment, FakeSSHTransport $transport): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, DEPLOY_REUSE_RELEASE))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function deployReuseIndex(FakeSSHTransport $transport, string ...$needles): ?int
{
    return array_key_first(array_filter($transport->commands(), fn(string $command): bool => array_filter($needles, fn(string $needle): bool => !str_contains($command, $needle)) === []));
}

test("a deploy copies vendor from the live release before Composer installs, once the check confirms it's safe", function () {
    $deployment = Deployment::factory()->for(deployReuseApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('vendor-dir', "vendor\n", 0);

    deployReuseRun($deployment, $transport);

    expect(deployReuseIndex($transport, 'cp -a --reflink=auto', DEPLOY_REUSE_COPY))->not->toBeNull()
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto', DEPLOY_REUSE_COPY))->toBeLessThan(deployReuseIndex($transport, 'composer install'))
        ->and($deployment->fresh()->log)->toContain('deps: copying vendor from the live release, so Composer only installs what changed')
        ->and($deployment->fresh()->log)->not->toContain('vendor-dir')
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

test('a first deploy, or one asked to start from scratch, checks and copies nothing', function (?string $live, bool $fresh) {
    $deployment = Deployment::factory()->for(deployReuseApp($live))->create(['fresh' => $fresh]);
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('vendor-dir', "vendor\n", 0);

    deployReuseRun($deployment, $transport);

    expect(deployReuseIndex($transport, 'vendor-dir'))->toBeNull()
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto'))->toBeNull()
        ->and(deployReuseIndex($transport, 'composer install'))->not->toBeNull()
        ->and(str_contains((string) $deployment->fresh()->log, 'deps: installing from scratch, as asked'))->toBe($fresh);
})->with([
    'no live release yet' => [null, false],
    'from scratch' => [DEPLOY_REUSE_LIVE, true],
]);

test('when installing over the copies fails, Coresmith removes them and installs from scratch once', function () {
    $deployment = Deployment::factory()->for(deployReuseApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('vendor-dir', "vendor\n", 0)->respondToSequence('composer install', [['Your lock file does not contain a compatible set of packages.', 1], ['Nothing to install, update or remove', 0]]);

    deployReuseRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->log)->toContain('deps: installing over the copied packages failed, so Coresmith removed them and is installing from scratch')
        ->and(deployReuseIndex($transport, 'rm -rf --', 'vendor'))->not->toBeNull()
        ->and($deployment->fresh()->failure_reason)->toBeNull();
});

test('a clean install that fails too fails the deploy with its own reason', function () {
    $deployment = Deployment::factory()->for(deployReuseApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('vendor-dir', "vendor\n", 0)->respondTo('composer install', 'Your lock file does not contain a compatible set of packages.', 1);

    expect(fn() => deployReuseRun($deployment, $transport))->toThrow(SSHCommandFailedException::class);

    expect(count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'composer install'))))->toBe(2)
        ->and($deployment->fresh()->log)->toContain('deps: installing over the copied packages failed');
});

test('when the check confirms nothing, a failing install fails once, with no talk of copies', function () {
    $deployment = Deployment::factory()->for(deployReuseApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('composer install', 'Your lock file does not contain a compatible set of packages.', 1);

    expect(fn() => deployReuseRun($deployment, $transport))->toThrow(SSHCommandFailedException::class);

    expect(deployReuseIndex($transport, 'vendor-dir'))->not->toBeNull()
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto'))->toBeNull()
        ->and(count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'composer install'))))->toBe(1)
        ->and($deployment->fresh()->log)->not->toContain('copied packages');
});

function deployReuseTwice(string $first, string $second): array
{
    $application = deployReuseApp(null);
    $deploys = [];

    foreach ([['20261130-110000', $first], ['20261130-120000', $second]] as [$release, $fingerprint]) {
        $deployment = Deployment::factory()->for($application->fresh())->create();
        $transport = (new FakeSSHTransport)
            ->respondTo('df /', "40\n", 0)
            ->respondTo(RepositoryProbe::DIRECTORY_VARIABLE, ProbeOutput::for(['composer.json' => '{"require":{}}', 'package.json' => '{"scripts":{"build":"vite build"}}'], ['package-lock.json']))
            ->respondTo('sha256sum', "{$fingerprint}\n", 0)
            ->respondTo('vendor-dir', "vendor\nnode_modules\n", 0);

        SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

        try {
            (new DeployApplication($deployment, $release))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager));
        } finally {
            SSHConnectionManager::createTransportUsing(null);
        }

        $deploys[] = [$deployment->fresh(), $transport];
    }

    return $deploys;
}

test("each deploy records its package fingerprint, and node_modules is copied while it matches the live deploy's, whatever the live install wrote since", function () {
    $fingerprint = str_repeat('a1', 32);
    [[$first], [$second, $transport]] = deployReuseTwice($fingerprint, $fingerprint);

    expect($first->package_inputs)->toBe($fingerprint)
        ->and($second->package_inputs)->toBe($fingerprint)
        ->and($second->status)->toBe(DeploymentStatus::Succeeded)
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto', '/releases/20261130-110000/node_modules'))->not->toBeNull()
        ->and(deployReuseIndex($transport, 'npm install --no-audit --no-fund'))->not->toBeNull()
        ->and(deployReuseIndex($transport, 'npm ci'))->toBeNull()
        ->and($second->log)->toContain("deps: package.json and the lock file haven't changed, so the live release's node_modules is copied");
});

test('a different package fingerprint installs node_modules from scratch, and vendor is still copied', function () {
    [, [$second, $transport]] = deployReuseTwice(str_repeat('a1', 32), str_repeat('b2', 32));

    expect($second->status)->toBe(DeploymentStatus::Succeeded)
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto', '/releases/20261130-110000/node_modules'))->toBeNull()
        ->and(deployReuseIndex($transport, 'cp -a --reflink=auto', '/releases/20261130-110000/vendor'))->not->toBeNull()
        ->and(deployReuseIndex($transport, 'npm ci'))->not->toBeNull();
});
