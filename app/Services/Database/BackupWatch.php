<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Events\FleetChanged;
use App\Models\ManagedDatabase;
use App\Models\Team;
use App\Models\User;
use App\Notifications\BackupsFailedNotification;
use App\Notifications\BackupsWorkingNotification;
use App\Notifications\Preferences;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;

final class BackupWatch
{
    public const LATE_AFTER_NIGHTLY_HOURS = 30;

    public const LATE_AFTER_HOURLY_HOURS = 4;

    public const GAP_SECONDS = 7200;

    private const LAST_LOOK = 'backups:looked-at';

    private const SINCE = 'backups:watching-since';

    /** @var array<string, array{s3: bool, hours: int}> */
    private array $teams = [];

    public function __construct(
        private readonly OffsiteBackups $offsite,
        private readonly CoresmithDatabase $own,
        private readonly TeamAccess $access,
    ) {}

    /**
     * @return array{failed: int, working: int}
     */
    public function look(): array
    {
        $this->teams = [];
        $since = $this->watchingSince();
        $failed = [];
        $working = [];

        $this->backedUp()->chunkById(200, function ($databases) use ($since, &$failed, &$working): void {
            foreach ($databases as $database) {
                if ($database->restoring() || $this->own->holds($database)) {
                    continue;
                }

                $problem = $this->problem($database, $since);

                if (($problem === null) === ($database->backup_trouble_since === null) || !$this->mark($database, $problem !== null)) {
                    continue;
                }

                if ($problem === null) {
                    $working[(string) $database->team_id][] = ['database' => $database, 'problem' => null];
                } else {
                    $failed[(string) $database->team_id][] = ['database' => $database, 'problem' => $problem];
                }
            }
        });

        return [
            'failed' => $this->tell($failed, fn(Team $team, array $databases): Notification => new BackupsFailedNotification($team, $databases)),
            'working' => $this->tell($working, fn(Team $team, array $databases): Notification => new BackupsWorkingNotification($team, $databases)),
        ];
    }

    public function problem(ManagedDatabase $database, ?CarbonImmutable $since = null): ?string
    {
        return $database->last_backup_error
            ?? ($this->plan($database)['s3'] ? $database->last_offsite_error : null)
            ?? $this->late($database, $since);
    }

    public function late(ManagedDatabase $database, ?CarbonImmutable $since = null): ?string
    {
        $last = $database->last_backup_at ?? $database->created_at;

        if ($last === null || $last->max($since ?? $last)->gt(now()->subHours($this->plan($database)['hours']))) {
            return null;
        }

        return $database->last_backup_at === null
            ? "{$database->name} has never been backed up, and it should have been by now. Check that {$database->server?->name} is online, then back up now."
            : "The last backup of {$database->name} is from {$database->last_backup_at->format('M j, H:i')}, and there should be a newer one. Check that {$database->server?->name} is online, then back up now.";
    }

    /**
     * @return array{s3: bool, hours: int}
     */
    private function plan(ManagedDatabase $database): array
    {
        return $this->teams[(string) $database->team_id] ??= [
            's3' => $this->offsite->covers($database),
            'hours' => $this->offsite->everyHour($database) ? self::LATE_AFTER_HOURLY_HOURS : self::LATE_AFTER_NIGHTLY_HOURS,
        ];
    }

    /**
     * @return Builder<ManagedDatabase>
     */
    private function backedUp(): Builder
    {
        return ManagedDatabase::query()
            ->whereIn('type', [DatabaseType::Mysql, DatabaseType::Postgresql])
            ->where('status', ManagedDatabase::READY)
            ->whereHas('server', fn(Builder $server) => $server->where('status', ServerStatus::Active))
            ->with(['server', 'team']);
    }

    private function mark(ManagedDatabase $database, bool $failed): bool
    {
        $marked = ManagedDatabase::query()
            ->whereKey($database->getKey())
            ->when($failed, fn(Builder $query) => $query->whereNull('backup_trouble_since'), fn(Builder $query) => $query->whereNotNull('backup_trouble_since'))
            ->toBase()
            ->update(['backup_trouble_since' => $failed ? now() : null]);

        return $marked === 1;
    }

    /**
     * @param  array<string, list<array{database: ManagedDatabase, problem: string|null}>>  $teams
     * @param  Closure(Team, list<array{id: string, name: string, server: string, last: string|null, problem: string|null}>): Notification  $notification
     */
    private function tell(array $teams, Closure $notification): int
    {
        $told = 0;

        foreach ($teams as $rows) {
            $told += count($rows);
            $team = $rows[0]['database']->team;

            if (!$team instanceof Team) {
                continue;
            }

            FleetChanged::forServer($rows[0]['database']->server);

            $team->members()->get()
                ->filter(fn(User $member): bool => Preferences::wants($member, Preferences::SERVER_ALERTS))
                ->each(function (User $member) use ($team, $rows, $notification): void {
                    $seen = array_filter($rows, fn(array $row): bool => $this->access->canSeeDatabase($member, $row['database']));
                    $databases = collect($seen)->map(self::facts(...))->sortBy([['server', 'asc'], ['name', 'asc']])->values()->all();

                    if ($databases !== []) {
                        rescue(fn() => $member->notify($notification($team, $databases)));
                    }
                });
        }

        return $told;
    }

    /**
     * @param  array{database: ManagedDatabase, problem: string|null}  $row
     * @return array{id: string, name: string, server: string, last: string|null, problem: string|null}
     */
    private static function facts(array $row): array
    {
        $database = $row['database'];

        return [
            'id' => (string) $database->getKey(),
            'name' => (string) $database->name,
            'server' => (string) $database->server?->name,
            'last' => Formats::moment($database->last_backup_at),
            'problem' => $row['problem'],
        ];
    }

    private function watchingSince(): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $last = Cache::get(self::LAST_LOOK);
        $since = Cache::get(self::SINCE);

        if (!is_numeric($last) || !is_numeric($since) || $now->getTimestamp() - (int) $last > self::GAP_SECONDS) {
            $since = $now->getTimestamp();
            Cache::forever(self::SINCE, $since);
        }

        Cache::forever(self::LAST_LOOK, $now->getTimestamp());

        return CarbonImmutable::createFromTimestamp((int) $since);
    }
}
