<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\AiOffReason;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Enums\ServiceKind;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\TeamSsoConnection;
use App\Services\Ai\ModelSource;

final class PlanChangeGuard
{
    public function __construct(private readonly TeamBilling $billing, private readonly ModelSource $ai) {}

    /**
     * @return list<array{message: string, links: list<array{label: string, href: string}>}>
     */
    public function blockers(Team $team, Plan $plan): array
    {
        return array_values(array_filter([
            $this->servers($team, $plan),
            $this->members($team, $plan),
            $this->singleSignOn($team, $plan),
        ]));
    }

    /**
     * @return list<string>
     */
    public function notes(Team $team, Plan $plan): array
    {
        $current = $this->billing->status($team);
        $loses = fn(PlanFeature $feature): bool => $current->allows($feature) && !$plan->includes($feature);
        $destination = $team->backupDestination()->first();

        return array_values(array_filter([
            $destination !== null && $loses(PlanFeature::OffsiteBackups) ? 'Database backups to S3 stop.' : null,
            $destination?->frequency === BackupDestination::HOURLY && !$loses(PlanFeature::OffsiteBackups) && $loses(PlanFeature::HourlyBackups) ? 'Database backups to S3 go from every hour to every night.' : null,
            $loses(PlanFeature::History) && DatabaseHistory::query()->whereIn('server_id', $team->servers()->select('id'))->exists() ? 'Going back in time stops for your databases.' : null,
            $loses(PlanFeature::Replicas) && DatabaseReplica::query()->whereIn('server_id', $team->servers()->select('id'))->where('state', '!=', DatabaseReplica::LEFT)->exists() ? "The replicas you've added keep running, and you can't add another." : null,
            $loses(PlanFeature::AiHelp) && $this->ai->status($team)->off !== AiOffReason::Unavailable ? 'AI help stops.' : null,
            $loses(PlanFeature::TestCopies) && ManagedDatabase::query()->where('team_id', $team->getKey())->whereNotNull('branch')->exists() ? "Your test copies stay as they are, and you can't refresh them or make another." : null,
            $loses(PlanFeature::Agents) && $team->services()->whereNot('kind', ServiceKind::Command->value)->exists() ? "The AI agents you've added keep running, and you can't add another." : null,
        ]));
    }

    /**
     * @return array{message: string, links: list<array{label: string, href: string}>}|null
     */
    private function servers(Team $team, Plan $plan): ?array
    {
        $limit = $plan->serverLimit();
        $count = $limit === null ? 0 : $team->servers()->count();

        if ($limit === null || $count <= $limit) {
            return null;
        }

        $links = $team->servers()->orderBy('name')->get()
            ->map(fn(Server $server): array => ['label' => (string) $server->name, 'href' => route('servers.show', $server)])
            ->values()
            ->all();

        return [
            'message' => "{$plan->label()} includes {$limit} " . ($limit === 1 ? 'server' : 'servers') . " and this team has {$count}. Detach " . ($count - $limit) . ' first.',
            'links' => $links,
        ];
    }

    /**
     * @return array{message: string, links: list<array{label: string, href: string}>}|null
     */
    private function members(Team $team, Plan $plan): ?array
    {
        $others = $plan->includes(PlanFeature::TeamRoles) ? 0 : $team->members()->count() - 1;

        if ($others < 1) {
            return null;
        }

        return $this->teamSettings("{$plan->label()} is for one person. Remove the other " . ($others === 1 ? 'member' : "{$others} members") . ' first.');
    }

    /**
     * @return array{message: string, links: list<array{label: string, href: string}>}|null
     */
    private function singleSignOn(Team $team, Plan $plan): ?array
    {
        if ($plan->includes(PlanFeature::SingleSignOn) || !TeamSsoConnection::query()->where('team_id', $team->getKey())->exists()) {
            return null;
        }

        return $this->teamSettings("{$plan->label()} has no single sign-on. Remove it first, once everyone can sign in with a password.");
    }

    /**
     * @return array{message: string, links: list<array{label: string, href: string}>}
     */
    private function teamSettings(string $message): array
    {
        return ['message' => $message, 'links' => [['label' => 'Team settings', 'href' => route('teams.index')]]];
    }
}
