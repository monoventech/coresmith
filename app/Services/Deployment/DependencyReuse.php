<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Runtime\Stack;

final class DependencyReuse
{
    public const JS_FILES = ['package.json', 'package-lock.json', 'npm-shrinkwrap.json', 'bun.lock', 'bun.lockb', 'pnpm-lock.yaml', 'yarn.lock', '.npmrc', '.yarnrc', '.yarnrc.yml', 'bunfig.toml', 'pnpm-workspace.yaml', '.pnpmfile.cjs'];

    public const JS_FOLDERS = ['prisma', 'patches', '.yarn/patches'];

    public const JS_RUNTIMES = ['nodejs', 'bun', 'deno'];

    public const NEXT_CACHE = '.next/cache/webpack';

    /**
     * @param  list<string>  $steps
     */
    public function plan(Application $application, Stack $stack, array $steps, string $live, ?Stack $liveStack): ReusePlan
    {
        $copies = [];
        $first = [];

        if ($application->type === ApplicationType::Php && $stack->present('composer.json') !== false) {
            $copies[] = 'vendor';
            $first[] = 'if ! grep -q ' . escapeshellarg('"vendor-dir"') . ' composer.json 2>/dev/null; then ' . self::copy($live, 'vendor', 'deps: copied vendor from the live release, so Composer only installs what changed') . '; fi';
        }

        $abi = $application->type === ApplicationType::Ruby ? self::rubyAbi($stack, $liveStack) : null;

        if ($abi !== null) {
            $copies[] = "vendor/bundle/ruby/{$abi}";
            $first[] = self::copy($live, "vendor/bundle/ruby/{$abi}", 'deps: copied the gems from the live release, so Bundler only installs what changed');
        }

        if ($application->framework === 'nextjs' && self::sameJs($stack, $liveStack)) {
            $copies[] = self::NEXT_CACHE;
            $first[] = self::copy($live, self::NEXT_CACHE, "deps: copied Next.js's build cache from the live release");
        }

        $clean = $stack->tooling?->install()[0] ?? null;
        $index = $clean === null ? false : array_search($clean, $steps, true);

        if ($index !== false && self::sameJs($stack, $liveStack)) {
            $copies[] = 'node_modules';
            $steps[$index] = self::reuseNodeModules($live, (string) $clean, $stack->tooling?->manager === 'npm' && $stack->tooling->locked ? 'npm install --no-audit --no-fund' : (string) $clean);
        }

        return new ReusePlan($copies === [] ? $steps : [...$first, ...$steps], $copies, $copies === [] ? '' : 'rm -rf -- ' . implode(' ', array_map(escapeshellarg(...), $copies)));
    }

    private static function copy(string $live, string $path, string $message): string
    {
        $from = escapeshellarg("{$live}/{$path}");
        $to = escapeshellarg($path);
        $parent = dirname($path);

        return "if [ -d {$from} ] && [ ! -e {$to} ]; then " . ($parent === '.' ? '' : 'mkdir -p ' . escapeshellarg($parent) . ' && ') . "cp -a --reflink=auto {$from} {$to} && echo " . escapeshellarg($message) . '; fi';
    }

    private static function reuseNodeModules(string $live, string $clean, string $reuse): string
    {
        $from = escapeshellarg($live);
        $files = implode(' ', array_map(escapeshellarg(...), self::JS_FILES));
        $folders = implode(' ', array_map(escapeshellarg(...), self::JS_FOLDERS));
        $digest = "inputs() { (cd \"\$1\" && for f in {$files}; do if [ -f \"\$f\" ]; then printf '%s ' \"\$f\"; sha256sum < \"\$f\"; fi; done; for d in {$folders}; do if [ -d \"\$d\" ]; then find \"\$d\" -type f -print0 | sort -z | xargs -0 -r sha256sum; fi; done); }";
        $message = escapeshellarg("deps: package.json and the lock file haven't changed, so the live release's node_modules is reused");

        return "{$digest}; if [ -d {$from}/node_modules ] && [ ! -e node_modules ] && [ \"\$(inputs {$from})\" = \"\$(inputs .)\" ]; then cp -a --reflink=auto {$from}/node_modules node_modules && echo {$message} && {$reuse}; else {$clean}; fi";
    }

    private static function sameJs(Stack $stack, ?Stack $live): bool
    {
        if ($live === null || $stack->tooling === null || $live->tooling === null) {
            return false;
        }

        $runtimes = array_flip(self::JS_RUNTIMES);

        return $stack->tooling->manager === $live->tooling->manager
            && $stack->tooling->managerVersion === $live->tooling->managerVersion
            && array_intersect_key($stack->versions(), $runtimes) === array_intersect_key($live->versions(), $runtimes);
    }

    private static function rubyAbi(Stack $stack, ?Stack $live): ?string
    {
        $now = self::minor($stack->versions()['ruby'] ?? null);

        return $now !== null && $now === self::minor($live?->versions()['ruby'] ?? null) ? "{$now}.0" : null;
    }

    private static function minor(?string $version): ?string
    {
        return $version !== null && preg_match('/^(\d+\.\d+)/', $version, $matches) === 1 ? $matches[1] : null;
    }
}
