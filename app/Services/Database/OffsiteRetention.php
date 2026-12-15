<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Exceptions\OffsiteCleanupFailed;
use App\Exceptions\OffsiteListFailed;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Services\Panel\PanelBackup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final class OffsiteRetention
{
    public const DAYS = [7, 14, 30, 90, 365];

    public const ALWAYS_KEPT = 3;

    public const DELETES_A_RUN = 200;

    public const HOURS_BETWEEN = 20;

    public function __construct(private readonly OffsiteBackups $offsite) {}

    public function afterBackup(BackupDestination $destination, ManagedDatabase $database): void
    {
        if ($database->fresh()?->restoring() !== false) {
            return;
        }

        $this->clear($destination, (string) $database->getKey(), fn(): array => $this->offsite->listed($destination, $database));
    }

    public function afterCopy(BackupDestination $destination, string $key): void
    {
        $folder = dirname($key) . '/';

        $this->clear($destination, 'coresmith', fn(): array => $this->offsite->objects($destination, $folder, '/^' . preg_quote($folder . PanelBackup::PREFIX, '/') . '(\d{8}-\d{6})\.tar\.gz$/'));
    }

    /**
     * @param  callable(): list<array{key: string, size: int, stamp: string}>  $listed
     */
    private function clear(BackupDestination $destination, string $of, callable $listed): void
    {
        $turn = 'offsite-cleared:' . $destination->getKey() . ':' . $of;

        if ($destination->keep_days === null || !Cache::add($turn, true, now()->addHours(self::HOURS_BETWEEN))) {
            return;
        }

        try {
            $oldest = now()->subDays($destination->keep_days)->format('YmdHis');
            $old = collect($listed())
                ->sortByDesc('stamp')
                ->slice(self::ALWAYS_KEPT)
                ->filter(fn(array $object): bool => $object['stamp'] < $oldest)
                ->sortBy('stamp')
                ->take(self::DELETES_A_RUN);

            foreach ($old as $object) {
                $this->offsite->delete($destination, $object['key']);
            }

            $error = null;
        } catch (OffsiteCleanupFailed $failed) {
            $error = $failed->getMessage();
        } catch (OffsiteListFailed $failed) {
            $error = "Coresmith couldn't list the bucket to delete old backups. {$failed->getMessage()} Check the bucket name, region and keys.";
        } catch (Throwable) {
            $error = OffsiteCleanupFailed::unreachable()->getMessage();
        }

        if ($error !== null) {
            Cache::forget($turn);
        }

        $destination->forceFill(['cleanup_error' => $error === null ? null : Str::limit($error, 497)])->save();
    }
}
