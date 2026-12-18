<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\Backup;
use App\Services\Database\DatabaseBackups;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;

final readonly class TestCopyPresenter
{
    public function __construct(private TestCopies $copies, private TeamAccess $access, private DatabaseBackups $backups) {}

    /**
     * @return array<string, mixed>|null
     */
    public function for(User $user, Server $server, ManagedDatabase $database): ?array
    {
        if ($database->isTestCopy()) {
            return $this->copy($user, $server, $database);
        }

        if (!in_array($database->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true) || !$database->takesBackups() || !$user->can('restore', $database) || !$user->hasTeamAbility($server->team, Ability::CreateDatabase)) {
            return null;
        }

        $history = DatabaseHistory::of($server, $database->type);
        $backups = collect($this->backups->cached($database)->backups ?? [])->sortByDesc('stamp');

        return [
            'role' => 'source',
            'server' => (string) $server->id,
            'newest' => [
                'here' => $backups->first()?->at->format('M j, H:i'),
                'bucket' => $backups->first(fn(Backup $backup): bool => $backup->inS3())?->at->format('M j, H:i'),
            ],
            'refusal' => $this->copies->refusal($database),
            'copies' => $database->testCopies()->load('server')->filter(fn(ManagedDatabase $copy): bool => $this->access->canSeeDatabase($user, $copy))->values()->map(fn(ManagedDatabase $copy): array => [
                'id' => (string) $copy->id,
                'name' => (string) $copy->name,
                'href' => route('servers.databases.show', [$copy->server, $copy]),
                'server' => $copy->server_id === $server->id ? null : $copy->server?->name,
                'hides' => count($this->copies->hides($copy)),
                'when' => $this->when($copy),
                'state' => (string) (((array) $copy->restore)['state'] ?? 'done'),
            ])->all(),
            'columns_href' => route('servers.databases.test-copies.columns', [$server, $database]),
            'store_href' => route('servers.databases.test-copies.store', [$server, $database]),
            'moment' => $history?->state === DatabaseHistory::ON,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function copy(User $user, Server $server, ManagedDatabase $copy): array
    {
        $branch = (array) $copy->branch;
        $source = $copy->testCopySource();
        $refreshes = $source !== null && $user->can('restore', $copy) && $user->can('restore', $source);

        return [
            'role' => 'copy',
            'source' => $source === null ? null : ['name' => (string) $source->name, 'href' => $this->access->canSeeDatabase($user, $source) ? route('servers.databases.show', [$source->server, $source]) : null],
            'source_name' => (string) ($branch['of_name'] ?? ''),
            'hides' => array_map(fn(HiddenColumn $hide): array => [...$hide->toArray(), 'label' => $hide->label()], $this->copies->hides($copy)),
            'when' => $this->when($copy),
            'refusal' => $source === null ? null : $this->copies->refusal($source),
            'elsewhere' => $source !== null && $source->server_id !== $copy->server_id,
            'refresh_href' => $refreshes ? route('servers.databases.test-copies.refresh', [$server, $copy]) : null,
            'columns_href' => $refreshes ? route('servers.databases.test-copies.columns', [$source->server, $source]) : null,
        ];
    }

    private function when(ManagedDatabase $copy): ?string
    {
        $branch = (array) $copy->branch;
        $at = fn(string $key): ?CarbonImmutable => is_string($branch[$key] ?? null) ? CarbonImmutable::parse($branch[$key]) : null;
        $refreshed = $at('refreshed_at');
        $made = $at('made_at');

        return match (true) {
            $refreshed !== null && $made !== null && $refreshed->diffInMinutes($made, true) > 5 => 'Refreshed ' . Formats::when($refreshed),
            $made !== null => 'Made ' . Formats::when($made),
            default => null,
        };
    }
}
