<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DatabaseType;
use App\Models\DatabaseReplica;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabaseReplica>
 */
class DatabaseReplicaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->active(),
            'replica_server_id' => Server::factory()->active(),
            'type' => DatabaseType::Postgresql,
            'state' => DatabaseReplica::FOLLOWING,
            'password' => 'replica-secret',
            'major' => 18,
            'bytes' => 1073741824,
            'behind' => 0,
            'current_until' => now(),
            'copied_at' => now()->subDay(),
            'checked_at' => now(),
        ];
    }
}
