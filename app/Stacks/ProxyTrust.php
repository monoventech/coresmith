<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Enums\ApplicationType;
use App\Services\Runtime\RepositoryFacts;

final class ProxyTrust
{
    private const SETTINGS = [
        'rust' => [
            'laravel-rust' => ['file' => 'src/app.rs', 'marker' => 'trust_proxies', 'line' => 'middleware.trust_proxies(["127.0.0.1"])'],
        ],
        'go' => [
            GoFrameworks::LARAVEL => ['file' => 'bootstrap/app.go', 'marker' => 'Proxies', 'line' => 'm.Proxies = []string{"127.0.0.1"}'],
        ],
    ];

    /**
     * @return array{file: string, line: string}|null
     */
    public static function missing(ApplicationType $type, ?string $framework, RepositoryFacts $facts): ?array
    {
        $setting = self::SETTINGS[$type->value][(string) $framework] ?? null;
        $source = $setting === null ? null : $facts->file($setting['file']);

        if ($setting === null || $source === null || str_contains($source, $setting['marker'])) {
            return null;
        }

        return ['file' => $setting['file'], 'line' => $setting['line']];
    }
}
