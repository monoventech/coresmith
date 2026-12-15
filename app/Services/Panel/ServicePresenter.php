<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\PlanFeature;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Billing\TeamBilling;
use App\Services\Runtime\Catalog;
use App\Services\Services\Agent;
use App\Services\Services\LocalNetwork;
use App\Services\Services\ServiceManager;
use App\Services\Services\ServiceMemory;

final class ServicePresenter
{
    private const STEPS = [
        ServiceManager::ACCOUNT => 'Making its user and home folder.',
        ServiceManager::PACKAGES => 'Installing Git and tmux.',
        ServiceManager::AGENT => 'Installing %s.',
        ServiceManager::STARTING => 'Starting it.',
    ];

    public function __construct(private readonly TeamBilling $billing, private readonly Catalog $catalog) {}

    /**
     * @return array{key: string, label: string, tone: string}
     */
    public static function state(Service $service): array
    {
        [$key, $label, $tone] = match (true) {
            $service->isStuck() => ['failed', $service->status === ServiceStatus::Removing ? 'Not deleted' : 'Not set up', 'destructive'],
            $service->status === ServiceStatus::Installing => ['installing', 'Setting up', 'accent'],
            $service->status === ServiceStatus::Failed => ['failed', 'Not set up', 'destructive'],
            $service->status === ServiceStatus::Removing => ['removing', 'Deleting', 'default'],
            !$service->wanted && $service->awaits_sign_in => ['sign_in', 'Needs sign-in', 'warning'],
            !$service->wanted => ['stopped', 'Stopped', 'default'],
            $service->server?->unreachable_since !== null => ['unknown', 'Server not answering', 'warning'],
            $service->trouble_since !== null && $service->isDown() => ['down', 'Not running', 'destructive'],
            $service->trouble_since !== null => ['trouble', 'Keeps stopping', 'destructive'],
            $service->active_state === 'active' => ['up', 'Running', 'success'],
            default => ['starting', 'Starting', 'accent'],
        };

        return ['key' => $key, 'label' => $label, 'tone' => $tone];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(Service $service): array
    {
        $running = $service->wanted && $service->active_state === 'active';

        return [
            'id' => $service->getKey(),
            'name' => $service->name,
            'kind' => $service->kind->label(),
            'state' => self::state($service),
            'memory' => $running && $service->memory_bytes !== null ? Formats::bytes($service->memory_bytes) : null,
            'memory_limit' => Formats::size($service->memory_mb),
            'since' => $running ? $service->started_at?->toIso8601String() : null,
            'href' => route('servers.services.show', [$service->server, $service]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function page(Service $service, User $user): array
    {
        $server = $service->server;
        $agent = Agent::of($service->kind);
        $network = LocalNetwork::of($server);

        return [
            ...$this->row($service),
            'slug' => $service->slug,
            'agent' => $agent === null ? null : ['name' => $agent->name, 'awaits_sign_in' => $service->awaits_sign_in],
            'step' => $service->status === ServiceStatus::Installing ? sprintf(self::STEPS[$service->step] ?? 'Waiting to start.', $agent?->name) : null,
            'error' => $service->error,
            'home' => $service->home(),
            'command' => $user->can('update', $service) ? $service->command : null,
            'folder' => $user->can('update', $service) ? $service->folder : null,
            'memory_mb' => $service->memory_mb,
            'restarts_today' => $service->restartsToday(),
            'trouble_since' => Formats::when($service->trouble_since),
            'local_network' => [
                'allowed' => $service->local_network,
                'holds' => $network?->holds,
                'names' => $network?->nearbyNames() ?? [],
                'can_change' => $user->can('changeLocalNetwork', $service),
            ],
            'runtimes' => $this->runtimes($server),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function form(Server $server, User $user): array
    {
        $agents = $this->billing->status($server->team)->allows(PlanFeature::Agents);

        return [
            'kinds' => array_map(function (ServiceKind $kind) use ($server, $agents): array {
                $agent = Agent::of($kind);

                return [
                    'value' => $kind->value,
                    'label' => $kind->label(),
                    'memory_mb' => ServiceMemory::defaultFor($server, $kind),
                    'command' => $agent?->command('NAME'),
                    'token' => $agent?->tokenVariable,
                    'included' => $agent === null || $agents,
                ];
            }, ServiceKind::cases()),
            'memory' => $this->memoryOptions($server),
            'local_network' => ['can_change' => $user->can('update', $server), 'holds' => LocalNetwork::of($server)?->holds, 'names' => LocalNetwork::of($server)?->nearbyNames() ?? []],
            'plan_note' => $agents ? null : PlanFeature::Agents->note(),
            'ready' => $server->status === ServerStatus::Active,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function memoryOptions(Server $server, ?int $current = null): array
    {
        return array_map(fn(int $step): array => ['value' => (string) $step, 'label' => Formats::size($step)], ServiceMemory::options($server, $current));
    }

    /**
     * @return list<string>
     */
    private function runtimes(Server $server): array
    {
        $newest = [];

        foreach ((array) $server->installed_runtimes as $runtime => $versions) {
            $versions = array_map('strval', (array) $versions);
            usort($versions, version_compare(...));

            if ($versions !== []) {
                $newest[] = $this->catalog->label((string) $runtime) . ' ' . end($versions);
            }
        }

        sort($newest);

        return $newest;
    }
}
