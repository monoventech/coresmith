<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedQuery>
 */
class SavedQueryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'database_id' => ManagedDatabase::factory(),
            'name' => 'Query ' . fake()->unique()->numberBetween(1, 99999),
            'sql' => 'SELECT 1;',
        ];
    }
}
