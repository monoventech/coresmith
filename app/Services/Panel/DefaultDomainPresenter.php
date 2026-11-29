<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\Edition;
use App\Jobs\CheckDefaultDomain;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Address\CloudflareConnection;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomainReading;
use App\Services\Address\DefaultDomains;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final readonly class DefaultDomainPresenter
{
    public function __construct(private DefaultDomains $domains, private DefaultDomainCheck $check, private ServerNetworkPresenter $network) {}

    /**
     * @return array<string, mixed>|null
     */
    public function present(?Team $team, User $user): ?array
    {
        if ($team === null || Edition::current()->isCloud()) {
            return null;
        }

        $domain = $this->domains->for($team);
        $stored = $domain === null ? null : Cache::get(CheckDefaultDomain::cacheKey($team));
        $current = is_array($stored) && ($stored['domain'] ?? null) === $domain ? $stored : null;
        $checking = $domain !== null && Cache::has(CheckDefaultDomain::checkingKey($team));
        $canUpdate = $user->can('update', $team);

        if ($domain !== null && $current === null && !$checking) {
            rescue(fn() => CheckDefaultDomain::start($team), report: true);
            $checking = true;
        }

        $servers = $team->servers()->get()->keyBy(fn(Server $server): string => (string) $server->getKey());

        return [
            'domain' => $domain,
            'example' => DefaultAddress::preview('blog', $domain ?? 'apps.example.com'),
            'can_update' => $canUpdate,
            'cloudflare' => CloudflareConnection::token() !== null,
            'checking' => $checking,
            'checked' => is_string($current['checked_at'] ?? null) ? Formats::when(CarbonImmutable::parse($current['checked_at'])) : null,
            'servers' => array_values(array_filter(array_map(function (mixed $row) use ($servers, $user): ?array {
                $server = is_array($row) ? $servers->get((string) ($row['id'] ?? '')) : null;

                if ($server === null) {
                    return null;
                }

                return [
                    'name' => $server->name,
                    'usable' => ($row['usable'] ?? false) === true,
                    'lines' => array_values(array_map(strval(...), (array) ($row['lines'] ?? []))),
                    'records' => array_values(array_filter((array) ($row['records'] ?? []), is_array(...))),
                    'network' => $this->network->notice($server, $user),
                ];
            }, (array) ($current['servers'] ?? [])))),
            'update_href' => route('settings.default-domain.update'),
            'check_href' => route('settings.default-domain.check'),
        ];
    }

    /**
     * @return array{domain: string, usable: bool, reason: string|null}|null
     */
    public function forServer(?Team $team, Server $server): ?array
    {
        $domain = $this->domains->for($team);

        if ($domain === null) {
            return null;
        }

        $reading = rescue(fn(): DefaultDomainReading => $this->check->server($server, $domain, $team?->servers()->get() ?? []), null, report: false);

        return [
            'domain' => $domain,
            'usable' => $reading?->usable === true,
            'reason' => match (true) {
                $reading === null => "Coresmith couldn't check {$domain} just now.",
                $reading->usable => null,
                default => "{$domain} isn't set up for {$server->name} yet.",
            },
        ];
    }
}
