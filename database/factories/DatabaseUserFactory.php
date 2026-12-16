<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DatabaseAccess;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabaseUser>
 */
class DatabaseUserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'database_id' => ManagedDatabase::factory(),
            'name' => 'reader_' . fake()->unique()->numberBetween(1, 99999),
            'access' => DatabaseAccess::Read,
            'password' => 'Gr4nt3dPassw0rd',
        ];
    }
}
