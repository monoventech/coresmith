<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Links\ServerLinks;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\Eloquent\Builder;

final readonly class AppConnector
{
    public const SHOWN = 8;

    public function __construct(private TeamAccess $access, private AppDatabaseState $state, private AppDatabaseChoice $choice, private DatabaseConnections $connections, private AppSettings $settings, private ServerLinks $links) {}

    /**
     * @return array{apps: list<array{id: string, name: string, server: string|null, uses: string|null, runs: bool, reason: string|null}>, total: int}
     */
    public function search(User $user, ManagedDatabase $database, string $search): array
    {
        $found = $this->access->applications($user, $database->team)
            ->with('server')
            ->whereHas('server', fn(Builder $servers) => $servers->where('status', ServerStatus::Active))
            ->whereDoesntHave('databases', fn(Builder $databases) => $databases->whereKey($database->getKey()))
            ->orderBy('applications.name')
            ->get()
            ->filter(fn(Application $application): bool => ($search === '' || mb_stripos((string) $application->name, $search) !== false) && $this->connectable($user, $application))
            ->sortBy(fn(Application $application): int => $application->server_id === $database->server_id ? 0 : 1)
            ->values();

        return [
            'apps' => $found->take(self::SHOWN)->map(fn(Application $application): array => [
                'id' => (string) $application->getKey(),
                'name' => (string) $application->name,
                'server' => $application->server_id === $database->server_id ? null : (string) $application->server?->name,
                'uses' => $this->previous($application, $database)?->name,
                'runs' => $this->settings->restarts($application) && !AppSettings::away($application) && $user->can('update', $application),
                'reason' => $this->refusal($user, $application, $database),
            ])->all(),
            'total' => $found->count(),
        ];
    }

    public function connectable(User $user, Application $application): bool
    {
        return $application->type !== ApplicationType::Static && $user->can('manageEnvironment', $application);
    }

    public function refusal(User $user, Application $application, ManagedDatabase $database): ?string
    {
        return match (true) {
            $database->status !== ManagedDatabase::READY => "{$database->name} isn't ready yet.",
            $database->restoring() => "Wait for the restore of {$database->name} to finish, then connect {$application->name}.",
            $database->server?->unreachable_since !== null => "{$database->server->name} isn't answering, so nothing can connect to {$database->name} now.",
            ApplicationMove::query()->where('application_id', $application->getKey())->whereIn('state', ApplicationMove::BEFORE_CUT_OVER)->exists() => "{$application->name} is moving to another server. Connect it once it's there.",
            DatabaseHandOver::switching($application) => "{$application->name} is switching databases. Try again in a minute.",
            $application->server_id !== $database->server_id && $database->onSharedRedis() => "{$database->name} has no password, so only apps on {$database->server?->name} can use it.",
            default => $this->links->refusal($user, $database->server, $application->server),
        };
    }

    public function connect(Application $application, ManagedDatabase $database, bool $restart): string
    {
        $redis = $database->type === DatabaseType::Redis;
        $horizon = $redis && $this->state->horizon($application);
        $previous = $this->previous($application, $database);
        $choice = 'existing:' . $database->getKey();

        if ($previous !== null) {
            $this->connections->disconnect($application, $previous);
        }

        $this->choice->apply($application, $redis ? null : $choice, $redis ? $choice : null, $horizon);

        $names = [...array_keys($this->connections->variables($application, $database)), ...($horizon ? ['QUEUE_CONNECTION'] : [])];
        $runs = $this->settings->runs($application);
        $idle = $runs && AppSettings::idle($application);
        $away = AppSettings::away($application);

        if (!$away && $runs && ($restart || $idle)) {
            $this->settings->renew($application, $names);
        }

        return implode(' ', array_filter([
            "Connected {$application->name} to {$database->name}.",
            match (true) {
                !$runs => "{$application->name} uses it from its next deploy.",
                $away => "{$application->server->name} isn't answering, so {$application->name} keeps its older settings for now.",
                $idle => "{$application->name} uses it when it starts.",
                $restart => "Restarting {$application->name} now.",
                default => "{$application->name} keeps its older settings until it restarts or deploys.",
            },
            $previous === null ? null : "{$previous->name} keeps its data.",
        ]));
    }

    private function previous(Application $application, ManagedDatabase $database): ?ManagedDatabase
    {
        return $this->state->connected($application, $database->type === DatabaseType::Redis);
    }
}
