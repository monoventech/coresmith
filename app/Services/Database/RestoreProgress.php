<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\ManagedDatabase;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Notifications\Mail\Rows\RestoreSteps;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use Carbon\CarbonImmutable;

final readonly class RestoreProgress
{
    public function __construct(private ManagedDatabase $database, private string $stamp, private string $by) {}

    public function at(): CarbonImmutable
    {
        return Backup::at($this->stamp);
    }

    public function when(): string
    {
        return (((array) $this->database->restore)['back'] ?? false) === true ? Backup::moment($this->stamp) : $this->at()->format('M j, H:i');
    }

    public function import(): ?string
    {
        $import = ((array) $this->database->fresh()?->restore)['import'] ?? null;

        return is_string($import) ? $import : null;
    }

    public function source(): string
    {
        $import = $this->import();

        return $import === null ? "the backup from {$this->when()}" : "the data from {$import}";
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function step(string $step, array $extra = []): void
    {
        $before = (array) ($this->database->fresh()?->restore ?? []);
        $current = $step === 'backing_up' && !isset($before['import']) && !isset($before['test']) ? [] : $before;

        $this->database->forceFill(['restore' => [
            'safety' => null,
            'started_at' => now()->toIso8601String(),
            ...$current,
            ...$extra,
            'state' => 'running',
            'stamp' => $this->stamp,
            'step' => $step,
            'steps' => [...self::settled($current, RestoreSteps::DONE), $step => RestoreSteps::RUNNING],
            'error' => null,
            'by' => $this->by,
            'finished_at' => null,
        ]])->save();
    }

    public function end(string $step, string $state): void
    {
        $restore = (array) $this->database->fresh()?->restore;

        $this->database->forceFill(['restore' => [...$restore, 'steps' => [...(array) ($restore['steps'] ?? []), $step => $state]]])->save();
    }

    public function finish(bool $succeeded, ?string $error): void
    {
        $fresh = $this->database->fresh() ?? $this->database;
        $restore = (array) $fresh->restore;
        $steps = self::settled($restore, $succeeded ? RestoreSteps::DONE : RestoreSteps::FAILED);

        $fresh->forceFill(['restore' => [
            'safety' => null,
            'started_at' => now()->toIso8601String(),
            'step' => null,
            ...$restore,
            'steps' => $steps,
            'state' => $succeeded ? 'done' : 'failed',
            'stamp' => $this->stamp,
            'by' => $this->by,
            'error' => $error,
            'finished_at' => now()->toIso8601String(),
        ]])->save();

        app(DatabaseBackups::class)->forget($fresh);
        app(DatabaseHealth::class)->forget($fresh);

        $import = $this->import();
        $back = ($restore['back'] ?? false) === true ? (string) ($restore['copy_of'] ?? '') : null;

        activity()->performedOn($fresh->subject())->causedBy(User::query()->find($this->by))->withProperties(['from' => $import ?? $this->stamp, 'database' => $fresh->name])->log(match (true) {
            $back !== null => $succeeded ? 'database_went_back' : 'database_back_failed',
            $import === null => $succeeded ? 'database_restored' : 'database_restore_failed',
            default => $succeeded ? 'database_imported' : 'database_import_failed',
        });

        rescue(fn() => app(TeamNotifier::class)->send($fresh->team, Preferences::SERVER_ALERTS, new DatabaseRestoreNotification($fresh, $succeeded, $this->when(), $error, $steps, $import, $back), about: $fresh->server), report: true);
    }

    /**
     * @param  array<string, mixed>  $restore
     * @return array<string, string>
     */
    private static function settled(array $restore, string $as): array
    {
        return array_map(fn(string $state): string => $state === RestoreSteps::RUNNING ? $as : $state, (array) ($restore['steps'] ?? []));
    }
}
