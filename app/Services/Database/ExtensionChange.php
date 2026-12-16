<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\ManagedDatabase;
use Illuminate\Support\Facades\Cache;

final class ExtensionChange
{
    public const RUNNING_SECONDS = 700;

    public const FAILED_SECONDS = 86400;

    public function start(ManagedDatabase $database, string $name, bool $on): bool
    {
        if (($this->of($database)['state'] ?? null) === 'running') {
            return false;
        }

        Cache::put($this->key($database), ['state' => 'running', 'name' => $name, 'on' => $on, 'error' => null], self::RUNNING_SECONDS);

        return true;
    }

    public function failed(ManagedDatabase $database, string $name, bool $on, string $error): void
    {
        Cache::put($this->key($database), ['state' => 'failed', 'name' => $name, 'on' => $on, 'error' => $error], self::FAILED_SECONDS);
    }

    public function done(ManagedDatabase $database): void
    {
        Cache::forget($this->key($database));
    }

    /**
     * @return array{state: string, name: string, on: bool, error: string|null}|null
     */
    public function of(ManagedDatabase $database): ?array
    {
        $change = Cache::get($this->key($database));

        return is_array($change) ? $change : null;
    }

    private function key(ManagedDatabase $database): string
    {
        return 'database-extension:' . $database->getKey();
    }
}
