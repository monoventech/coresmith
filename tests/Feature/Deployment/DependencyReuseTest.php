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

function dependencyReusePlan(Application $application, Stack $stack, ?Stack $live, ?array $steps = null): \App\Services\Deployment\ReusePlan
{
    $steps ??= ['composer install --no-dev --optimize-autoloader --no-interaction', ...($stack->tooling?->install() ?? [])];

    return app(DependencyReuse::class)->plan($application, $stack, $steps, DEPENDENCY_REUSE_LIVE, $live);
}

test('a PHP app copies vendor from the live release before Composer reconciles it, and npm reuses node_modules only through the unchanged check', function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);
    $plan = dependencyReusePlan(dependencyReuseApp(), $stack, $stack);

    expect($plan->copies)->toBe(['vendor', 'node_modules'])
        ->and($plan->steps[0])->toContain("cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/vendor' 'vendor'")
        ->and($plan->steps[0])->toContain('"vendor-dir"')
        ->and($plan->steps[1])->toBe('composer install --no-dev --optimize-autoloader --no-interaction')
        ->and($plan->steps[2])->toContain("cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "'/node_modules node_modules")
        ->and($plan->steps[2])->toContain('&& npm install --no-audit --no-fund; else npm ci; fi')
        ->and($plan->cleanup)->toBe("rm -rf -- 'vendor' 'node_modules'");
});

test('JavaScript packages are installed from scratch when the runtimes or the package manager differ from the live release', function (?Stack $live) {
    $plan = dependencyReusePlan(dependencyReuseApp(ApplicationType::Js, 'express'), dependencyReuseStack(files: ['package.json']), $live);

    expect($plan->copies)->toBe([])
        ->and($plan->steps)->toBe(['composer install --no-dev --optimize-autoloader --no-interaction', 'npm ci']);
})->with([
    'another Node.js' => [fn() => dependencyReuseStack(['nodejs' => '20.18.0'], files: ['package.json'])],
    'another package manager' => [fn() => dependencyReuseStack(manager: 'pnpm', files: ['package.json'])],
    'another version of the package manager' => [fn() => dependencyReuseStack(manager: 'npm', files: ['package.json'], managerVersion: '10.9.0')],
    'no record of the live release' => [fn() => null],
]);

test('Bun, pnpm and Yarn keep their own frozen install after reusing node_modules', function (string $manager) {
    $stack = dependencyReuseStack(['bun' => '1.2.3'], $manager, files: ['package.json']);
    $clean = $stack->tooling->install()[0];
    $plan = dependencyReusePlan(dependencyReuseApp(ApplicationType::Js, 'express'), $stack, $stack, [$clean]);

    expect($plan->steps)->toHaveCount(1)
        ->and($plan->steps[0])->toEndWith("&& {$clean}; else {$clean}; fi");
})->with(['bun', 'pnpm', 'yarn']);

test('a Ruby app copies the gems for its Ruby version only while the live release ran the same minor version', function (string $live, ?string $copied) {
    $stack = dependencyReuseStack(['ruby' => '3.3.6'], null, files: ['Gemfile']);
    $plan = dependencyReusePlan(dependencyReuseApp(ApplicationType::Ruby, 'rails'), $stack, dependencyReuseStack(['ruby' => $live], null, files: ['Gemfile']), ['bundle install']);

    expect($plan->copies)->toBe($copied === null ? [] : [$copied]);

    if ($copied !== null) {
        expect($plan->steps[0])->toContain("cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/{$copied}' '{$copied}'")
            ->and($plan->steps[0])->toContain("mkdir -p 'vendor/bundle/ruby'");
    }
})->with([
    'a patch release apart' => ['3.3.4', 'vendor/bundle/ruby/3.3.0'],
    'a minor version apart' => ['3.2.6', null],
]);

test("a Next.js app copies the compiler cache, never the data or image caches", function () {
    $stack = dependencyReuseStack(files: ['package.json']);
    $plan = dependencyReusePlan(dependencyReuseApp(ApplicationType::Js, 'nextjs'), $stack, $stack, ['npm ci']);

    expect($plan->copies)->toBe(['.next/cache/webpack', 'node_modules'])
        ->and($plan->steps[0])->toContain("cp -a --reflink=auto '" . DEPENDENCY_REUSE_LIVE . "/.next/cache/webpack' '.next/cache/webpack'");
});

test('Python, Go and Java apps copy nothing, since their caches already live in the app user\'s home', function (ApplicationType $type) {
    $stack = dependencyReuseStack(['python' => '3.13.1'], null, files: ['pyproject.toml']);

    expect(dependencyReusePlan(dependencyReuseApp($type, null), $stack, $stack, ['uv sync --frozen'])->copies)->toBe([]);
})->with([ApplicationType::Python, ApplicationType::Go, ApplicationType::Java]);

test('every command a plan writes is valid shell', function () {
    $stack = dependencyReuseStack(['php' => '8.4.5', 'nodejs' => '22.11.0']);

    foreach ([...dependencyReusePlan(dependencyReuseApp(), $stack, $stack)->steps, dependencyReusePlan(dependencyReuseApp(), $stack, $stack)->cleanup] as $command) {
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
    File::put("{$bin}/npm", "#!/bin/sh\necho \"ran npm \$*\"\n");
    chmod("{$bin}/npm", 0755);

    foreach (['/opt/homebrew/bin/gcp', '/usr/local/bin/gcp'] as $gnu) {
        if (PHP_OS_FAMILY === 'Darwin' && is_executable($gnu)) {
            symlink($gnu, "{$bin}/cp");
        }
    }

    return $bin;
}

test('run for real, node_modules is copied and npm only checks it while every input matches, and npm ci runs once the lock file differs', function () {
    if (PHP_OS_FAMILY === 'Darwin' && !is_executable('/opt/homebrew/bin/gcp') && !is_executable('/usr/local/bin/gcp')) {
        $this->markTestSkipped("macOS's own cp has no --reflink, so this needs GNU coreutils' gcp");
    }

    $root = sys_get_temp_dir() . '/coresmith-reuse-' . bin2hex(random_bytes(4));
    $live = "{$root}/live";
    $release = "{$root}/release";
    File::ensureDirectoryExists("{$live}/node_modules/left-pad");
    File::ensureDirectoryExists("{$live}/prisma");
    File::ensureDirectoryExists("{$release}/prisma");
    File::put("{$live}/node_modules/left-pad/index.js", 'module.exports = 1');

    foreach ([$live, $release] as $directory) {
        File::put("{$directory}/package.json", '{"name":"shop"}');
        File::put("{$directory}/package-lock.json", '{"lockfileVersion":3}');
        File::put("{$directory}/prisma/schema.prisma", 'model Shop { id Int @id }');
    }

    $bin = dependencyReuseBin($root);
    $stack = dependencyReuseStack(files: ['package.json']);
    $step = fn(): string => app(DependencyReuse::class)->plan(dependencyReuseApp(ApplicationType::Js, 'express'), $stack, ['npm ci'], $live, $stack)->steps[0];

    try {
        $output = dependencyReuseShell($step(), $release, $bin);

        expect($output)->toContain("deps: package.json and the lock file haven't changed, so the live release's node_modules is reused")
            ->and($output)->toContain('ran npm install --no-audit --no-fund')
            ->and(File::get("{$release}/node_modules/left-pad/index.js"))->toBe('module.exports = 1');

        File::deleteDirectory("{$release}/node_modules");
        File::put("{$release}/prisma/schema.prisma", 'model Shop { id Int @id name String }');

        expect(dependencyReuseShell($step(), $release, $bin))->toBe("ran npm ci\n")
            ->and(File::exists("{$release}/node_modules"))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

test('run for real, vendor is copied unless composer.json moves it, and an existing vendor is never overwritten', function () {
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
    $step = fn(): string => app(DependencyReuse::class)->plan(dependencyReuseApp(), $stack, ['composer install'], $live, $stack)->steps[0];

    try {
        expect(dependencyReuseShell($step(), $release, $bin))->toContain('deps: copied vendor from the live release, so Composer only installs what changed')
            ->and(File::get("{$release}/vendor/composer/installed.json"))->toBe('{"packages":[]}');

        File::put("{$release}/vendor/composer/installed.json", 'mine');

        expect(dependencyReuseShell($step(), $release, $bin))->toBe('')
            ->and(File::get("{$release}/vendor/composer/installed.json"))->toBe('mine');

        File::deleteDirectory("{$release}/vendor");
        File::put("{$release}/composer.json", '{"config":{"vendor-dir":"lib"}}');

        expect(dependencyReuseShell($step(), $release, $bin))->toBe('')
            ->and(File::exists("{$release}/vendor"))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});
