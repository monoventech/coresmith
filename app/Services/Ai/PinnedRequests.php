<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use Closure;

final class PinnedRequests
{
    /** @var array<string, mixed> */
    private static array $options = [];

    /**
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return self::$options;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    public static function during(?string $url, Closure $call): mixed
    {
        if ($url === null || $url === '') {
            return $call();
        }

        self::$options = AddressRules::pin($url);

        try {
            return $call();
        } finally {
            self::$options = [];
        }
    }
}
