<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\Application;
use App\Stacks\EncoreGateway;
use App\Stacks\RustManifest;

final class RuntimeDetector
{
    private const JAVA_TOOLCHAIN = '/(?:jvmToolchain\(\s*(\d+)\s*\)|JavaLanguageVersion\.of\(\s*(\d+)\s*\))/';

    private const JAVA_BUILDS = [
        'pom.xml' => ['/<(?:maven\.compiler\.release|java\.version|maven\.compiler\.target|maven\.compiler\.source|release|source|target)>\s*(?:1\.)?(\d+)[^<]*<\/[^>]+>/'],
        'build.gradle.kts' => [self::JAVA_TOOLCHAIN, '/(?:source|target)Compatibility\s*=\s*(?:JavaVersion\.VERSION_(?:1_)?(\d+)|[\'"](?:1\.)?(\d+)[^\'"]*[\'"])/'],
        'build.gradle' => [self::JAVA_TOOLCHAIN, '/(?:source|target)Compatibility\s*=\s*(?:JavaVersion\.VERSION_(?:1_)?(\d+)|[\'"](?:1\.)?(\d+)[^\'"]*[\'"]|(?:1\.)?(\d+)(?:\.\d+)*)/'],
    ];

    public const SOURCES = [
        'php' => '.tool-versions or require.php in composer.json',
        'nodejs' => '.tool-versions, .nvmrc, .node-version or engines.node in package.json',
        'bun' => '.tool-versions, packageManager or engines.bun in package.json',
        'deno' => '.tool-versions or .dvmrc',
        'ruby' => '.tool-versions, .ruby-version or the ruby line in Gemfile',
        'python' => '.tool-versions, .python-version, pyproject.toml or runtime.txt',
        'go' => '.tool-versions or go.mod',
        'java' => '.tool-versions, .java-version, .sdkmanrc, system.properties, pom.xml or build.gradle',
        'rust' => '.tool-versions, rust-toolchain.toml, rust-toolchain or rust-version in Cargo.toml',
    ];

    private const TOOL_NAMES = ['php' => 'php', 'node' => 'nodejs', 'nodejs' => 'nodejs', 'bun' => 'bun', 'deno' => 'deno', 'ruby' => 'ruby', 'python' => 'python', 'golang' => 'go', 'go' => 'go', 'java' => 'java', 'rust' => 'rust'];

    private const NODE_CODENAMES = ['argon' => '4', 'boron' => '6', 'carbon' => '8', 'dubnium' => '10', 'erbium' => '12', 'fermium' => '14', 'gallium' => '16', 'hydrogen' => '18', 'iron' => '20', 'jod' => '22', 'krypton' => '24'];

    public function __construct(private readonly Catalog $catalog) {}

    public function detect(Application $application, RepositoryFacts $facts): Detection
    {
        $tooling = JsTooling::for($application, $facts);
        $notes = [];
        $declared = $this->toolVersions($facts, $notes);
        $runtimes = $this->runtimes($application, $tooling);
        $requirements = [];

        foreach ($runtimes as $runtime) {
            $requirement = $declared[$runtime] ?? $this->fromRuntimeFiles($runtime, $facts, $notes);

            if ($requirement !== null) {
                $requirements[$runtime] = $requirement;
            }
        }

        $limits = in_array('php', $runtimes, true) ? $this->composerLimits($facts, $notes) : [];

        return new Detection($runtimes, $requirements, $tooling, $notes, $limits === [] ? [] : ['php' => $limits]);
    }

    /**
     * @param  list<string>  $notes
     * @return list<Limit>
     */
    private function composerLimits(RepositoryFacts $facts, array &$notes): array
    {
        if ($facts->file(RepositoryProbe::COMPOSER_LOCK) === null) {
            return [];
        }

        $lock = $facts->json(RepositoryProbe::COMPOSER_LOCK);

        if (!is_array($lock) || !is_array($lock['packages'] ?? null)) {
            $notes[] = 'composer.lock could not be read, so PHP was chosen from composer.json alone.';

            return [];
        }

        $limits = [];

        foreach ($lock['packages'] as $package) {
            $php = is_array($package) ? ($package['require']['php'] ?? null) : null;

            if (is_string($php) && trim($php) !== '' && is_string($package['name'] ?? null)) {
                $limits[] = new Limit($package['name'], ltrim((string) ($package['version'] ?? ''), 'v'), trim($php));
            }
        }

        return $limits;
    }

    /**
     * @return list<string>
     */
    private function runtimes(Application $application, ?JsTooling $tooling): array
    {
        $serving = $application->type?->runtime($application->js_runtime);

        return array_values(array_unique([...($serving === null ? [] : [$serving]), ...($tooling === null ? [] : [$tooling->runtime()])]));
    }

    /**
     * @param  list<string>  $notes
     * @return array<string, Requirement>
     */
    private function toolVersions(RepositoryFacts $facts, array &$notes): array
    {
        $found = [];

        foreach (preg_split('/\r\n|\n|\r/', (string) $facts->file('.tool-versions')) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim((string) preg_replace('/#.*$/', '', $line))) ?: [];
            $runtime = self::TOOL_NAMES[$parts[0] ?? ''] ?? null;
            $value = $parts[1] ?? '';

            if ($runtime === null || $value === '' || isset($found[$runtime])) {
                continue;
            }

            if ($runtime === 'java' && preg_match('/^(?:[a-z]+-)?(\d+)/', $value, $java) === 1) {
                $found[$runtime] = new Requirement($runtime, $java[1], $value, '.tool-versions', '.tool-versions', 'npm');

                continue;
            }

            if (preg_match('/^v?\d/', $value) !== 1) {
                $notes[] = "Ignored {$parts[0]} {$value} in .tool-versions, because it is not a version number.";

                continue;
            }

            $found[$runtime] = new Requirement($runtime, ltrim($value, 'v'), $value, '.tool-versions', '.tool-versions', 'npm');
        }

        return $found;
    }

    /**
     * @param  list<string>  $notes
     */
    private function fromRuntimeFiles(string $runtime, RepositoryFacts $facts, array &$notes): ?Requirement
    {
        return match ($runtime) {
            'php' => $this->composerPhp($facts),
            'nodejs' => $this->nodeFile($facts, '.nvmrc', $notes) ?? $this->nodeFile($facts, '.node-version', $notes) ?? $this->engine($facts, 'node', 'nodejs'),
            'bun' => $this->bunPackageManager($facts) ?? $this->engine($facts, 'bun', 'bun'),
            'deno' => $this->firstLine($facts, '.dvmrc', 'deno'),
            'ruby' => $this->rubyVersion($facts) ?? $this->gemfileRuby($facts),
            'python' => $this->pythonVersion($facts, $notes) ?? $this->requiresPython($facts) ?? $this->poetryPython($facts) ?? $this->runtimeTxt($facts),
            'go' => $this->goMod($facts) ?? $this->encoreGateway($facts),
            'java' => $this->javaVersion($facts),
            'rust' => $this->rustToolchain($facts) ?? $this->cargoRust($facts),
            default => null,
        };
    }

    private function rustToolchain(RepositoryFacts $facts): ?Requirement
    {
        [$file, $field] = $facts->has('rust-toolchain.toml') ? ['rust-toolchain.toml', 'the channel in rust-toolchain.toml'] : ['rust-toolchain', 'rust-toolchain'];
        $raw = (string) $facts->file($file);
        $channel = str_contains($raw, '[toolchain]') ? ($facts->toml($file, 'toolchain')['channel'] ?? '') : (preg_split('/\r\n|\n|\r/', trim($raw))[0] ?? '');
        $channel = is_string($channel) ? trim($channel) : '';

        return preg_match('/^\d+\.\d+(?:\.\d+)?$/', $channel) === 1 ? new Requirement('rust', $channel, $channel, $file, $field, 'npm') : null;
    }

    private function cargoRust(RepositoryFacts $facts): ?Requirement
    {
        $manifest = RustManifest::from($facts);

        if ($manifest === null) {
            return null;
        }

        if (preg_match('/^\d+\.\d+(?:\.\d+)?$/', (string) $manifest->rustVersion) === 1) {
            return new Requirement('rust', '>=' . $manifest->rustVersion, 'rust-version = "' . $manifest->rustVersion . '"', 'Cargo.toml', 'rust-version in Cargo.toml', 'npm');
        }

        return $manifest->edition === '2024' ? new Requirement('rust', '>=1.85', 'edition = "2024"', 'Cargo.toml', 'the 2024 edition in Cargo.toml', 'npm') : null;
    }

    private function composerPhp(RepositoryFacts $facts): ?Requirement
    {
        $php = $facts->json('composer.json')['require']['php'] ?? null;

        return is_string($php) && trim($php) !== ''
            ? new Requirement('php', trim($php), trim($php), 'composer.json', 'require.php in composer.json', 'composer')
            : null;
    }

    /**
     * @param  list<string>  $notes
     */
    private function nodeFile(RepositoryFacts $facts, string $file, array &$notes): ?Requirement
    {
        $raw = trim(explode("\n", (string) $facts->file($file))[0]);

        if ($raw === '') {
            return null;
        }

        $lower = strtolower($raw);

        $constraint = match (true) {
            in_array($lower, ['node', 'stable', 'latest', 'current'], true) => $this->catalog->newestLine('nodejs'),
            $lower === 'lts/*' => $this->catalog->recommendedLine('nodejs'),
            str_starts_with($lower, 'lts/') => self::NODE_CODENAMES[substr($lower, 4)] ?? null,
            preg_match('/^v?\d/', $raw) === 1 => ltrim($raw, 'v'),
            default => null,
        };

        if ($constraint === null) {
            $notes[] = "Ignored {$file}, because {$raw} is not a Node.js version Coresmith knows.";

            return null;
        }

        return new Requirement('nodejs', $constraint, $raw, $file, $file, 'npm');
    }

    private function engine(RepositoryFacts $facts, string $engine, string $runtime): ?Requirement
    {
        $value = $facts->json('package.json')['engines'][$engine] ?? null;

        return is_string($value) && trim($value) !== ''
            ? new Requirement($runtime, trim($value), trim($value), 'package.json', "engines.{$engine} in package.json", 'npm')
            : null;
    }

    private function bunPackageManager(RepositoryFacts $facts): ?Requirement
    {
        $declared = (string) ($facts->json('package.json')['packageManager'] ?? '');

        if (preg_match('/^bun@(\d+\.\d+\.\d+)/', $declared, $matches) !== 1) {
            return null;
        }

        return new Requirement('bun', $matches[1], $declared, 'package.json', 'packageManager in package.json', 'npm');
    }

    private function firstLine(RepositoryFacts $facts, string $file, string $runtime): ?Requirement
    {
        $raw = trim(explode("\n", (string) $facts->file($file))[0]);

        return preg_match('/^v?\d/', $raw) === 1 ? new Requirement($runtime, ltrim($raw, 'v'), $raw, $file, $file, 'npm') : null;
    }

    private function rubyVersion(RepositoryFacts $facts): ?Requirement
    {
        $raw = trim(explode("\n", (string) $facts->file('.ruby-version'))[0]);
        $version = (string) preg_replace('/^ruby-/', '', $raw);

        return preg_match('/^\d/', $version) === 1 ? new Requirement('ruby', $version, $raw, '.ruby-version', '.ruby-version', 'gem') : null;
    }

    private function javaVersion(RepositoryFacts $facts): ?Requirement
    {
        $sources = [
            ['.java-version', '/^\s*(?:[a-z]+-)?(\d+)\S*/m', false],
            ['.sdkmanrc', '/^\s*java\s*=\s*(\d+)\S*/m', false],
            ['system.properties', '/^\s*java\.runtime\.version\s*=\s*(?:1\.)?(\d+)\S*/m', false],
        ];

        foreach (['', '*/'] as $folder) {
            foreach (self::JAVA_BUILDS as $build => $patterns) {
                foreach ($folder === '' ? [$build => null] : $facts->matching($folder . $build) as $file => $content) {
                    foreach ($patterns as $pattern) {
                        $sources[] = [$file, $pattern, $pattern !== self::JAVA_TOOLCHAIN];
                    }
                }
            }
        }

        foreach ($sources as [$file, $pattern, $floor]) {
            if (preg_match($pattern, (string) $facts->file($file), $matches) === 1) {
                $line = (string) (array_values(array_filter(array_slice($matches, 1), fn(string $part): bool => $part !== ''))[0] ?? '');

                if ($line !== '') {
                    return new Requirement('java', $floor ? $this->javaFloor($line) : $line, trim($matches[0]), $file, $file, 'npm');
                }
            }
        }

        return null;
    }

    private function javaFloor(string $line): string
    {
        $offered = array_map(fn(array $version): int => (int) $version['line'], (array) config('coresmith.runtimes.java.versions'));
        sort($offered);

        foreach ($offered as $candidate) {
            if ($candidate >= (int) $line) {
                return (string) $candidate;
            }
        }

        return $line;
    }

    private function goMod(RepositoryFacts $facts): ?Requirement
    {
        $mod = (string) $facts->file('go.mod');
        $go = preg_match('/^\s*go\s+(\d+\.\d+(?:\.\d+)?)(?:(?:rc|beta)\d+)?\s*(?:\/\/.*)?$/m', $mod, $line) === 1 ? $line[1] : null;
        $toolchain = preg_match('/^\s*toolchain\s+go(\d+\.\d+(?:\.\d+)?)(?:(?:rc|beta)\d+)?\s*(?:\/\/.*)?$/m', $mod, $pin) === 1 ? $pin[1] : null;
        $padded = fn(string $version): string => implode('.', array_pad(explode('.', $version), 3, '0'));

        if ($toolchain !== null && ($go === null || version_compare($padded($toolchain), $padded($go), '>'))) {
            return new Requirement('go', '>=' . $toolchain, 'go' . $toolchain, 'go.mod', 'the toolchain line in go.mod', 'npm');
        }

        return $go === null ? null : new Requirement('go', '>=' . $go, 'go ' . $go, 'go.mod', 'the go line in go.mod', 'npm');
    }

    private function encoreGateway(RepositoryFacts $facts): ?Requirement
    {
        return EncoreGateway::from($facts)->codeless() ? new Requirement('go', '>=' . EncoreGateway::SDK_GO, 'go ' . EncoreGateway::SDK_GO, 'encore.gateway.json', "Encore's SDK " . EncoreGateway::SDK, 'npm') : null;
    }

    /**
     * @param  list<string>  $notes
     */
    private function pythonVersion(RepositoryFacts $facts, array &$notes): ?Requirement
    {
        $lines = preg_grep('/^\s*(?:#.*)?$/', preg_split('/\r\n|\n|\r/', (string) $facts->file('.python-version')) ?: [], PREG_GREP_INVERT);
        $raw = trim((string) reset($lines));

        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(?:cpython[-@])?(\d+(?:\.\d+){0,2})$/i', $raw, $matches) !== 1) {
            $notes[] = "Ignored .python-version, because {$raw} is not a Python version Coresmith knows.";

            return null;
        }

        return new Requirement('python', $matches[1], $raw, '.python-version', '.python-version', 'npm');
    }

    private function requiresPython(RepositoryFacts $facts): ?Requirement
    {
        $value = $facts->toml('pyproject.toml', 'project')['requires-python'] ?? null;

        return is_string($value) && trim($value) !== ''
            ? new Requirement('python', trim($value), trim($value), 'pyproject.toml', 'requires-python in pyproject.toml', 'pip')
            : null;
    }

    private function poetryPython(RepositoryFacts $facts): ?Requirement
    {
        $value = $facts->toml('pyproject.toml', 'tool.poetry.dependencies')['python'] ?? null;

        return is_string($value) && trim($value) !== ''
            ? new Requirement('python', trim($value), trim($value), 'pyproject.toml', 'the python line in pyproject.toml', 'npm')
            : null;
    }

    private function runtimeTxt(RepositoryFacts $facts): ?Requirement
    {
        $raw = trim(explode("\n", (string) $facts->file('runtime.txt'))[0]);

        return preg_match('/^python-(\d+\.\d+(?:\.\d+)?)$/', $raw, $matches) === 1
            ? new Requirement('python', $matches[1], $raw, 'runtime.txt', 'runtime.txt', 'npm')
            : null;
    }

    private function gemfileRuby(RepositoryFacts $facts): ?Requirement
    {
        if (preg_match('/^\s*ruby\s+["\']([^"\']+)["\']/m', (string) $facts->file('Gemfile'), $matches) !== 1) {
            return null;
        }

        return new Requirement('ruby', trim($matches[1]), trim($matches[1]), 'Gemfile', 'the ruby line in Gemfile', 'gem');
    }
}
