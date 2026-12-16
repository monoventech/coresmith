<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Application;
use App\Models\SqliteDatabase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SqliteDatabase>
 */
class SqliteDatabaseFactory extends Factory
{
    protected $model = SqliteDatabase::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'server_id' => fn(array $attributes): ?string => Application::query()->find($attributes['application_id'])?->server_id,
            'team_id' => fn(array $attributes): ?string => Application::query()->find($attributes['application_id'])?->team_id,
            'name' => fn(array $attributes): string => Application::query()->find($attributes['application_id'])?->slug . '.sqlite',
            'files' => [['path' => 'database/database.sqlite', 'bytes' => 4096]],
        ];
    }
}
