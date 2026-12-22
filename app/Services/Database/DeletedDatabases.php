<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Exceptions\OffsiteCleanupFailed;
use App\Exceptions\SSHCommandFailedException;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\History\DatabaseHistories;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final readonly class DeletedDatabases
{
    public const KEEP_DAYS = 7;

    public const PER_PAGE = 10;

    public const SECONDS = 10;

    public function __construct(private DatabaseHistories $histories, private RestorePlaces $places, private BackupRows $rows, private OffsiteBackups $offsite, private DatabaseBackups $backups, private SSHConnectionManager $connections) {}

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

    public function forget(ManagedDatabase $database): ?string
    {
        $name = (string) $database->name;
        $server = $database->server;
        $making = RestoreSources::making($database);

        if ($making !== null) {
            return "Coresmith is still making {$making->name} from {$name}. Delete the backups once that's done.";
        }

        $listing = $this->backups->list($database);

        if ($server === null || $listing->serverError !== null) {
            return "Coresmith couldn't reach {$server?->name}, so the backups of {$name} are still there. Try again once it's online.";
        }

        if ($listing->s3Error !== null) {
            return $listing->s3Error;
        }

        $folder = $this->folder($database);

        if ($folder !== null) {
            try {
                $connection = $this->connections->brief($server, self::SECONDS);

                try {
                    $connection->execute('rm -rf ' . escapeshellarg($folder), sudo: true, timeout: self::SECONDS)->throw();
                } finally {
                    $connection->disconnect();
                }
            } catch (Throwable) {
                return "Coresmith couldn't delete the backups of {$name} on {$server->name}. Check it's online, then try again.";
            }
        }

        $keys = array_values(array_filter(array_map(fn(Backup $backup): ?string => $backup->key, $listing->backups)));
        $destination = $database->team?->backupDestination;

        if ($keys !== [] && $destination instanceof BackupDestination) {
            try {
                $this->offsite->deleteAll($destination, $keys);
            } catch (OffsiteCleanupFailed $failed) {
                return $failed->getMessage() === OffsiteCleanupFailed::unreachable()->getMessage()
                    ? "Coresmith couldn't reach the bucket, so the copies of {$name} are still there. Try again in a minute."
                    : "The bucket didn't let Coresmith delete the copies of {$name}. Allow its access key s3:DeleteObject, then try again.";
            }
        }

        $database->forceFill(['backups_kept_until' => null])->saveQuietly();
        $this->backups->forget($database);
        activity()->performedOn($database)->log('database_backups_deleted');

        return null;
    }

    /**
     * @return Collection<int, ManagedDatabase>
     */
    public function due(Server $server): Collection
    {
        return ManagedDatabase::onlyTrashed()->where('server_id', $server->getKey())->whereNotNull('backups_kept_until')->where('backups_kept_until', '<=', now())->get();
    }

    public function clear(SSHConnection $connection, Server $server): int
    {
        $cleared = 0;

        foreach ($this->due($server) as $database) {
            if (RestoreSources::making($database) !== null) {
                continue;
            }

            $folder = $this->folder($database);

            try {
                $folder === null || $connection->execute('rm -rf ' . escapeshellarg($folder), sudo: true)->throw();
            } catch (SSHCommandFailedException $failure) {
                report($failure);

                continue;
            }

            $database->forceFill(['backups_kept_until' => null])->saveQuietly();
            $this->backups->forget($database);
            $folder === null || $cleared++;
        }

        if ($cleared > 0) {
            activity()->performedOn($server)->withProperties(['databases' => $cleared])->log('deleted_databases_cleared');
        }

        return $cleared;
    }

    public function folder(ManagedDatabase $database): ?string
    {
        $name = (string) $database->name;

        if (preg_match('/^[a-z0-9_]+$/', $name) !== 1 || in_array($name, DatabaseCreator::ENGINES_OWN, true)) {
            return null;
        }

        return ManagedDatabase::query()->where('server_id', $database->server_id)->where('name', $name)->exists() ? null : DatabaseManager::BACKUP_ROOT . '/' . $name;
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
