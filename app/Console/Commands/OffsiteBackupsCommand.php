<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PlanFeature;
use App\Jobs\BackupDatabase;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\SqliteDatabase;
use App\Services\Billing\TeamBilling;
use App\Services\Database\CoresmithDatabase;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class OffsiteBackupsCommand extends Command
{
    public const QUEUE = 'backups';

    protected $signature = 'coresmith:backup-databases {--hourly : Back up the teams that send backups every hour}';

    protected $description = 'Back up every MySQL, PostgreSQL and SQLite database on its server, and send them to S3 for teams with a bucket';

    public function handle(TeamBilling $billing, CoresmithDatabase $own): int
    {
        $queued = 0;
        $timestamp = now()->format('YmdHis');
        $hourly = (bool) $this->option('hourly');
        $toS3 = [];

        BackupDestination::query()->whereNotNull('team_id')->when($hourly, fn(Builder $query) => $query->where('frequency', BackupDestination::HOURLY))->with('team')->lazyById()->each(function (BackupDestination $destination) use ($billing, $own, $timestamp, $hourly, &$queued, &$toS3): void {
            $team = $destination->team;
            $status = $team === null ? null : $billing->status($team);

            if ($status === null || !$status->allows(PlanFeature::OffsiteBackups)) {
                return;
            }

            $toS3[] = $team->getKey();

            if ($hourly !== $destination->runsHourly($status)) {
                return;
            }

            $queued += $this->queue(fn(Builder $databases) => $databases->where('team_id', $team->getKey()), $own, $timestamp, offsite: true);

            $destination->forceFill(['last_run_at' => now()])->save();
        });

        if (!$hourly) {
            $queued += $this->queue(fn(Builder $databases) => $databases->whereNotIn('team_id', $toS3), $own, $timestamp, offsite: false);
        }

        $this->info($queued === 1 ? 'Queued 1 database backup.' : "Queued {$queued} database backups.");

        return self::SUCCESS;
    }

    /**
     * @param  Closure(Builder<ManagedDatabase>): Builder<ManagedDatabase>  $teams
     */
    private function queue(Closure $teams, CoresmithDatabase $own, string $timestamp, bool $offsite): int
    {
        $queued = 0;

        foreach ([ManagedDatabase::class, SqliteDatabase::class] as $kind) {
            $teams($kind::query()->backedUp()->with('server'))->lazyById()->each(function (ManagedDatabase $database) use ($own, $timestamp, $offsite, &$queued): void {
                if ($database->restoring() || $own->holds($database)) {
                    return;
                }

                BackupDatabase::dispatch($database, $timestamp, offsite: $offsite)->onQueue(self::QUEUE);
                $queued++;
            });
        }

        return $queued;
    }
}
