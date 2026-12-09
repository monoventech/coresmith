<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Exceptions\ReleaseFeedUnavailable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

final readonly class ReleaseFeeds
{
    private const STABLE = '/^\d+(?:\.\d+){0,3}\z/';

    public function __construct(private Catalog $catalog) {}

    /**
     * @return array<string, string|null>
     */
    public function fetch(string $runtime): array
    {
        $releases = match ($runtime) {
            'php' => array_fill_keys(array_map('strval', array_keys($this->json('https://www.php.net/releases/index.php?json&version=8&max=1000'))), null),
            'nodejs' => $this->node(),
            'bun' => $this->github('oven-sh/bun', 'bun-v', ['bun-linux-x64.zip', 'bun-linux-aarch64.zip']),
            'deno' => $this->github('denoland/deno', 'v', ['deno-x86_64-unknown-linux-gnu.zip', 'deno-aarch64-unknown-linux-gnu.zip']),
            'ruby' => $this->ruby(),
            'python' => $this->python(),
            'go' => $this->go(),
            'java' => $this->java(),
            'rust' => $this->rust(),
            default => throw new ReleaseFeedUnavailable("Coresmith has no release list for {$runtime}."),
        };

        $stable = array_filter($releases, fn(int|string $version): bool => preg_match(self::STABLE, (string) $version) === 1, ARRAY_FILTER_USE_KEY);

        if ($stable === []) {
            throw new ReleaseFeedUnavailable("The {$runtime} release list had no stable versions.");
        }

        uksort($stable, fn(int|string $a, int|string $b): int => version_compare((string) $b, (string) $a));

        return $stable;
    }

    /**
     * @return array<string, null>
     */
    private function node(): array
    {
        $releases = [];

        foreach ($this->json('https://nodejs.org/dist/index.json') as $release) {
            $files = is_array($release) ? (array) ($release['files'] ?? []) : [];

            if (in_array('linux-x64', $files, true) && in_array('linux-arm64', $files, true)) {
                $releases[ltrim((string) $release['version'], 'v')] = null;
            }
        }

        return $releases;
    }

    /**
     * @param  list<string>  $assets
     * @return array<string, null>
     */
    private function github(string $repository, string $prefix, array $assets): array
    {
        $releases = [];

        foreach ($this->json("https://api.github.com/repos/{$repository}/releases?per_page=100", ['Accept' => 'application/vnd.github+json']) as $release) {
            $tag = is_array($release) ? (string) ($release['tag_name'] ?? '') : '';

            if ($tag === '' || ($release['draft'] ?? true) !== false || ($release['prerelease'] ?? true) !== false || !str_starts_with($tag, $prefix)) {
                continue;
            }

            if (array_diff($assets, array_column((array) ($release['assets'] ?? []), 'name')) === []) {
                $releases[substr($tag, strlen($prefix))] = null;
            }
        }

        return $releases;
    }

    /**
     * @return array<string, null>
     */
    private function ruby(): array
    {
        preg_match_all('/\sruby-(\d+\.\d+\.\d+)\.(x86_64|arm64)_linux\.tar\.gz$/m', $this->get(AsdfManager::RUBY_BUILDS . '/SHA256SUMS')->body(), $matches, PREG_SET_ORDER);

        return self::onBoth(array_map(fn(array $match): array => [$match[1], $match[2]], $matches), ['x86_64', 'arm64']);
    }

    /**
     * @return array<string, null>
     */
    private function python(): array
    {
        $builds = [];

        foreach ($this->json('https://raw.githubusercontent.com/astral-sh/uv/' . config('coresmith.uv.version') . '/crates/uv-python-managed/download-metadata.json') as $build) {
            if (!is_array($build) || ($build['name'] ?? null) !== 'cpython' || ($build['os'] ?? null) !== 'linux' || ($build['libc'] ?? null) !== 'gnu' || (string) ($build['prerelease'] ?? '') !== '' || ($build['variant'] ?? null) !== null || ($build['arch']['variant'] ?? null) !== null) {
                continue;
            }

            $builds[] = ["{$build['major']}.{$build['minor']}.{$build['patch']}", (string) ($build['arch']['family'] ?? '')];
        }

        return self::onBoth($builds, ['x86_64', 'aarch64']);
    }

    /**
     * @return array<string, null>
     */
    private function go(): array
    {
        $releases = [];

        foreach ($this->json('https://go.dev/dl/?mode=json&include=all') as $release) {
            if (!is_array($release) || ($release['stable'] ?? false) !== true) {
                continue;
            }

            $arches = array_column(array_filter((array) ($release['files'] ?? []), fn(mixed $file): bool => is_array($file) && ($file['os'] ?? null) === 'linux' && ($file['kind'] ?? null) === 'archive'), 'arch');

            if (in_array('amd64', $arches, true) && in_array('arm64', $arches, true)) {
                $releases[substr((string) $release['version'], 2)] = null;
            }
        }

        return $releases;
    }

    /**
     * @return array<string, string>
     */
    private function java(): array
    {
        $releases = [];

        foreach ($this->catalog->listedLines('java') as $major) {
            $x64 = $this->temurin($major, 'x64');

            foreach ($this->temurin($major, 'aarch64') as $version => $build) {
                if (($x64[$version] ?? null) === $build) {
                    $releases[$version] = $build;
                }
            }
        }

        return $releases;
    }

    /**
     * @return array<string, string>
     */
    private function temurin(string $major, string $architecture): array
    {
        $range = rawurlencode("[{$major}," . ((int) $major + 1) . ')');
        $releases = [];

        foreach ((array) ($this->json("https://api.adoptium.net/v3/info/release_names?architecture={$architecture}&heap_size=normal&image_type=jdk&os=linux&page=0&page_size=50&project=jdk&release_type=ga&semver=false&sort_method=DEFAULT&sort_order=DESC&vendor=eclipse&version={$range}")['releases'] ?? []) as $name) {
            if (preg_match('/^jdk-(\d+(?:\.\d+){0,3})\+(\d+)\z/', (string) $name, $match) === 1 && str_starts_with("{$match[1]}.", "{$major}.")) {
                $releases[$match[1]] = $match[2];
            }
        }

        return $releases;
    }

    /**
     * @return array<string, null>
     */
    private function rust(): array
    {
        preg_match_all('#/channel-rust-(\d+\.\d+\.\d+)\.toml$#m', $this->get('https://static.rust-lang.org/manifests.txt')->body(), $matches);

        return array_fill_keys($matches[1], null);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $builds
     * @param  list<string>  $architectures
     * @return array<string, null>
     */
    private static function onBoth(array $builds, array $architectures): array
    {
        $found = [];

        foreach ($builds as [$version, $architecture]) {
            $found[$version][$architecture] = true;
        }

        return array_map(fn(): null => null, array_filter($found, fn(array $built): bool => array_diff($architectures, array_keys($built)) === []));
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<array-key, mixed>
     */
    private function json(string $url, array $headers = []): array
    {
        $data = $this->get($url, $headers)->json();

        if (!is_array($data)) {
            throw new ReleaseFeedUnavailable(parse_url($url, PHP_URL_HOST) . " sent a release list Coresmith doesn't understand.");
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function get(string $url, array $headers = []): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        try {
            $response = Http::timeout(30)->connectTimeout(10)->withUserAgent('Coresmith')->withHeaders($headers)->get($url);
        } catch (Throwable) {
            throw new ReleaseFeedUnavailable("Coresmith couldn't reach {$host}.");
        }

        if (!$response->successful()) {
            throw new ReleaseFeedUnavailable("{$host} answered {$response->status()}.");
        }

        return $response;
    }
}
