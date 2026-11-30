<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationMove>
 */
class ApplicationMoveFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $application = fn(array $attributes): ?Application => Application::withTrashed()->find($attributes['application_id']);

        return [
            'application_id' => Application::factory(),
            'team_id' => fn(array $attributes): ?string => $application($attributes)?->team_id,
            'from_server_id' => fn(array $attributes): string => Server::factory()->create(['team_id' => $attributes['team_id']])->id,
            'to_server_id' => fn(array $attributes): ?string => $application($attributes)?->server_id,
            'state' => ApplicationMove::DEPLOYING,
            'snapshot' => fn(array $attributes): array => [
                'server_id' => $attributes['from_server_id'],
                'slug' => $application($attributes)?->slug,
                'system_user' => $application($attributes)?->system_user,
                'base_port' => 8100,
                'ssr_port' => null,
                'current_release' => '20261130-090000',
                'tailnet' => false,
                'tailnet_ip' => null,
                'preview' => false,
                'former_route_id' => null,
                'domains' => $application($attributes)?->allDomains() ?? [],
            ],
        ];
    }

    public function cutOver(): static
    {
        return $this->state(fn(array $attributes): array => ['state' => ApplicationMove::CUT_OVER, 'cut_over_at' => now()]);
    }

    public function finished(): static
    {
        return $this->state(fn(array $attributes): array => ['state' => ApplicationMove::FINISHED, 'cut_over_at' => now()->subHour(), 'finished_at' => now()]);
    }
}
