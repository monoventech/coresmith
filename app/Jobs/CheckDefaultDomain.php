<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Team;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomains;
use App\Services\Network\ServerAddresses;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class CheckDefaultDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const FRESH_MINUTES = 60;

    public const KEEP_DAYS = 30;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly Team $team)
    {
        $this->onQueue('server-tasks');
    }

    public static function cacheKey(Team $team): string
    {
        return 'default-domain-check:' . $team->getKey();
    }

    public static function checkingKey(Team $team): string
    {
        return self::cacheKey($team) . ':checking';
    }

    public static function start(Team $team): void
    {
        Cache::put(self::checkingKey($team), true, now()->addMinutes(10));
        self::dispatch($team);
    }

    public function uniqueId(): string
    {
        return (string) $this->team->getKey();
    }

    public function handle(DefaultDomains $domains, DefaultDomainCheck $check, SSHConnectionManager $connections, ServerAddresses $addresses): void
    {
        $team = $this->team->fresh();

        if ($team === null) {
            return;
        }

        try {
            $domain = $domains->for($team);

            if ($domain === null) {
                Cache::forget(self::cacheKey($team));

                return;
            }

            $servers = $team->servers()->where('status', ServerStatus::Active->value)->orderBy('name')->get();

            foreach ($servers as $server) {
                $this->refresh($server, $connections, $addresses);
            }

            $servers = $servers->map(fn(Server $server): Server => $server->fresh() ?? $server);

            Cache::put(self::cacheKey($team), [
                'domain' => $domain,
                'checked_at' => now()->toIso8601String(),
                'servers' => $servers->map(fn(Server $server): array => ['id' => (string) $server->getKey(), 'name' => $server->name, ...$check->server($server, $domain, $servers)->toArray()])->values()->all(),
            ], now()->addDays(self::KEEP_DAYS));
        } finally {
            Cache::forget(self::checkingKey($team));
        }
    }

    private function refresh(Server $server, SSHConnectionManager $connections, ServerAddresses $addresses): void
    {
        $checked = ((array) $server->public_addresses)['checked_at'] ?? null;

        if (is_string($checked) && CarbonImmutable::parse($checked)->gt(now()->subMinutes(self::FRESH_MINUTES))) {
            return;
        }

        if ($server->unreachable_since !== null || $server->pending_host_key_fingerprint !== null) {
            return;
        }

        try {
            $addresses->keep($server, $addresses->read($connections->for($server)));
        } catch (Throwable) {
            return;
        } finally {
            $connections->disconnect($server);
        }
    }
}
