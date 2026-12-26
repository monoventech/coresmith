<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Models\InstanceSetting;
use Carbon\CarbonImmutable;

final class NightlyRun
{
    public const AT = '04:00';

    public function due(string $task): bool
    {
        $tonight = CarbonImmutable::now()->setTimeFromTimeString(self::AT);

        if (CarbonImmutable::now()->lessThan($tonight)) {
            return false;
        }

        $last = InstanceSetting::get($this->key($task));

        return $last === null || CarbonImmutable::parse($last)->lessThan($tonight);
    }

    public function ran(string $task): void
    {
        InstanceSetting::put($this->key($task), CarbonImmutable::now()->toIso8601String());
    }

    private function key(string $task): string
    {
        return "nightly_{$task}_ran_at";
    }
}
