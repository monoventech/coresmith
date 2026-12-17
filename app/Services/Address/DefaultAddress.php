<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Jobs\PointDefaultAddress;
use App\Jobs\ReleaseDefaultAddress;
use App\Models\Application;
use App\Models\Team;
use App\Services\Deployment\AppSettings;
use App\Services\Network\AddressResolver;
use App\Services\Network\ServerAddresses;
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

        if ($current !== null && $domain !== null && $current === AppAddressNames::wanted($application) . '.' . $domain) {
            return null;
        }

        if ($current !== null) {
            $this->drop($application);
        }

        if ($domain === null || $application->default_domain_off || $application->server === null) {
            return null;
        }

        $given = $this->give($application, $domain);

        if ($given !== null && $current !== null) {
            self::followUrl($application, $current, $given);
        }

        return $given;
    }

    public function move(Application $application, string $domain, string $label): ?string
    {
        $old = $application->default_domain;
        $given = $this->give($application, $domain, $label);

        if ($given === null || $old === null || strcasecmp($old, $given) === 0) {
            return $given;
        }

        $kept = array_values(array_unique(array_map(fn(string $host): string => strcasecmp($host, $old) === 0 ? $given : $host, $application->allDomains())));
        $application->forceFill(['domain' => $kept[0] ?? null, 'additional_domains' => count($kept) > 1 ? array_slice($kept, 1) : null])->save();

        ReleaseDefaultAddress::dispatch($old);
        self::followUrl($application, $old, $given);

        return $given;
    }

    public function give(Application $application, string $domain, ?string $label = null): ?string
    {
        $server = $application->server;

        if ($server === null) {
            return null;
        }

        $reading = $this->check->server($server, $domain, $application->team?->servers()->get() ?? []);

        if (!$reading->usable) {
            return null;
        }

        $label ??= $this->names->for($application);

        if ($label === null) {
            return null;
        }

        $host = "{$label}.{$domain}";
        $zone = $reading->managed() ? $this->domains->zone($domain) : null;
        $token = $zone === null ? null : $this->domains->token();

        if (strlen($host) > 253 || $this->taken($application, $host, $reading, $zone['id'] ?? null, $token) || !$this->claim($application, $host)) {
            return null;
        }

        activity()->performedOn($application)->withProperties(['domain' => $host])->log('default_domain_given');

        if ($reading->via === DefaultDomainReading::RECORDS) {
            PointDefaultAddress::dispatch($application);
        }

        return $host;
    }

    public function holds(string $host, ?string $teamId, ?string $applicationId = null): bool
    {
        $holder = Application::withTrashed()->where('default_domain', $host)->when($applicationId !== null, fn($query) => $query->whereKeyNot($applicationId))->first();

        if ($holder !== null && !self::released($holder, $teamId)) {
            return true;
        }

        $claiming = $this->claims->claiming([$host]);

        return ($applicationId === null ? $claiming : $claiming->whereKeyNot($applicationId))->exists() || $this->claims->byCoresmith([$host]) !== [];
    }

    public function inUseElsewhere(?Team $team, string $host, string $domain): bool
    {
        $zone = $this->domains->zone($domain);
        $token = $zone === null ? null : $this->domains->token();

        if ($zone === null || $token === null) {
            return false;
        }

        try {
            return $this->dns->elsewhere($token, $zone['id'], $host, ServerAddresses::owned($team));
        } catch (Throwable) {
            return false;
        }
    }

    private static function released(Application $holder, ?string $teamId): bool
    {
        if ($holder->trashed()) {
            return $holder->team_id === $teamId || (bool) $holder->deleted_at?->lt(now()->subDays(self::HOLD_DAYS));
        }

        return $holder->server === null && $holder->team_id === $teamId;
    }

    private static function followUrl(Application $application, string $from, string $to): void
    {
        $raw = (string) $application->env_variables;
        $next = preg_replace('/^(APP_URL=)(["\']?)https:\/\/' . preg_quote($from, '/') . '\/?\2$/m', '${1}${2}https://' . $to . '${2}', $raw);

        if (is_string($next) && $next !== $raw) {
            app(AppSettings::class)->change($application, $next);
        }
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
        if ($this->holds($host, $application->team_id, $application->getKey())) {
            return true;
        }

        Application::withTrashed()->where('default_domain', $host)->whereKeyNot($application->getKey())->each(function (Application $released) use ($host): void {
            [$primary, $others] = self::without($released, $host);

            $released->forceFill(['default_domain' => null, ...($released->trashed() ? [] : ['domain' => $primary, 'additional_domains' => $others === [] ? null : $others])])->saveQuietly();
        });

        try {
            if ($zone !== null && $token !== null) {
                return $this->dns->elsewhere($token, $zone, $host, ServerAddresses::owned($application->team));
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
