<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PoolMode;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabasePool>
 */
class DatabasePoolFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'database_id' => ManagedDatabase::factory(),
            'mode' => PoolMode::Session,
            'size' => 20,
            'state' => DatabasePool::ON,
        ];
    }
}
