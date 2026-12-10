<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ReleaseFeedUnavailable;
use App\Models\InstanceSetting;
use App\Models\RuntimeRelease;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\ReleaseFeeds;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class RefreshRuntimeReleases implements ShouldQueue
{
    use Queueable;

    public const CHECKED = 'runtime_releases_checked_at';

    public const PYTHON_UV = 'runtime_releases_python_uv';

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public static function due(): bool
    {
        $checked = InstanceSetting::get(self::CHECKED);

        return $checked === null || CarbonImmutable::parse($checked)->lt(now()->subDay());
    }

    public function handle(ReleaseFeeds $feeds, Catalog $catalog): void
    {
        $uv = (string) config('coresmith.uv.version');
        $read = false;

        foreach (Catalog::RUNTIMES as $runtime) {
            if ($runtime === 'python' && InstanceSetting::get(self::PYTHON_UV) === $uv) {
                continue;
            }

            try {
                $releases = $feeds->fetch($runtime);
            } catch (ReleaseFeedUnavailable $e) {
                Log::warning('Coresmith could not read the newest runtime versions.', ['runtime' => $runtime, 'reason' => $e->getMessage()]);

                continue;
            }

            $this->store($catalog, $runtime, $releases);
            $read = true;

            if ($runtime === 'python') {
                InstanceSetting::put(self::PYTHON_UV, $uv);
            }
        }

        if ($read) {
            InstanceSetting::put(self::CHECKED, now()->toIso8601String());
        }
    }

    /**
     * @param  array<string, string|null>  $releases
     */
    private function store(Catalog $catalog, string $runtime, array $releases): void
    {
        $oldest = (string) $catalog->oldestLine($runtime);
        $now = now();
        $rows = [];

        foreach ($releases as $version => $build) {
            $version = (string) $version;
            $line = $catalog->lineOf($runtime, $version);

            if ($line !== null && version_compare($line, $oldest, '>=')) {
                $rows[] = ['id' => strtolower((string) Str::ulid()), 'runtime' => $runtime, 'version' => $version, 'line' => $line, 'build' => $build, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        RuntimeRelease::query()->upsert($rows, ['runtime', 'version'], ['line', 'build', 'updated_at']);
    }
}
