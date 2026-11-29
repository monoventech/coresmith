<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Jobs\PointDefaultAddress;
use App\Jobs\ReleaseDefaultAddress;
use App\Models\Application;
use App\Services\Network\AddressResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

final readonly class DefaultAddress
{
    public const HOLD_DAYS = 30;

    public function __construct(
        private DefaultDomains $domains,
        private DefaultDomainCheck $check,
        private AppAddressNames $names,
        private DomainClaims $claims,
        private CloudflareDns $dns,
        private AddressResolver $resolver,
    ) {}

    public static function under(string $host, string $domain): bool
    {
        return str_ends_with(strtolower($host), '.' . strtolower($domain));
    }

    public function ensure(Application $application): ?string
    {
        $domain = $this->domains->for($application->team);
        $current = $application->default_domain;

        if ($current !== null && $domain !== null && self::under($current, $domain)) {
            return null;
        }

        if ($current !== null) {
            $this->drop($application);
        }

        if ($domain === null || $application->default_domain_off || $application->server === null) {
            return null;
        }

        return $this->give($application, $domain);
    }

    public function give(Application $application, string $domain): ?string
    {
        $server = $application->server;

        if ($server === null) {
            return null;
        }

        $reading = $this->check->server($server, $domain, $application->team?->servers()->get() ?? []);

        if (!$reading->usable) {
            return null;
        }

        $zone = $reading->managed() ? $this->domains->zone($domain) : null;
        $token = $zone === null ? null : $this->domains->token();

        foreach ($this->names->candidates($application) as $label) {
            $host = "{$label}.{$domain}";

            if (strlen($host) > 253 || $this->taken($application, $host, $reading, $zone['id'] ?? null, $token)) {
                continue;
            }

            if (!$this->claim($application, $host)) {
                continue;
            }

            activity()->performedOn($application)->withProperties(['domain' => $host])->log('default_domain_given');

            if ($reading->via === DefaultDomainReading::RECORDS) {
                PointDefaultAddress::dispatch($application);
            }

            return $host;
        }

        return null;
    }

    public function drop(Application $application): void
    {
        $host = $application->default_domain;

        if ($host === null) {
            return;
        }

        [$primary, $others] = self::without($application, $host);

        $application->forceFill(['domain' => $primary, 'additional_domains' => $others === [] ? null : $others, 'default_domain' => null])->save();

        ReleaseDefaultAddress::dispatch($host);
    }

    /**
     * @return array{0: string|null, 1: list<string>}
     */
    public static function without(Application $application, string $host): array
    {
        $kept = array_values(array_filter($application->allDomains(), fn(string $domain): bool => strcasecmp($domain, $host) !== 0));

        return [$kept[0] ?? null, array_slice($kept, 1)];
    }

    private function claim(Application $application, string $host): bool
    {
        $primary = $application->domain;
        $others = array_values((array) $application->additional_domains);
        $listed = in_array($host, array_map(strtolower(...), $application->allDomains()), true);

        try {
            $application->forceFill([
                'domain' => $listed || ($primary !== null && $primary !== '') ? $primary : $host,
                'additional_domains' => $listed || $primary === null || $primary === '' ? ($others === [] ? null : $others) : [...$others, $host],
                'default_domain' => $host,
            ])->save();
        } catch (QueryException) {
            $application->forceFill(['domain' => $primary, 'additional_domains' => $others === [] ? null : $others, 'default_domain' => null])->syncOriginal();

            return false;
        }

        return true;
    }

    private function taken(Application $application, string $host, DefaultDomainReading $reading, ?string $zone, ?string $token): bool
    {
        $holder = Application::withTrashed()->where('default_domain', $host)->whereKeyNot($application->getKey())->first();

        if ($holder !== null) {
            $released = $holder->trashed() && ($holder->team_id === $application->team_id || $holder->deleted_at?->lt(now()->subDays(self::HOLD_DAYS)));

            if (!$released) {
                return true;
            }

            $holder->forceFill(['default_domain' => null])->saveQuietly();
        }

        if ($this->claims->claiming([$host])->whereKeyNot($application->getKey())->exists() || $this->claims->byCoresmith([$host]) !== []) {
            return true;
        }

        try {
            if ($zone !== null && $token !== null) {
                return array_filter($this->dns->records($token, $zone, $host), fn(array $record): bool => ($record['comment'] ?? null) !== CloudflareDns::COMMENT) !== [];
            }

            if ($reading->via === DefaultDomainReading::WILDCARD || $reading->via === DefaultDomainReading::PROXY) {
                $answers = $this->resolver->addresses($host);

                return $answers !== [] && !DefaultDomainCheck::overlaps($answers, $reading->wildcard);
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    public static function preview(string $name, string $domain): string
    {
        $label = AppAddressNames::label($name);

        return ($label === '' ? 'app' : Str::lower($label)) . '.' . $domain;
    }
}
