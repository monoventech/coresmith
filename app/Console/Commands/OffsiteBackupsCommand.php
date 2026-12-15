<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\DatabaseType;
use App\Enums\PlanFeature;
use App\Enums\ServerStatus;
use App\Jobs\BackupDatabase;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Services\Billing\TeamBilling;
use App\Services\Database\CoresmithDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class OffsiteBackupsCommand extends Command
{
    public const QUEUE = 'backups';

    protected $signature = 'coresmith:backup-databases {--hourly : Back up the teams that send backups every hour}';

    protected $description = 'Back up every MySQL and PostgreSQL database on its server, and send them to S3 for teams with a bucket';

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

            $queued += $this->queue($this->databases()->where('team_id', $team->getKey()), $own, $timestamp, offsite: true);

            $destination->forceFill(['last_run_at' => now()])->save();
        });

        if (!$hourly) {
            $queued += $this->queue($this->databases()->whereNotIn('team_id', $toS3), $own, $timestamp, offsite: false);
        }

        $this->info($queued === 1 ? 'Queued 1 database backup.' : "Queued {$queued} database backups.");

        return self::SUCCESS;
    }

    /**
     * @return Builder<ManagedDatabase>
     */
    private function databases(): Builder
    {
        return ManagedDatabase::query()
            ->whereIn('type', [DatabaseType::Mysql, DatabaseType::Postgresql])
            ->where('status', ManagedDatabase::READY)
            ->whereHas('server', fn(Builder $server) => $server->where('status', ServerStatus::Active))
            ->with('server');
    }

    /**
     * @param  Builder<ManagedDatabase>  $databases
     */
    private function queue(Builder $databases, CoresmithDatabase $own, string $timestamp, bool $offsite): int
    {
        $queued = 0;

        $databases->lazyById()->each(function (ManagedDatabase $database) use ($own, $timestamp, $offsite, &$queued): void {
            if ($database->restoring() || $own->holds($database)) {
                return;
            }

            BackupDatabase::dispatch($database, $timestamp, offsite: $offsite)->onQueue(self::QUEUE);
            $queued++;
        });

        return $queued;
    }
}
