<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Models\Application;
use App\Models\ApplicationMove;
use App\Services\VaultEncryptor;
use Carbon\CarbonInterface;

final class MoveSnapshot
{
    public const FROM = 'from';

    public const TO = 'to';

    public const SWITCHED = ['server_id', 'slug', 'system_user', 'base_port', 'ssr_port', 'current_release', 'tailnet_ip', 'address_problem', 'domain_reach', 'answered_at', 'failed_checks', 'former_route_id', 'cron_written_at', 'cron_pending_since', 'cron_error', 'php_written_at', 'folder_removed_at', 'running_env', 'dead_settings', 'settings_error'];

    /**
     * @return array<string, mixed>
     */
    public static function take(Application $application): array
    {
        $values = [];

        foreach (self::SWITCHED as $key) {
            $value = $application->getAttribute($key);
            $values[$key] = $value instanceof CarbonInterface ? $value->toIso8601String() : $value;
        }

        if (is_string($values['running_env'])) {
            $values['running_env'] = app(VaultEncryptor::class)->encrypt($values['running_env']);
        }

        return [...$values, 'tailnet' => (bool) $application->tailnet, 'preview' => (bool) $application->preview, 'domains' => $application->allDomains(), 'processes' => (array) $application->processes];
    }

    /**
     * @return array<string, mixed>
     */
    public static function switched(array $snapshot): array
    {
        $values = array_intersect_key($snapshot, array_flip(self::SWITCHED));

        if (is_string($values['running_env'] ?? null)) {
            $values['running_env'] = app(VaultEncryptor::class)->decrypt($values['running_env']);
        }

        return array_key_exists('failed_checks', $values) ? [...$values, 'failed_checks' => (int) ($values['failed_checks'] ?? 0)] : $values;
    }

    public static function side(ApplicationMove $move, string $side): ?Application
    {
        $application = $move->application;
        $server = $side === self::FROM ? $move->fromServer : $move->toServer;
        $values = $side === self::FROM ? (array) $move->snapshot : (array) (((array) $move->notes)[self::TO] ?? []);

        if ($application === null || $server === null || !isset($values['slug'], $values['base_port'])) {
            return null;
        }

        $domains = array_values(array_filter((array) ($values['domains'] ?? []), is_string(...)));
        $copy = clone $application;
        $copy->forceFill([
            ...self::switched($values),
            'server_id' => $server->getKey(),
            'tailnet' => (bool) ($values['tailnet'] ?? false),
            'preview' => (bool) ($values['preview'] ?? false),
            'domain' => $domains[0] ?? null,
            'additional_domains' => count($domains) > 1 ? array_slice($domains, 1) : null,
            'processes' => self::processes([...(array) ($values['processes'] ?? []), ...(array) $application->processes]),
        ]);
        $copy->setRelation('server', $server);
        $copy->syncOriginal();

        return $copy;
    }

    /**
     * @param  array<array-key, mixed>  $processes
     * @return list<array<string, mixed>>|null
     */
    private static function processes(array $processes): ?array
    {
        $named = [];

        foreach ($processes as $process) {
            if (is_array($process) && is_string($process['name'] ?? null) && !isset($named[$process['name']])) {
                $named[$process['name']] = $process;
            }
        }

        return $named === [] ? null : array_values($named);
    }
}
