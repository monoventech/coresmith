<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Enums\ServerStatus;
use App\Jobs\SecureAppDomains;
use App\Models\Application;
use App\Services\Network\AddressResolver;
use App\Services\Network\CloudflareRanges;
use App\Services\Network\ServerAddresses;
use App\Services\Server\CertificateCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

final readonly class WaitingDomains
{
    public const DAYS = 7;

    public const AGAIN_MINUTES = 30;

    public function __construct(private AddressResolver $resolver) {}

    public function sweep(): int
    {
        $dispatched = 0;

        Application::query()
            ->whereNotNull('current_release')
            ->whereNotNull('domain_reach')
            ->whereHas('server', fn(Builder $server) => $server->where('status', ServerStatus::Active->value)->whereNull('unreachable_since')->whereNull('pending_host_key_fingerprint'))
            ->with('server')
            ->chunkById(100, function ($applications) use (&$dispatched): void {
                foreach ($applications as $application) {
                    if ($this->pointedNow($application) && Cache::add(self::cacheKey($application), true, now()->addMinutes(self::AGAIN_MINUTES))) {
                        SecureAppDomains::dispatch($application);
                        $dispatched++;
                    }
                }
            });

        return $dispatched;
    }

    public static function cacheKey(Application $application): string
    {
        return 'waiting-domains:' . $application->getKey();
    }

    /**
     * @return list<string>
     */
    public static function waiting(Application $application): array
    {
        $since = now()->subDays(self::DAYS);
        $waiting = [];

        foreach ((array) $application->domain_reach as $domain => $reading) {
            if (!is_array($reading) || ($reading['ready'] ?? null) === true || !is_string($reading['checked_at'] ?? null)) {
                continue;
            }

            try {
                $checked = CarbonImmutable::parse($reading['checked_at']);
            } catch (Throwable) {
                continue;
            }

            if ($checked->gte($since)) {
                $waiting[] = (string) $domain;
            }
        }

        return $waiting === [] ? [] : array_values(array_intersect($waiting, CertificateCheck::domains($application)));
    }

    private function pointedNow(Application $application): bool
    {
        $targets = array_column(ServerAddresses::targetsFor($application->server), 'value');

        foreach (self::waiting($application) as $domain) {
            $answers = $this->resolver->addresses($domain);

            if ($answers !== [] && (DefaultDomainCheck::overlaps($answers, $targets) || CloudflareRanges::containsAll($answers))) {
                return true;
            }
        }

        return false;
    }
}
