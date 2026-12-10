<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\RuntimeRelease;

final class StoredReleases
{
    /** @var array<string, array<string, list<string>>>|null */
    private ?array $releases = null;

    /**
     * @return list<string>
     */
    public function versions(string $runtime, string $line): array
    {
        if ($this->releases === null) {
            $this->releases = [];

            foreach (RuntimeRelease::query()->get(['runtime', 'line', 'version']) as $release) {
                $this->releases[(string) $release->runtime][(string) $release->line][] = (string) $release->version;
            }
        }

        $versions = $this->releases[$runtime][$line] ?? [];
        usort($versions, fn(string $a, string $b): int => version_compare($b, $a));

        return $versions;
    }
}
