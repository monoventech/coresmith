<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Models\Application;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Deployment\ReleasePaths;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\NativeRustTools;
use App\Services\Runtime\NativeTools;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;

final readonly class Rust implements Language
{
    public const BIN = '.coresmith/bin';

    public const TARGET = '"$HOME/.cache/coresmith/target"';

    public const STEP_SECONDS = 1500;

    public function __construct(private AsdfManager $asdf, private JsCommands $js, private RustDetection $detection, private RustChecks $checks) {}

    public function install(Application $application, Stack $stack): array
    {
        $tooling = RustTooling::fromArray($stack->languageTooling);
        $cargo = $this->cargo($stack);

        if ($tooling === null || $cargo === null) {
            return [];
        }

        return [$cargo . ' fetch' . ($tooling->locked ? ' --locked' : ''), ...$this->js->install($stack)];
    }

    public function build(Application $application, Stack $stack): array
    {
        $tooling = RustTooling::fromArray($stack->languageTooling);
        $cargo = $this->cargo($stack);

        if ($tooling === null || $cargo === null || $tooling->binaries === []) {
            return [];
        }

        $packages = array_values(array_unique($tooling->binaries));
        $build = $cargo . ' build --release' . ($tooling->locked ? ' --locked' : '')
            . implode('', array_map(fn(string $package): string => ' -p ' . escapeshellarg($package), $packages))
            . implode('', array_map(fn(string $binary): string => ' --bin ' . escapeshellarg($binary), array_keys($tooling->binaries)));
        $copy = 'mkdir -p ' . self::BIN . implode('', array_map(fn(string $binary): string => ' && cp ' . self::TARGET . '/release/' . escapeshellarg($binary) . ' ' . self::BIN . '/' . escapeshellarg($binary), array_keys($tooling->binaries)));

        return [...$this->js->build($application, $stack), $build, $copy];
    }

    public function migrations(Application $application, Stack $stack): array
    {
        $binary = RustTooling::fromArray($stack->languageTooling)?->web;
        $migration = RustFrameworks::migration((string) $application->framework);

        return $binary === null || $migration === '' ? [] : [self::BIN . '/' . escapeshellarg($binary) . ' ' . $migration];
    }

    public function releaseChecks(Application $application, ReleasePaths $paths, string $release): array
    {
        $binary = $this->saved($application)?->web;

        return $binary === null ? [] : [self::BIN . "/{$binary}" => 'test -x ' . escapeshellarg($paths->appDirectory($release) . '/' . self::BIN . "/{$binary}")];
    }

    public function webCommand(Application $application): ?string
    {
        $tooling = $this->saved($application);

        if ($tooling?->web === null) {
            return null;
        }

        $paths = new ReleasePaths($application);
        $arguments = RustFrameworks::arguments((string) $application->framework);

        return $paths->appDirectory($paths->current()) . '/' . self::BIN . '/' . $tooling->web
            . ($arguments === '' ? '' : ' ' . $arguments)
            . ($tooling->flag === null ? '' : ' ' . $tooling->flag);
    }

    public function usesFpm(): bool
    {
        return false;
    }

    public function stepSeconds(): int
    {
        return self::STEP_SECONDS;
    }

    public function route(Application $application): Route
    {
        return $this->saved($application)?->grpc === true ? Route::ReverseProxyHttp2 : Route::ReverseProxy;
    }

    public function storageSeed(): StorageSeed
    {
        return StorageSeed::FromRelease;
    }

    public function initialEnvironment(?string $framework): array
    {
        return match ($framework) {
            'laravel-rust' => ['APP_KEY' => 'base64:' . base64_encode(random_bytes(32))],
            'loco' => ['JWT_SECRET' => bin2hex(random_bytes(32))],
            'rocket' => ['ROCKET_SECRET_KEY' => base64_encode(random_bytes(32))],
            default => [],
        };
    }

    public function processEnvironment(Application $application): array
    {
        return RustFrameworks::environment((string) $application->framework);
    }

    public function listenEnvironment(Application $application): array
    {
        $port = (string) $application->base_port;
        $domain = $application->openableDomain();
        $values = ['host' => '127.0.0.1', 'port' => $port, 'address' => "127.0.0.1:{$port}", 'url' => $domain === null ? "http://127.0.0.1:{$port}" : "https://{$domain}"];

        return [
            'PORT' => $port,
            'HOST' => '127.0.0.1',
            ...array_map(fn(string $kind): string => $values[$kind], $this->saved($application)?->listen ?? []),
            ...array_map(fn(string $kind): string => $values[$kind] ?? $port, RustFrameworks::listen((string) $application->framework)),
        ];
    }

    public function detect(RepositoryFacts $facts): ?array
    {
        return $this->detection->detect($facts);
    }

    public function checks(Application $choice, string $framework, RepositoryFacts $facts, ?string $arch): array
    {
        $binary = $choice->main_package;

        return $this->checks->checks(is_string($binary) && $binary !== '' ? $binary : null, $facts);
    }

    public function versionDoubt(RepositoryFacts $facts, ?ResolvedRuntime $runtime): ?string
    {
        return null;
    }

    public function cronExample(Application $application): string
    {
        $tooling = $this->saved($application);
        $others = array_values(array_diff(array_keys($tooling?->binaries ?? []), [(string) $tooling?->web]));

        return $others[0] ?? 'cleanup';
    }

    public function tooling(Application $application, RepositoryFacts $facts): array
    {
        $manifest = RustManifest::from($facts);
        $binaries = $manifest === null ? [] : RustDetection::binaries($facts, $manifest);
        $source = new RustSource($facts->rustLines);
        $chosen = is_string($application->main_package) && isset($binaries[$application->main_package]) ? $application->main_package : null;
        $web = $chosen ?? $this->detection->web($source, $binaries)[0] ?? null;
        $path = $web === null ? null : $binaries[$web]['path'];

        return (new RustTooling(
            array_map(fn(array $binary): string => $binary['package'], $binaries),
            $web,
            $facts->has('Cargo.lock'),
            $source->variables(),
            $path === null ? null : $source->flag($path),
            $path !== null && $source->grpcOnly($path),
        ))->toArray();
    }

    public function pathDirectories(string $appDirectory): array
    {
        return [$appDirectory . '/' . self::BIN];
    }

    public function nativeTools(): ?NativeTools
    {
        return app(NativeRustTools::class);
    }

    public function frameworkLabel(string $framework): ?string
    {
        return RustFrameworks::label($framework);
    }

    public function explain(string $phase, string $output, Stack $stack): ?string
    {
        if ($phase === DeploymentPhases::BUILD && preg_match('/^error(?:\[E\d+\])?: (.+)\R\s*--> ([\w.\/-]+\.rs):(\d+):\d+/m', $output, $error) === 1) {
            return "The Rust build stopped at {$error[2]} line {$error[3]}: {$error[1]}. Fix it, then deploy again.";
        }

        if (preg_match('/the lock file .* needs to be updated but --locked was passed/', $output) === 1) {
            return "Cargo.lock doesn't match Cargo.toml. Run cargo update, commit Cargo.lock, then deploy again.";
        }

        if ($phase === DeploymentPhases::BUILD && preg_match('/\(signal: 9, SIGKILL: kill\)/', $output) === 1) {
            return 'The server ran out of memory while Rust compiled the app. Add CARGO_BUILD_JOBS=1 to the environment variables so Cargo builds one crate at a time, or move the app to a server with more memory, then deploy again.';
        }

        if ($phase === DeploymentPhases::DEPENDENCIES && preg_match('/failed to (?:authenticate when downloading|fetch into|clone into) .*?(\S+:\/\/\S+|git@\S+)/', $output, $repository) === 1) {
            return "Cargo couldn't fetch {$repository[1]}, which looks private. Vendor the app's dependencies with cargo vendor and commit them, or make the repository public, then deploy again.";
        }

        return null;
    }

    private function cargo(Stack $stack): ?string
    {
        $version = $stack->versions()['rust'] ?? null;

        if ($version === null) {
            return null;
        }

        $bin = dirname($this->asdf->binaryPath('rust', $version, 'cargo'));

        return 'PATH=' . escapeshellarg($bin) . ':"$PATH" CARGO_TARGET_DIR=' . self::TARGET . ' ' . escapeshellarg($bin . '/cargo');
    }

    private function saved(Application $application): ?RustTooling
    {
        $data = ((array) $application->stack)['language_tooling'] ?? null;

        return RustTooling::fromArray(is_array($data) ? $data : null);
    }
}
