<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Network;

use Illuminate\Support\Facades\Cache;

final readonly class SeededAddressResolver implements AddressResolver
{
    public const CACHE_KEY = 'coresmith:seeded-addresses';

    public function __construct(private NativeAddressResolver $native) {}

    public function addresses(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));
        /** @var array<string, list<string>> $answers */
        $answers = (array) Cache::get(self::CACHE_KEY, []);

        foreach ($answers as $name => $addresses) {
            if ($name === $host || (str_starts_with($name, '*.') && str_ends_with($host, substr($name, 1)))) {
                return $addresses;
            }
        }

        return $this->native->addresses($host);
    }
}
