<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Updates;

use Closure;

final class CompiledCodeCache
{
    public const PREFIX = 'opcache-';

    public static function clearForNewRelease(string $release, string $markers, ?Closure $clear = null): bool
    {
        $marker = $markers . '/' . self::PREFIX . md5($release);

        if (is_file($marker) || !is_dir($markers)) {
            return false;
        }

        $handle = @fopen($marker, 'x');

        if ($handle === false) {
            return false;
        }

        fclose($handle);

        foreach (glob($markers . '/' . self::PREFIX . '*') ?: [] as $old) {
            if ($old !== $marker) {
                @unlink($old);
            }
        }

        return (bool) ($clear ?? self::opcache(...))();
    }

    private static function opcache(): bool
    {
        return function_exists('opcache_reset') && opcache_reset();
    }
}
