<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Enums\DatabaseType;
use App\Enums\PlanFeature;
use App\Exceptions\HistoryRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Exceptions\SSHCommandTimedOut;
use App\Jobs\EndHistory;
use App\Jobs\KeepHistory;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Notifications\HistoryTroubleNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\Billing\TeamBilling;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class DatabaseHistories
{
    public const LAG_SECONDS = 65;

    public const ROUNDS = 50;

    public const SHIP_SECONDS = 600;

    public const BATCH_BYTES = 128 * 1024 ** 2;

    public const TROUBLE_MINUTES = 10;

    public const BIG_BYTES = 10 * 1024 ** 3;

    public const RETRY_MINUTES = 30;

    public const QUIET_HOURS = [1, 2, 3, 4];

    public function __construct(private HistoryServer $server, private HistoryBucket $bucket, private TeamBilling $billing, private TeamNotifier $notifier, private SSHConnectionManager $connections) {}

    public function refusal(Server $server): ?string
    {
        $team = $server->team;

        return match (true) {
            $team === null => 'This server has no team.',
            $this->planNote($server) !== null => $this->planNote($server),
            $team->backupDestination === null => 'Connect a bucket in Settings, Team first. The changes and the copies go there.',
            default => null,
        };
    }

    public function planNote(Server $server): ?string
    {
        return $server->team === null || $this->billing->status($server->team)->allows(PlanFeature::History) ? null : PlanFeature::History->note();
    }

    public function begin(SSHConnection $connection, DatabaseHistory $history): void
    {
        $server = $connection->server();
        $destination = $server->team?->backupDestination;

        if ($destination === null) {
            throw new HistoryRefused((string) $this->refusal($server));
        }

        $history->forceFill(['segment_bytes' => $this->server->turnOn($connection)]);
        $this->startLine($history, $destination);

        try {
            $this->check($connection, $history);
        } catch (RuntimeException) {
            return;
        }
    }

    public function check(SSHConnection $connection, DatabaseHistory $history): void
    {
        try {
            $this->keep($connection, $history);
        } catch (SSHCommandFailedException $e) {
            $this->judge($history, "Coresmith couldn't check PostgreSQL's changes on {$connection->server()->name}. It said: " . SSHCommandFailedException::reason($e));
        } catch (SSHCommandTimedOut) {
            $this->judge($history, "{$connection->server()->name} took too long to answer, so PostgreSQL's changes wait there. Coresmith keeps trying.");
        }
    }

    public function keep(SSHConnection $connection, DatabaseHistory $history): void
    {
        $server = $connection->server();
        $destination = $server->team?->backupDestination;
        $refused = $this->refusal($server);

        if ($refused !== null || $destination === null) {
            $this->server->turnOff($connection);
            $history->forceFill(['state' => DatabaseHistory::FAILED, 'error' => $refused, 'trouble_since' => null, 'checked_at' => now()])->save();

            return;
        }

        if ($history->bucket !== HistoryBucket::mark($destination)) {
            $this->startLine($history, $destination);
            $this->server->startOver($connection);
        }

        $problem = null;
        $reading = $this->server->look($connection);
        $uncopied = $this->followCopy($history, $reading);

        try {
            $reading = $this->ship($connection, $history, $destination, $reading);
        } catch (HistoryRefused $refusal) {
            $problem = $refusal->getMessage();
        }

        if ($reading->answers && $reading->major !== $history->major) {
            $history->major === null || $this->startLine($history, $destination);
            $history->forceFill(['major' => $reading->major])->save();
        }

        $crowded = $reading->gap && $reading->disk >= HistoryScripts::DISK_AGAIN;
        $held = $crowded || ($reading->gap && $reading->waiting > 0);

        if ($reading->gap && !$held) {
            $this->startLine($history, $destination);
            $this->server->startOver($connection);
        }

        if ($problem === null && !$held && $reading->answers && !$reading->copying && $this->copyIsDue($history)) {
            $this->startCopy($connection, $history, $destination, $reading);
        }

        $problem ??= match (true) {
            $crowded => "{$server->name}'s disk is {$reading->disk}% full, so Coresmith stopped keeping PostgreSQL's changes. Free some space: it starts again once the disk is under " . HistoryScripts::DISK_AGAIN . '% full.',
            $uncopied !== null => $uncopied,
            $reading->answers && !$reading->keeps => "PostgreSQL on {$server->name} stopped recording its changes for Coresmith. Turn this off and on again.",
            $reading->stuck => "PostgreSQL on {$server->name} can't save its changes for the bucket. Check that the server's disk isn't full.",
            $reading->answers && $this->behind($history) => "{$server->name}'s newest changes haven't reached your bucket for more than " . self::TROUBLE_MINUTES . ' minutes. Coresmith keeps trying.',
            default => null,
        };

        $this->judge($history, $problem);
    }

    /**
     * @return list<array{from: CarbonImmutable, until: CarbonImmutable}>
     */
    public function windows(DatabaseHistory $history, ?CarbonInterface $since = null): array
    {
        $edge = CarbonImmutable::now()->subDays(DatabaseHistory::DAYS);
        $edge = $since === null ? $edge : $edge->max($since);
        $windows = [];

        foreach ($history->usable()->where('covers_until', '>', $edge)->orderBy('taken_at')->get() as $copy) {
            $from = $copy->taken_at->toImmutable()->max($edge)->addMinute()->startOfMinute();
            $until = $copy->covers_until->toImmutable()->startOfMinute();
            $last = array_key_last($windows);

            if ($last !== null && $from <= $windows[$last]['until']) {
                $windows[$last]['until'] = $until->max($windows[$last]['until']);
            } elseif ($from <= $until) {
                $windows[] = ['from' => $from, 'until' => $until];
            }
        }

        return $windows;
    }

    public function covers(ManagedDatabase $database): bool
    {
        $history = $database->type === DatabaseType::Postgresql && $database->tunable() ? DatabaseHistory::of($database->server) : null;

        return $history?->state === DatabaseHistory::ON && $history->error === null && $this->windows($history, $database->created_at) !== [];
    }

    public function copyFor(DatabaseHistory $history, CarbonImmutable $moment): ?DatabaseHistoryCopy
    {
        return $history->usable()->where('taken_at', '<=', $moment)->where('covers_until', '>=', $moment)->orderByDesc('taken_at')->first();
    }

    public function restart(SSHConnection $connection, DatabaseHistory $held): void
    {
        $history = $held->fresh();
        $destination = $connection->server()->team?->backupDestination;

        if ($history?->state === DatabaseHistory::ON && $destination !== null) {
            $this->server->empty($connection);
            $history->forceFill(['segment_bytes' => $this->server->turnOn($connection), 'major' => null]);
            $this->startLine($history, $destination);
        }
    }

    public function leave(Server $server): void
    {
        $history = DatabaseHistory::of($server);

        if ($history === null) {
            return;
        }

        $connection = $this->connections->brief($server, KeepHistory::CONNECT_SECONDS);
        rescue(fn() => $this->server->turnOff($connection), report: false);
        $connection->disconnect();
        $history->forceFill(['state' => DatabaseHistory::STOPPING])->save();
        EndHistory::dispatch($history);
    }

    public function clear(DatabaseHistory $history): void
    {
        $destination = $history->server?->team?->backupDestination;

        if ($destination === null) {
            return;
        }

        $began = Str::lower((string) Str::ulid(now()->subMinute()));
        $mark = HistoryBucket::mark($destination);
        $edge = now()->subDays(DatabaseHistory::DAYS);
        $starts = $history->state === DatabaseHistory::ON && $history->bucket === $mark ? [$history->line => ''] : [];
        $history->copies()->where('bucket', '!=', $mark)->where('state', '!=', DatabaseHistoryCopy::RUNNING)->where(fn($query) => $query->whereNull('covers_until')->orWhere('covers_until', '<', $edge))->delete();

        foreach ($history->copies()->where('bucket', $mark)->orderBy('taken_at')->get()->groupBy('line') as $line => $copies) {
            $usable = $copies->where('state', DatabaseHistoryCopy::DONE);
            $over = !isset($starts[$line]) && $usable->max('covers_until') < $edge;
            $needed = $over ? null : $usable->where('taken_at', '<=', $edge)->last() ?? $usable->first();

            if (!$over) {
                $starts[$line] = (string) $needed?->starts_at;
            }

            $copies->filter(fn(DatabaseHistoryCopy $copy): bool => $copy->state === DatabaseHistoryCopy::FAILED || ($copy->state === DatabaseHistoryCopy::DONE && ($over || $copy->taken_at < $needed?->taken_at)))->each->delete();
        }

        $kept = $history->copies()->where('bucket', $mark)->pluck('id')->flip();

        foreach ($this->folders($history, $mark) as $folder) {
            $this->bucket->sweep($destination, $folder, fn(string $line, string $kind, string $name): bool => match (true) {
                $line >= $began => true,
                $kind === 'copies' => strtok($name, '/') >= $began || isset($kept[strtok($name, '/')]),
                default => isset($starts[$line]) && $name >= $starts[$line],
            });
        }

        $history->forceFill(['cleared_at' => now()])->save();
    }

    public function end(DatabaseHistory $history): bool
    {
        $destination = $history->server?->team?->backupDestination;

        foreach ($destination === null ? [] : $this->folders($history, HistoryBucket::mark($destination)) as $folder) {
            if (!$this->bucket->sweep($destination, $folder, fn(): bool => false)) {
                return false;
            }
        }

        $history->delete();

        return true;
    }

    /**
     * @return list<string>
     */
    private function folders(DatabaseHistory $history, string $mark): array
    {
        $folders = $history->copies()->where('bucket', $mark)->distinct()->pluck('folder')->push($history->bucket === $mark ? $history->folder : null);

        return array_values($folders->filter()->unique()->all());
    }

    private function startLine(DatabaseHistory $history, BackupDestination $destination): void
    {
        $mark = HistoryBucket::mark($destination);
        $folder = $history->bucket === $mark ? $history->folder : $history->copies()->where('bucket', $mark)->latest('id')->value('folder');
        $history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->update(['state' => DatabaseHistoryCopy::FAILED]);
        $history->forceFill([
            'state' => DatabaseHistory::ON,
            'error' => null,
            'line' => Str::lower((string) Str::ulid(now())),
            'bucket' => $mark,
            'folder' => $folder ?? HistoryBucket::folder($destination, $history),
        ])->save();
    }

    private function ship(SSHConnection $connection, DatabaseHistory $history, BackupDestination $destination, HistoryReading $reading): HistoryReading
    {
        $until = now()->addSeconds(self::SHIP_SECONDS);

        for ($round = 0; $reading->pieces !== [] && $round < self::ROUNDS && now()->lt($until); $round++) {
            $addresses = [];
            $bytes = 0;

            foreach ($reading->pieces as $piece) {
                $bytes += $piece['size'];

                if ($addresses !== [] && $bytes > self::BATCH_BYTES) {
                    break;
                }

                $addresses[$piece['name']] = $this->bucket->pieceAddress($destination, $history, $piece['name'], $piece['at']);
            }

            $sent = $this->server->ship($connection, $addresses);
            $gone = array_filter($reading->pieces, fn(array $piece): bool => in_array($piece['name'], $sent, true));
            $this->cover($history, max(array_column($gone, 'at')));
            $reading = $this->server->look($connection);
        }

        if ($reading->waiting === 0 && $reading->queued === 0 && $reading->answers && $reading->keeps && !$reading->stuck && !$reading->gap) {
            $this->cover($history, $reading->now - self::LAG_SECONDS);
        }

        return $reading;
    }

    private function cover(DatabaseHistory $history, int $until): void
    {
        $at = CarbonImmutable::createFromTimestamp($until);

        $history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::DONE)
            ->where(fn($query) => $query->whereNull('covers_until')->orWhere('covers_until', '<', $at))
            ->update(['covers_until' => $at]);
    }

    private function behind(DatabaseHistory $history): bool
    {
        $last = $history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::DONE)->latest('taken_at')->first();

        return $last !== null && ($last->covers_until ?? $last->taken_at)->lt(now()->subMinutes(self::TROUBLE_MINUTES));
    }

    private function followCopy(DatabaseHistory $history, HistoryReading $reading): ?string
    {
        $copy = $history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->latest('id')->first();

        if ($copy === null || $reading->copying) {
            $last = $history->copies()->where('line', $history->line)->where('state', '!=', DatabaseHistoryCopy::RUNNING)->latest('id')->first();

            return $last?->state === DatabaseHistoryCopy::FAILED ? $history->error : null;
        }

        $copied = $reading->copied;

        if ($copied === null || isset($copied['failed'])) {
            $copy->forceFill(['state' => DatabaseHistoryCopy::FAILED])->save();
            $said = $copied['failed'] ?? '';

            return "Coresmith couldn't make a full copy of PostgreSQL on {$history->server?->name}. It tries again in half an hour." . ($said === '' ? '' : ' It said: ' . Str::limit($said, 200));
        }

        $copy->forceFill([
            'state' => DatabaseHistoryCopy::DONE,
            'starts_at' => $copied['from'],
            'sizes' => $copied['sizes'],
            'bytes' => array_sum($copied['sizes']),
            'taken_at' => CarbonImmutable::createFromTimestamp($copied['at']),
        ])->save();

        return null;
    }

    private function copyIsDue(DatabaseHistory $history): bool
    {
        $copies = $history->copies()->where('line', $history->line);

        if ($copies->clone()->where('state', DatabaseHistoryCopy::FAILED)->where('updated_at', '>', now()->subMinutes(self::RETRY_MINUTES))->exists()) {
            return false;
        }

        $last = $copies->clone()->where('state', DatabaseHistoryCopy::DONE)->latest('taken_at')->first();

        if ($last === null) {
            return true;
        }

        $days = $last->bytes > self::BIG_BYTES ? DatabaseHistory::DAYS : 1;
        $age = $last->taken_at->diffInHours(now());

        return $age >= $days * 24 + 12 || ($age >= $days * 24 - 5 && in_array(now()->hour, self::QUIET_HOURS, true));
    }

    private function startCopy(SSHConnection $connection, DatabaseHistory $history, BackupDestination $destination, HistoryReading $reading): void
    {
        $first = $history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::DONE)->doesntExist();
        $copy = $history->copies()->create(['line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => $reading->major, 'data_bytes' => $reading->bytes]);
        $pieceBytes = HistoryScripts::pieceBytes($reading->bytes);
        $pieces = max(3, (int) ceil($reading->bytes / $pieceBytes * 1.1) + 2);

        $this->server->copy($connection, "coresmith {$copy->getKey()}", $this->bucket->copyAddresses($destination, $copy, $pieces), $pieceBytes, $first);
    }

    private function judge(DatabaseHistory $history, ?string $problem): void
    {
        $history->forceFill(['error' => $problem === null ? null : Str::limit($problem, 497), 'checked_at' => now()]);

        if ($problem === null) {
            $told = $history->told_at !== null;
            $history->forceFill(['trouble_since' => null, 'told_at' => null])->save();
            $told && $this->tell($history, true);

            return;
        }

        $history->forceFill(['trouble_since' => $history->trouble_since ?? now()])->save();

        if ($history->told_at === null && $history->trouble_since->lte(now()->subMinutes(self::TROUBLE_MINUTES))) {
            $history->forceFill(['told_at' => now()])->save();
            $this->tell($history, false);
        }
    }

    private function tell(DatabaseHistory $history, bool $working): void
    {
        rescue(fn() => $this->notifier->send($history->server->team, Preferences::SERVER_ALERTS, new HistoryTroubleNotification($history, $working, $history->error), about: $history->server), report: true);
    }
}
