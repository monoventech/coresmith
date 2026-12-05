<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\Application;

final class StackSummary
{
    /**
     * @param  array<string, mixed>  $stack
     */
    public static function of(Application $application, array $stack = []): string
    {
        $stack = $stack === [] ? (array) $application->stack : $stack;
        $runtimes = collect((array) ($stack['runtimes'] ?? []))
            ->filter(fn(mixed $runtime): bool => is_array($runtime))
            ->map(fn(array $runtime, string $name): string => trim(($runtime['runtime'] ?? $name) . ' ' . ($runtime['version'] ?? '')))
            ->values()
            ->all();

        return implode(', ', array_filter([
            $application->type->value,
            $application->framework === null ? null : "framework {$application->framework}",
            $runtimes === [] ? null : 'runtimes ' . implode(', ', $runtimes),
        ]));
    }
}
