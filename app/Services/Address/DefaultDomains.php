<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Enums\Edition;
use App\Models\Team;
use App\Services\SafeName;
use Illuminate\Support\Facades\Cache;
use Throwable;

final readonly class DefaultDomains
{
    private const ZONE_MINUTES = 10;

    public function __construct(private CloudflareDns $dns) {}

    public function for(?Team $team): ?string
    {
        if (Edition::current()->isCloud()) {
            $domain = self::normalize((string) config('coresmith.app_domains.cloud_domain'));

            return $domain !== null && $this->token() !== null ? $domain : null;
        }

        return $team === null ? null : self::normalize((string) $team->app_domain);
    }

    public static function normalize(string $domain): ?string
    {
        $domain = strtolower(trim(trim($domain), '.'));

        return $domain !== '' && SafeName::isDomain($domain) ? $domain : null;
    }

    public function token(): ?string
    {
        if (Edition::current()->isCloud()) {
            $token = trim((string) config('coresmith.app_domains.cloud_token'));

            return $token === '' ? null : $token;
        }

        return CloudflareConnection::token();
    }

    /**
     * @return array{id: string, name: string, account: string}|null
     */
    public function zone(string $domain): ?array
    {
        $token = $this->token();

        if ($token === null) {
            return null;
        }

        $key = 'default-domain-zone:' . hash('sha256', $token . '|' . $domain);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached['zone'] ?? null;
        }

        try {
            $zone = $this->dns->zone($token, $domain);
        } catch (Throwable) {
            return null;
        }

        Cache::put($key, ['zone' => $zone], now()->addMinutes(self::ZONE_MINUTES));

        return $zone;
    }
}
