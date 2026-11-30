<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Deployment\DependencyReuse;
use App\Services\Runtime\Stack;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const DEPENDENCY_REUSE_LIVE = '/var/coresmith/apps/shop/releases/20261130-100000';

function dependencyReuseStack(array $versions = ['nodejs' => '22.11.0'], ?string $manager = 'npm', bool $locked = true, array $files = ['composer.json', 'package.json'], ?string $managerVersion = null): Stack
{
    return Stack::fromArray([
        'runtimes' => array_map(fn(string $version): array => ['runtime' => 'x', 'version' => $version, 'source' => 'test', 'detail' => null], $versions),
        'tooling' => $manager === null ? null : ['manager' => $manager, 'locked' => $locked, 'build' => true, 'start' => false, 'manager_version' => $managerVersion],
        'files' => $files,
    ]);
}

function dependencyReuseApp(ApplicationType $type = ApplicationType::Php, ?string $framework = 'laravel'): Application
{
    return Application::factory()->make(['type' => $type, 'framework' => $framework]);
}

function dependencyReuseCandidates(Application $application, Stack $stack, ?Stack $live, ?array $steps = null, bool $sameInputs = true): array
{
    $steps ??= ['composer install --no-dev --optimize-autoloader --no-interaction', ...($stack->tooling?->install() ?? [])];

    return app(DependencyReuse::class)->candidates($application, $stack, $steps, DEPENDENCY_REUSE_LIVE, $live, $sameInputs);
}

test('a PHP app with JavaScript packages checks vendor and node_modules, and the plan copies what the check confirmed before installing', function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);
    $candidates = dependencyReuseCandidates(dependencyReuseApp(), $stack, $stack);
    $plan = app(DependencyReuse::class)->plan($stack, ['composer install --no-dev --optimize-autoloader --no-interaction', 'npm ci'], DEPENDENCY_REUSE_LIVE, ['vendor', 'node_modules']);

    expect(array_keys($candidates))->toBe(['vendor', 'node_modules'])
        ->and($candidates['vendor'])->toContain('"vendor-dir"')
        ->and($plan->steps)->toBe([
            "cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/vendor' 'vendor'",
            "cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/node_modules' 'node_modules'",
            'composer install --no-dev --optimize-autoloader --no-interaction',
            'npm install --no-audit --no-fund',
        ])
        ->and($plan->cleanup)->toBe("rm -rf -- 'vendor' 'node_modules'")
        ->and($plan->messages)->toHaveCount(2);
});

test('when the check confirms vendor only, npm ci still installs node_modules from scratch', function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);

    expect(app(DependencyReuse::class)->plan($stack, ['composer install', 'npm ci'], DEPENDENCY_REUSE_LIVE, ['vendor'])->steps)
        ->toBe(["cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/vendor' 'vendor'", 'composer install', 'npm ci']);
});

test("node_modules is only checked while the package inputs match the live deploy's fingerprint", function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);

    expect(array_keys(dependencyReuseCandidates(dependencyReuseApp(), $stack, $stack, sameInputs: false)))->toBe(['vendor'])
        ->and(dependencyReuseCandidates(dependencyReuseApp(ApplicationType::Js, 'express'), dependencyReuseStack(files: ['package.json']), dependencyReuseStack(files: ['package.json']), ['npm ci'], false))->toBe([]);
});

test('node_modules is not even checked when the runtimes or the package manager differ from the live release', function (?Stack $live) {
    expect(dependencyReuseCandidates(dependencyReuseApp(ApplicationType::Js, 'express'), dependencyReuseStack(files: ['package.json']), $live, ['npm ci']))->toBe([]);
})->with([
    'another Node.js' => [fn() => dependencyReuseStack(['nodejs' => '20.18.0'], files: ['package.json'])],
    'another package manager' => [fn() => dependencyReuseStack(manager: 'pnpm', files: ['package.json'])],
    'another version of the package manager' => [fn() => dependencyReuseStack(manager: 'npm', files: ['package.json'], managerVersion: '10.9.0')],
    'no record of the live release' => [fn() => null],
]);

test('Bun, pnpm and Yarn keep their own frozen install over a copied node_modules', function (string $manager) {
    $stack = dependencyReuseStack(['bun' => '1.2.3'], $manager, files: ['package.json']);
    $clean = $stack->tooling->install()[0];

    expect(app(DependencyReuse::class)->plan($stack, [$clean], DEPENDENCY_REUSE_LIVE, ['node_modules'])->steps)
        ->toBe(["cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/node_modules' 'node_modules'", $clean]);
})->with(['bun', 'pnpm', 'yarn']);

test('a Ruby app checks the gems for its Ruby version only while the live release ran the same minor version', function (string $live, array $candidates) {
    $stack = dependencyReuseStack(['ruby' => '3.3.6'], null, files: ['Gemfile']);

    expect(array_keys(dependencyReuseCandidates(dependencyReuseApp(ApplicationType::Ruby, 'rails'), $stack, dependencyReuseStack(['ruby' => $live], null, files: ['Gemfile']), ['bundle install'])))->toBe($candidates);
})->with([
    'a patch release apart' => ['3.3.4', ['vendor/bundle/ruby/3.3.0']],
    'a minor version apart' => ['3.2.6', []],
]);

test('copied gems land inside a vendor/bundle the release creates first', function () {
    $stack = dependencyReuseStack(['ruby' => '3.3.6'], null, files: ['Gemfile']);

    expect(app(DependencyReuse::class)->plan($stack, ['bundle install'], DEPENDENCY_REUSE_LIVE, ['vendor/bundle/ruby/3.3.0'])->steps[0])
        ->toBe("mkdir -p 'vendor/bundle/ruby' && cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/vendor/bundle/ruby/3.3.0' 'vendor/bundle/ruby/3.3.0'");
});

test('a Next.js app checks the compiler cache, never the data or image caches', function () {
    $stack = dependencyReuseStack(files: ['package.json']);

    expect(array_keys(dependencyReuseCandidates(dependencyReuseApp(ApplicationType::Js, 'nextjs'), $stack, $stack, ['npm ci'])))->toBe([DependencyReuse::NEXT_CACHE, 'node_modules']);
});

test('Python, Go and Java apps check nothing, since their caches already live in the app user\'s home', function (ApplicationType $type) {
    $stack = dependencyReuseStack(['python' => '3.13.1'], null, files: ['pyproject.toml']);

    expect(dependencyReuseCandidates(dependencyReuseApp($type, null), $stack, $stack, ['uv sync --frozen']))->toBe([]);
})->with([ApplicationType::Python, ApplicationType::Go, ApplicationType::Java]);

test('the check and every command a plan writes are valid shell', function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);
    $reuse = app(DependencyReuse::class);
    $plan = $reuse->plan($stack, ['composer install', 'npm ci'], DEPENDENCY_REUSE_LIVE, ['vendor', 'node_modules']);

    foreach ([$reuse->probe(dependencyReuseCandidates(dependencyReuseApp(), $stack, $stack)), $reuse->fingerprint(), ...$plan->steps, $plan->cleanup] as $command) {
        expect(Process::run(['bash', '-n', '-c', $command])->successful())->toBeTrue();
    }
});

function dependencyReuseShell(string $command, string $directory, string $bin): string
{
    return Process::path($directory)->env(['PATH' => "{$bin}:/usr/bin:/bin:/usr/sbin:/sbin"])->run(['bash', '-c', $command])->throw()->output();
}

function dependencyReuseBin(string $root): string
{
    $bin = "{$root}/bin";
    File::ensureDirectoryExists($bin);

    foreach (['/opt/homebrew/bin/gcp', '/usr/local/bin/gcp'] as $gnu) {
        if (PHP_OS_FAMILY === 'Darwin' && is_executable($gnu)) {
            symlink($gnu, "{$bin}/cp");
        }
    }

    return $bin;
}

test('run for real, the fingerprint matches for the same package inputs and changes with any of them, and the check confirms a node_modules to copy', function () {
    $root = sys_get_temp_dir() . '/coresmith-reuse-' . bin2hex(random_bytes(4));
    $live = "{$root}/live";
    $release = "{$root}/release";
    File::ensureDirectoryExists("{$live}/node_modules/left-pad");
    File::ensureDirectoryExists("{$live}/prisma");
    File::ensureDirectoryExists("{$release}/prisma");

    foreach ([$live, $release] as $directory) {
        File::put("{$directory}/package.json", '{"name":"shop"}');
        File::put("{$directory}/prisma/schema.prisma", 'model Shop { id Int @id }');
    }

    $bin = dependencyReuseBin($root);
    $stack = dependencyReuseStack(files: ['package.json']);
    $reuse = app(DependencyReuse::class);
    $probe = $reuse->probe($reuse->candidates(dependencyReuseApp(ApplicationType::Js, 'express'), $stack, ['npm ci'], $live, $stack, true));

    try {
        $fingerprint = dependencyReuseShell($reuse->fingerprint(), $live, $bin);

        expect($fingerprint)->toMatch('/^[0-9a-f]{64}\n$/')
            ->and(dependencyReuseShell($reuse->fingerprint(), $release, $bin))->toBe($fingerprint)
            ->and(dependencyReuseShell($probe, $release, $bin))->toBe("node_modules\n");

        File::put("{$release}/prisma/schema.prisma", 'model Shop { id Int @id name String }');

        expect(dependencyReuseShell($reuse->fingerprint(), $release, $bin))->not->toBe($fingerprint);
    } finally {
        File::deleteDirectory($root);
    }
});

test('run for real, the check confirms vendor unless composer.json moves it or the release already has one, and the copy keeps every file', function () {
    if (PHP_OS_FAMILY === 'Darwin' && !is_executable('/opt/homebrew/bin/gcp') && !is_executable('/usr/local/bin/gcp')) {
        $this->markTestSkipped("macOS's own cp has no --reflink, so this needs GNU coreutils' gcp");
    }

    $root = sys_get_temp_dir() . '/coresmith-reuse-' . bin2hex(random_bytes(4));
    $live = "{$root}/live";
    $release = "{$root}/release";
    File::ensureDirectoryExists("{$live}/vendor/composer");
    File::ensureDirectoryExists($release);
    File::put("{$live}/vendor/composer/installed.json", '{"packages":[]}');
    File::put("{$release}/composer.json", '{"require":{}}');

    $bin = dependencyReuseBin($root);
    $stack = dependencyReuseStack(['php' => '8.4.5'], null, files: ['composer.json']);
    $reuse = app(DependencyReuse::class);
    $probe = $reuse->probe($reuse->candidates(dependencyReuseApp(), $stack, ['composer install'], $live, $stack, true));

    try {
        expect(dependencyReuseShell($probe, $release, $bin))->toBe("vendor\n");

        dependencyReuseShell($reuse->plan($stack, ['composer install'], $live, ['vendor'])->steps[0], $release, $bin);

        expect(File::get("{$release}/vendor/composer/installed.json"))->toBe('{"packages":[]}')
            ->and(dependencyReuseShell($probe, $release, $bin))->toBe('');

        File::deleteDirectory("{$release}/vendor");
        File::put("{$release}/composer.json", '{"config":{"vendor-dir":"lib"}}');

        expect(dependencyReuseShell($probe, $release, $bin))->toBe('');
    } finally {
        File::deleteDirectory($root);
    }
});
