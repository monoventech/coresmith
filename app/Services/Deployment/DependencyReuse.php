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

    public static function applies(Application $application, Stack $stack): bool
    {
        return ($application->type === ApplicationType::Php && $stack->present('composer.json') !== false)
            || $application->type === ApplicationType::Ruby
            || $stack->tooling !== null;
    }

    /**
     * @param  list<string>  $steps
     * @return array<string, string>
     */
    public function candidates(Application $application, Stack $stack, array $steps, string $live, ?Stack $liveStack): array
    {
        $candidates = [];

        if ($application->type === ApplicationType::Php && $stack->present('composer.json') !== false) {
            $candidates['vendor'] = self::missing($live, 'vendor') . ' && ! grep -q ' . escapeshellarg('"vendor-dir"') . ' composer.json 2>/dev/null';
        }

        $abi = $application->type === ApplicationType::Ruby ? self::rubyAbi($stack, $liveStack) : null;

        if ($abi !== null) {
            $candidates["vendor/bundle/ruby/{$abi}"] = self::missing($live, "vendor/bundle/ruby/{$abi}");
        }

        if (!self::sameJs($stack, $liveStack)) {
            return $candidates;
        }

        if ($application->framework === 'nextjs') {
            $candidates[self::NEXT_CACHE] = self::missing($live, self::NEXT_CACHE);
        }

        if (in_array($stack->tooling?->install()[0], $steps, true)) {
            $candidates['node_modules'] = self::missing($live, 'node_modules') . ' && [ "$(inputs ' . escapeshellarg($live) . ')" = "$(inputs .)" ]';
        }

        return $candidates;
    }

    /**
     * @param  array<string, string>  $candidates
     */
    public function probe(array $candidates): string
    {
        $checks = array_map(fn(string $path, string $test): string => "if {$test}; then echo " . escapeshellarg($path) . '; fi', array_keys($candidates), $candidates);

        return implode('; ', [...(isset($candidates['node_modules']) ? [self::inputs()] : []), ...$checks]);
    }

    /**
     * @param  list<string>  $steps
     * @param  list<string>  $copies
     */
    public function plan(Stack $stack, array $steps, string $live, array $copies): ReusePlan
    {
        $clean = $stack->tooling?->install()[0];
        $index = $clean === null ? false : array_search($clean, $steps, true);

        if ($index !== false && in_array('node_modules', $copies, true)) {
            $steps[$index] = $stack->tooling?->manager === 'npm' && $stack->tooling->locked ? 'npm install --no-audit --no-fund' : $clean;
        }

        return new ReusePlan(
            [...array_map(fn(string $path): string => self::copy($live, $path), $copies), ...$steps],
            $copies,
            'rm -rf -- ' . implode(' ', array_map(escapeshellarg(...), $copies)),
            array_map(self::message(...), $copies),
        );
    }

    private static function missing(string $live, string $path): string
    {
        return '[ -d ' . escapeshellarg("{$live}/{$path}") . ' ] && [ ! -e ' . escapeshellarg($path) . ' ]';
    }

    private static function copy(string $live, string $path): string
    {
        $parent = dirname($path);

        return ($parent === '.' ? '' : 'mkdir -p ' . escapeshellarg($parent) . ' && ') . 'cp -a --reflink=auto ' . escapeshellarg("{$live}/{$path}") . ' ' . escapeshellarg($path);
    }

    private static function message(string $path): string
    {
        return match ($path) {
            'vendor' => 'deps: copying vendor from the live release, so Composer only installs what changed',
            'node_modules' => "deps: package.json and the lock file haven't changed, so the live release's node_modules is copied",
            self::NEXT_CACHE => "deps: copying Next.js's build cache from the live release",
            default => 'deps: copying the gems from the live release, so Bundler only installs what changed',
        };
    }

    private static function inputs(): string
    {
        $files = implode(' ', array_map(escapeshellarg(...), self::JS_FILES));
        $folders = implode(' ', array_map(escapeshellarg(...), self::JS_FOLDERS));

        return "inputs() { (cd \"\$1\" && for f in {$files}; do if [ -f \"\$f\" ]; then printf '%s ' \"\$f\"; sha256sum < \"\$f\"; fi; done; for d in {$folders}; do if [ -d \"\$d\" ]; then find \"\$d\" -type f -print0 | sort -z | xargs -0 -r sha256sum; fi; done); }";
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
