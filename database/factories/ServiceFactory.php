<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = fake()->unique()->lexify('svc-??????');

        return [
            'server_id' => Server::factory(),
            'team_id' => Team::factory(),
            'name' => $slug,
            'slug' => $slug,
            'system_user' => Service::USER_PREFIX . $slug,
            'kind' => ServiceKind::Command,
            'command' => './bot --verbose',
            'memory_mb' => 512,
            'status' => ServiceStatus::Ready,
            'wanted' => true,
        ];
    }

    public function amp(): static
    {
        return $this->state(fn(array $attributes): array => [
            'kind' => ServiceKind::Amp,
            'folder' => 'code',
            'command' => 'amp --no-tui',
            'memory_mb' => 4096,
            'wanted' => false,
            'awaits_sign_in' => true,
        ]);
    }
}
