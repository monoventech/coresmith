<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks\JsPresets;

use App\Services\Detection\Blocker;
use App\Services\Runtime\JsTooling;
use App\Services\Runtime\RepositoryFacts;
use App\Stacks\JavaScriptDetection;
use App\Stacks\Proposal;

abstract class ServerPreset extends JsPreset
{
    public const ENTRIES = [
        'src/index.ts', 'src/index.js', 'src/server.ts', 'src/server.js', 'src/app.ts', 'src/app.js', 'src/main.ts', 'src/main.js',
        'index.ts', 'index.js', 'server.ts', 'server.js', 'app.ts', 'app.js', 'main.ts', 'main.js', 'bin/www',
    ];

    private const RUNTIME_LABELS = ['bun' => 'Bun', 'node' => 'Node', 'deno' => 'Deno'];

    public function serves(): bool
    {
        return true;
    }

    public function claims(RepositoryFacts $facts, string $build): bool
    {
        return is_string($facts->json('package.json')['dependencies'][$this->package()] ?? null);
    }

    public function propose(RepositoryFacts $facts, string $runtime, array $sources, ?string $output): array
    {
        $runtimes = $this->runtimes();

        if (!in_array($runtime, $runtimes, true)) {
            $runtime = $runtimes[0];
            $sources['js_runtime'] = "{$this->label()} runs on " . self::RUNTIME_LABELS[$runtime];
        }

        $start = JsTooling::startScriptFor($facts);
        $entry = $start === null ? self::entryIn($facts) : null;
        $how = match (true) {
            $start !== null => ", started by its {$start} script",
            $entry !== null => ", started from {$entry}",
            default => '',
        };

        return Proposal::make('js', $this->key(), $runtime, null, [...$sources, 'framework' => "{$this->package()} in package.json{$how}"]);
    }

    public function main(RepositoryFacts $facts): ?string
    {
        return JsTooling::startScriptFor($facts) === null ? self::entryIn($facts) : null;
    }

    public function blockers(RepositoryFacts $facts): array
    {
        $start = JsTooling::startScriptFor($facts);

        if ($start !== null) {
            $problem = JavaScriptDetection::startProblem($facts, $start);

            return $problem === null ? self::listening($facts, self::scriptFile($facts, $start)) : [new Blocker('repository', $problem, 'Change the start script in package.json so it runs the app itself.')];
        }

        $entry = self::entryIn($facts);

        return $entry === null
            ? [new Blocker('repository', 'There is no start script in package.json and no entry file Coresmith knows, such as src/index.ts or server.js.', 'Add a start script to package.json, for example ' . JavaScriptDetection::startExample($facts) . '.')]
            : self::listening($facts, $entry);
    }

    public function runtimeBlockers(RepositoryFacts $facts, string $runtime): array
    {
        $entry = $this->main($facts);

        return $runtime === 'node' && $entry !== null && preg_match('/\.[cm]?ts$/', $entry) === 1
            ? [new Blocker('js_runtime', "{$entry} is TypeScript, and Node doesn't run it without a build.", 'Pick Bun, which runs TypeScript as it is, or add a start script that runs the built JavaScript.')]
            : [];
    }

    public static function entryIn(RepositoryFacts $facts): ?string
    {
        $manifest = $facts->json('package.json');

        foreach (['main', 'module'] as $field) {
            $path = JsTooling::safeMain($manifest[$field] ?? null);

            if ($path !== null && (!in_array($path, self::ENTRIES, true) || $facts->has($path))) {
                return $path;
            }
        }

        foreach (self::ENTRIES as $path) {
            if ($facts->has($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array{port: string, line: int}|null
     */
    public static function fixedPort(string $source): ?array
    {
        $patterns = [
            '/\.listen\(\s*(\d{2,5})\s*[,)]/',
            '/\.listen\(\s*\{[^}]*?\bport\s*:\s*(\d{2,5})\b/s',
            '/\b(?:Bun\.|Deno\.)?serve\(\s*\{[^}]*?\bport\s*:\s*(\d{2,5})\b/s',
            '/\bexport\s+default\s*\{[^}]*?\bport\s*:\s*(\d{2,5})\b/s',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === 1) {
                return ['port' => $matches[1][0], 'line' => substr_count(substr($source, 0, (int) $matches[1][1]), "\n") + 1];
            }
        }

        if (preg_match_all('/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*(\d{2,5})\s*;?\s*$/m', $source, $constants, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($constants as $constant) {
                if (preg_match('/\.listen\(\s*' . preg_quote($constant[1][0], '/') . '\s*[,)]/', $source) === 1) {
                    return ['port' => $constant[2][0], 'line' => substr_count(substr($source, 0, (int) $constant[2][1]), "\n") + 1];
                }
            }
        }

        return null;
    }

    /**
     * @return list<Blocker>
     */
    private static function listening(RepositoryFacts $facts, ?string $file): array
    {
        $source = $file === null ? null : $facts->file($file);
        $fixed = $source === null ? null : self::fixedPort($source);

        return $fixed === null ? [] : [new Blocker(
            'repository',
            "{$file} listens on port {$fixed['port']} (line {$fixed['line']}), but Coresmith gives each app its own port in PORT, so visitors would get a 502.",
            "Listen on PORT instead, for example .listen(process.env.PORT ?? {$fixed['port']}).",
        )];
    }

    private static function scriptFile(RepositoryFacts $facts, string $script): ?string
    {
        $command = (string) ($facts->json('package.json')['scripts'][$script] ?? '');

        return preg_match('~(?:^|\s)(?:\./)?((?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.[cm]?[jt]s)(?:\s|$)~', $command, $matches) === 1 ? $matches[1] : null;
    }
}
