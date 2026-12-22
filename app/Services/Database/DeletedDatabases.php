<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\History\DatabaseHistories;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Spatie\Activitylog\Models\Activity;

final readonly class DeletedDatabases
{
    public const KEEP_DAYS = 7;

    public const PER_PAGE = 10;

    public function __construct(private DatabaseHistories $histories, private RestorePlaces $places, private BackupRows $rows, private OffsiteBackups $offsite) {}

    public function keep(ManagedDatabase $database, CarbonInterface $before): void
    {
        if (!in_array($database->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true)) {
            return;
        }

        $database->forceFill(['dropped_at' => $before, 'backups_kept_until' => now()->addDays(self::KEEP_DAYS)])->saveQuietly();
    }

    public function open(ManagedDatabase $database): bool
    {
        return $database->trashed() && $database->backups_kept_until?->isFuture() === true;
    }

    public function mayBringBack(User $user, ManagedDatabase $database): bool
    {
        $team = $database->team;

        return $this->open($database) && $team !== null && $user->hasTeamAbility($team, Ability::CreateDatabase) && $user->can('restore', $database);
    }

    /**
     * @return array{at: string, when: string}|array{soon: true}|null
     */
    public function moment(ManagedDatabase $database): ?array
    {
        $server = $database->server;
        $history = $server === null ? null : DatabaseHistory::of($server, $database->type);

        if ($history === null || $database->dropped_at === null || $database->isTestCopy() || !$database->tunable() || $this->histories->refusal($server) !== null) {
            return null;
        }

        $moment = CarbonImmutable::parse($database->dropped_at)->utc()->subSecond();

        if ($moment->lt($database->created_at)) {
            return null;
        }

        if ($this->histories->copyFor($history, $moment) !== null) {
            return ['at' => $moment->format('Y-m-d\TH:i:s'), 'when' => Backup::moment($moment->setTimezone((string) config('app.timezone', 'UTC'))->format('YmdHis'))];
        }

        return $history->state === DatabaseHistory::ON && $history->usable()->where('taken_at', '<=', $moment)->exists() ? ['soon' => true] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Request $request, User $user, Server $server, ManagedDatabase $database): array
    {
        $moment = $this->moment($database);
        $history = isset($moment['at']) ? DatabaseHistory::of($server, $database->type) : null;
        $deletedBy = Activity::query()->where('subject_type', $database->getMorphClass())->where('subject_id', $database->getKey())->where('description', 'database_deleted')->latest('id')->first()?->causer;

        return [
            'server' => ['id' => $server->id, 'key' => $server->getRouteKey(), 'name' => (string) $server->name, 'href' => route('servers.databases.index', $server)],
            'database' => [
                'id' => $database->id,
                'name' => (string) $database->name,
                'type' => $database->type?->value,
                'deleted_on' => $database->deleted_at?->format('M j, H:i'),
                'deleted_by' => $deletedBy instanceof User ? (string) $deletedBy->name : null,
                'kept_until' => $database->backups_kept_until?->format('M j'),
                's3' => $this->offsite->covers($database),
            ],
            'backups' => $this->rows->listed($request, $database),
            'moment' => $moment,
            'restore_places' => $this->places->for($user, $database),
            'moment_places' => $history === null ? [] : $this->places->for($user, $database, $this->histories->majors($history)),
            'can' => ['forget' => $user->can('delete', $database), 'download' => $user->can('viewCredentials', $database)],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, ManagedDatabase>
     */
    public function listed(User $user, Server $server, int $page, string $path): LengthAwarePaginator
    {
        $team = $server->team;
        $rows = $team === null || !$user->hasTeamAbility($team, Ability::CreateDatabase) ? collect() : ManagedDatabase::onlyTrashed()
            ->where('server_id', $server->getKey())
            ->where('backups_kept_until', '>', now())
            ->with('team')
            ->orderByDesc('deleted_at')->orderByDesc('id')
            ->get()
            ->filter(fn(ManagedDatabase $database): bool => $this->mayBringBack($user, $database))
            ->values();
        $current = min(max(1, $page), max(1, (int) ceil($rows->count() / self::PER_PAGE)));

        return (new LengthAwarePaginator($rows->forPage($current, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $current, ['path' => $path, 'pageName' => 'deleted_page']))
            ->withQueryString()
            ->fragment('deleted');
    }
}
