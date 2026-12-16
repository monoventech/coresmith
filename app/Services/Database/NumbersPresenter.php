<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReading;
use App\Models\ManagedDatabase;

final class NumbersPresenter
{
    private const DAY = ['seconds' => 86_400, 'step' => 300];

    private const WEEK = ['seconds' => 604_800, 'step' => 3600];

    private const NAMES = ['bytes', 'connections', 'keys', 'per_second', 'hits', 'misses'];

    /**
     * @return array{engine: string, whole_engine: bool, shared: bool, day: array{from: int, step: int, values: array<string, list<float|int|null>>}, week: array{from: int, step: int, values: array<string, list<float|int|null>>}}|null
     */
    public function for(ManagedDatabase $database): ?array
    {
        if ($database->status !== ManagedDatabase::READY || $database->type === DatabaseType::Sqlite || $database->server === null) {
            return null;
        }

        $readings = DatabaseReading::query()->where('database_id', $database->getKey())->where('at', '>=', now()->subSeconds(self::WEEK['seconds']))->orderBy('at')->toBase()->get(['at', ...self::NAMES])->all();

        return [
            'engine' => $database->type === DatabaseType::Redis ? 'Redis' : DatabaseEngine::nameOn($database->server, $database->type),
            'whole_engine' => $database->type === DatabaseType::Mysql && ManagedDatabase::query()->where('server_id', $database->server_id)->where('type', DatabaseType::Mysql)->count() > 1,
            'shared' => $database->onSharedRedis(),
            'day' => $this->range($readings, self::DAY),
            'week' => $this->range($readings, self::WEEK),
        ];
    }

    /**
     * @param  list<object>  $readings
     * @param  array{seconds: int, step: int}  $range
     * @return array{from: int, step: int, values: array<string, list<float|int|null>>}
     */
    private function range(array $readings, array $range): array
    {
        $step = $range['step'];
        $last = intdiv(now()->getTimestamp(), $step);
        $first = $last - intdiv($range['seconds'], $step) + 1;
        $slots = [];

        foreach ($readings as $reading) {
            $slots[intdiv((int) strtotime((string) $reading->at), $step)][] = $reading;
        }

        $values = array_fill_keys(self::NAMES, []);

        for ($slot = $first; $slot <= $last; $slot++) {
            foreach (self::NAMES as $name) {
                $found = array_filter(array_column($slots[$slot] ?? [], $name), fn(mixed $value): bool => $value !== null);
                $values[$name][] = $found === [] ? null : match ($name) {
                    'per_second' => round(array_sum($found) / count($found), 2),
                    'hits', 'misses' => (int) array_sum($found),
                    'connections' => (int) max($found),
                    default => (int) end($found),
                };
            }
        }

        return ['from' => $first * $step, 'step' => $step, 'values' => $values];
    }
}
