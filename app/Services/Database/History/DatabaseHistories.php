<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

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
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class DatabaseHistories
{
    public const ROUNDS = 50;

    public const SHIP_SECONDS = 600;

    public const BATCH_BYTES = 128 * 1024 ** 2;

    public const TROUBLE_MINUTES = 10;

    public const BIG_BYTES = 10 * 1024 ** 3;

    public const RETRY_MINUTES = 30;

    public const EARLIEST_HOURS = 6;

    public const QUIET_HOURS = [1, 2, 3, 4];

    private const MOST_LINKS = 20;

    private const SETTLE_MINUTES = 10;

    public function __construct(private HistoryEngines $engines, private HistoryBucket $bucket, private TeamBilling $billing, private TeamNotifier $notifier, private SSHConnectionManager $connections) {}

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

        $history->forceFill(['segment_bytes' => $this->engineOf($history)->turnOn($connection)]);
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
            $this->judge($history, "Coresmith couldn't check {$history->engine()}'s changes on {$connection->server()->name}. It said: " . SSHCommandFailedException::reason($e));
        } catch (SSHCommandTimedOut) {
            $this->judge($history, "{$connection->server()->name} took too long to answer, so {$history->engine()}'s changes wait there. Coresmith keeps trying.");
        }
    }

    public function keep(SSHConnection $connection, DatabaseHistory $history): void
    {
        $server = $connection->server();
        $destination = $server->team?->backupDestination;
        $refused = $this->refusal($server);
        $engine = $this->engineOf($history);
        $name = $history->engine();

        if ($refused !== null || $destination === null) {
            $engine->turnOff($connection);
            $history->forceFill(['state' => DatabaseHistory::FAILED, 'error' => $refused, 'trouble_since' => null, 'checked_at' => now()])->save();
            app(DatabaseReplicas::class)->historyChanged($server, $history->type, false);

            return;
        }

        if ($history->bucket !== HistoryBucket::mark($destination)) {
            $this->startLine($history, $destination);
            $engine->startOver($connection);
        }

        $problem = null;
        $reading = $engine->look($connection);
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

        if ($reading->gap && !$held && !$this->settling($history)) {
            $this->startLine($history, $destination);
            $engine->startOver($connection);
        }

        if ($problem === null && !$held && $reading->answers && !$reading->copying && $this->copyIsDue($history)) {
            $this->startCopy($connection, $history, $destination, $reading);
        }

        $problem ??= match (true) {
            $crowded => "{$server->name}'s disk is {$reading->disk}% full, so Coresmith stopped keeping {$name}'s changes. Free some space: it starts again once the disk is under " . HistoryScripts::DISK_AGAIN . '% full.',
            $uncopied !== null => $uncopied,
            $reading->answers && !$reading->keeps => "{$name} on {$server->name} stopped recording its changes for Coresmith. Turn this off and on again.",
            $reading->stuck => "{$name} on {$server->name} can't save its changes for the bucket. Check that the server's disk isn't full.",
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
            $until = $copy->covers_until->toImmutable();
            $last = array_key_last($windows);

            if ($last !== null && $from <= $windows[$last]['until']) {
                $windows[$last]['until'] = $until->max($windows[$last]['until']);
            } elseif ($from <= $until) {
                $windows[] = ['from' => $from, 'until' => $until];
            }
        }

        return $windows;
    }

    /**
     * @return list<int>
     */
    public function majors(DatabaseHistory $history): array
    {
        return $history->usable()->where('covers_until', '>', now()->subDays(DatabaseHistory::DAYS))->distinct()->pluck('major')->map(fn(mixed $major): int => (int) $major)->sort()->values()->all();
    }

    public function covers(ManagedDatabase $database): bool
    {
        $history = $database->tunable() ? DatabaseHistory::of($database->server, $database->type) : null;

        return $history?->state === DatabaseHistory::ON && $history->error === null && $this->windows($history, $database->created_at) !== [];
    }

    public function copyFor(DatabaseHistory $history, CarbonImmutable $moment): ?DatabaseHistoryCopy
    {
        return $history->usable()->where('taken_at', '<=', $moment)->where('covers_until', '>=', $moment)->orderByDesc('taken_at')->first();
    }

    public function restart(SSHConnection $connection, DatabaseHistory $held, bool $newLine = true, ?string $from = null): void
    {
        $history = $held->fresh();
        $destination = $connection->server()->team?->backupDestination;

        if ($history?->state === DatabaseHistory::ON && $destination !== null) {
            $engine = $this->engineOf($history);
            $history->forceFill(['segment_bytes' => $newLine ? $engine->turnOnElsewhere($connection) : $engine->turnOn($connection, $from), 'major' => null]);
            $newLine ? $this->startLine($history, $destination) : $history->save();
        }
    }

    public function switched(DatabaseHistory $history, ?string $start = null, ?string $cut = null, bool $linked = true): void
    {
        $destination = $history->server?->team?->backupDestination;

        if ($history->state !== DatabaseHistory::ON || $destination === null) {
            return;
        }

        $old = $history->only(['line', 'bucket', 'last_piece']);
        $this->startLine($history, $destination);

        if ($linked && $old['line'] !== null && $old['bucket'] === $history->bucket) {
            $oldest = $history->copies()->min('taken_at');
            $since = $oldest === null ? PHP_INT_MAX : CarbonImmutable::parse($oldest)->getTimestamp();
            $links = array_filter((array) $history->successors, fn(array $link): bool => ($link['at'] ?? 0) >= $since);
            $link = ['line' => $history->line, 'folder' => $history->folder, 'last' => $old['last_piece'], 'first' => null, 'at' => now()->getTimestamp(), 'start' => $start, 'cut' => $cut];
            $history->forceFill(['successors' => [...$links, $old['line'] => $link]])->save();
        }
    }

    /**
     * @return list<array{line: string, folder: string, last: string, first: string, at: int, start?: ?string, cut?: ?string}>
     */
    public function after(DatabaseHistory $history, string $line): array
    {
        $links = (array) $history->successors;
        $chain = [];

        while (isset($links[$line]) && count($chain) < self::MOST_LINKS && $this->whole($history, $links[$line])) {
            $chain[] = [...$links[$line], 'line' => (string) $links[$line]['line'], 'folder' => (string) $links[$line]['folder'], 'at' => (int) ($links[$line]['at'] ?? 0)];
            $line = (string) $links[$line]['line'];
        }

        return $chain;
    }

    /**
     * @param  array{line: string, bucket: string, folder: string}  $ended
     */
    public function finish(SSHConnection $connection, DatabaseHistory $history, array $ended): bool
    {
        $destination = $connection->server()->team?->backupDestination;

        if ($destination === null || $ended['bucket'] !== HistoryBucket::mark($destination) || $history->fresh()?->server_id === $connection->server()->getKey()) {
            return true;
        }

        $reading = $this->engineOf($history)->look($connection);

        if (!$reading->answers && $reading->pieces === []) {
            return false;
        }

        $done = function () use ($history, $connection, $ended): bool {
            $fresh = $history->fresh();

            return $fresh === null || $fresh->server_id === $connection->server()->getKey() || $this->engineOf($fresh)->passed((array) (((array) $fresh->successors)[$ended['line']] ?? []));
        };
        $this->send($connection, (clone $history)->forceFill($ended), $destination, $reading, $done);

        return true;
    }

    public function leave(Server $server): void
    {
        $histories = DatabaseHistory::query()->where('server_id', $server->getKey())->get();

        if ($histories->isEmpty()) {
            return;
        }

        $connection = $this->connections->brief($server, KeepHistory::CONNECT_SECONDS);

        foreach ($histories as $history) {
            rescue(fn() => $this->engineOf($history)->turnOff($connection), report: false);
            $history->forceFill(['state' => DatabaseHistory::STOPPING])->save();
            EndHistory::dispatch($history);
        }

        $connection->disconnect();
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

        $chains = $this->chains($history);

        foreach ($history->copies()->where('bucket', $mark)->orderBy('taken_at')->get()->groupBy(fn(DatabaseHistoryCopy $copy): string => $chains[$copy->line][0] ?? (string) $copy->line) as $head => $copies) {
            $lines = $chains[$head] ?? [(string) $head];
            $usable = $copies->where('state', DatabaseHistoryCopy::DONE);
            $over = array_intersect_key($starts, array_flip($lines)) === [] && $usable->max('covers_until') < $edge;
            $needed = $over ? null : $usable->where('taken_at', '<=', $edge)->last() ?? $usable->first();
            $from = $needed === null ? false : array_search($needed->line, $lines, true);

            foreach ($from === false ? [] : array_slice($lines, $from, null, true) as $at => $line) {
                $starts[$line] = $at === $from ? (string) $needed->starts_at : '';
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

    private function engineOf(DatabaseHistory $history): HistoryEngine
    {
        return $this->engines->for($history->type);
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
            'last_piece' => null,
            'bucket' => $mark,
            'folder' => $folder ?? HistoryBucket::folder($destination, $history),
        ])->save();
    }

    private function ship(SSHConnection $connection, DatabaseHistory $history, BackupDestination $destination, HistoryReading $reading): HistoryReading
    {
        $reading = $this->send($connection, $history, $destination, $reading);

        if ($reading->waiting === 0 && $reading->queued === 0 && $reading->answers && $reading->keeps && !$reading->stuck && !$reading->gap) {
            $this->cover($history, $reading->now - $this->engineOf($history)->lag());
        }

        return $reading;
    }

    private function send(SSHConnection $connection, DatabaseHistory $history, BackupDestination $destination, HistoryReading $reading, ?Closure $done = null): HistoryReading
    {
        $stop = now()->addSeconds(self::SHIP_SECONDS);
        $engine = $this->engineOf($history);

        for ($round = 0; $reading->pieces !== [] && $round < self::ROUNDS && now()->lt($stop) && !($done !== null && $done()); $round++) {
            $addresses = [];
            $bytes = 0;

            foreach ($reading->pieces as $piece) {
                $bytes += $piece['size'];

                if ($addresses !== [] && $bytes > self::BATCH_BYTES) {
                    break;
                }

                $addresses[$piece['name']] = $this->bucket->pieceAddress($destination, $history, $piece['name'], $piece['at']);
            }

            $sent = $engine->ship($connection, $addresses);

            if ($sent === []) {
                break;
            }

            $gone = array_filter($reading->pieces, fn(array $piece): bool => in_array($piece['name'], $sent, true));
            $this->noteSent($history, $sent);
            $until = min(max(array_column($gone, 'at')), (int) (((array) $history->successors)[$history->line]['at'] ?? PHP_INT_MAX));
            $until > 0 && $this->cover($history, $until);
            $this->latest($history)?->increment('log_bytes', array_sum(array_column($gone, 'size')));
            $reading = $engine->look($connection);
        }

        return $reading;
    }

    private function cover(DatabaseHistory $history, int $until): void
    {
        $at = CarbonImmutable::createFromTimestamp($until);

        $history->copies()->whereIn('line', [$history->line, ...$this->before($history, (string) $history->line)])->where('state', DatabaseHistoryCopy::DONE)
            ->where(fn($query) => $query->whereNull('covers_until')->orWhere('covers_until', '<', $at))
            ->update(['covers_until' => $at]);
    }

    private function settling(DatabaseHistory $history): bool
    {
        foreach ((array) $history->successors as $link) {
            if (($link['line'] ?? null) === $history->line && ($link['first'] ?? null) === null && is_string($link['start'] ?? null) && ($link['at'] ?? 0) >= now()->subMinutes(self::SETTLE_MINUTES)->getTimestamp()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, list<string>>
     */
    private function chains(DatabaseHistory $history): array
    {
        $next = [];

        foreach ((array) $history->successors as $from => $link) {
            if (is_array($link) && $this->whole($history, $link)) {
                $next[(string) $from] = (string) $link['line'];
            }
        }

        $chains = [];

        foreach (array_diff(array_keys($next), $next) as $head) {
            for ($lines = [(string) $head], $at = (string) $head; isset($next[$at]) && count($lines) <= self::MOST_LINKS;) {
                $lines[] = $at = $next[$at];
            }

            foreach ($lines as $line) {
                $chains[$line] = $lines;
            }
        }

        return $chains;
    }

    /**
     * @return list<string>
     */
    private function before(DatabaseHistory $history, string $line): array
    {
        $links = (array) $history->successors;
        $lines = [];

        for ($at = $line; count($lines) < self::MOST_LINKS;) {
            $from = array_search($at, array_map(fn(array $link): ?string => $link['line'] ?? null, $links), true);

            if (!is_string($from) || !$this->whole($history, $links[$from])) {
                break;
            }

            $lines[] = $at = $from;
        }

        return $lines;
    }

    /**
     * @param  array{line?: string, folder?: string, last?: ?string, first?: ?string, at?: int, start?: ?string, cut?: ?string}  $link
     */
    private function whole(DatabaseHistory $history, array $link): bool
    {
        return is_string($link['last'] ?? null) && is_string($link['first'] ?? null) && $this->engineOf($history)->continues($history, $link);
    }

    /**
     * @param  list<string>  $sent
     */
    private function noteSent(DatabaseHistory $history, array $sent): void
    {
        $pieces = array_values(array_filter($sent, fn(string $name): bool => preg_match('/^' . $this->engineOf($history)->piece() . '$/', $name) === 1));

        if ($pieces === []) {
            return;
        }

        usort($pieces, strcmp(...));
        $later = fn(?string $one, string $other): string => $one !== null && strcmp($one, $other) > 0 ? $one : $other;

        $fresh = DB::transaction(function () use ($history, $pieces, $later): ?DatabaseHistory {
            $fresh = DatabaseHistory::query()->lockForUpdate()->find($history->getKey());
            $links = (array) $fresh?->successors;

            foreach ($links as $from => $link) {
                if (($link['line'] ?? null) === $history->line && ($link['first'] ?? null) === null) {
                    $links[$from]['first'] = $pieces[0];
                }
            }

            if (isset($links[$history->line])) {
                $links[$history->line]['last'] = $later($links[$history->line]['last'] ?? null, end($pieces));
            }

            $current = $fresh?->line === $history->line;
            $fresh?->forceFill(['successors' => $links === [] ? null : $links, ...$current ? ['last_piece' => $later($fresh->last_piece, end($pieces))] : []])->save();

            return $fresh;
        });

        if ($fresh === null) {
            return;
        }

        $history->setAttribute('successors', $fresh->successors)->syncOriginalAttributes(['successors']);

        if ($history->line === $fresh->line) {
            $history->setAttribute('last_piece', $fresh->last_piece)->syncOriginalAttributes(['last_piece']);
        }
    }

    private function behind(DatabaseHistory $history): bool
    {
        $last = $this->latest($history);

        return $last !== null && ($last->covers_until ?? $last->taken_at)->lt(now()->subMinutes(self::TROUBLE_MINUTES));
    }

    private function latest(DatabaseHistory $history): ?DatabaseHistoryCopy
    {
        return $history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::DONE)->latest('taken_at')->first();
    }

    private function followCopy(DatabaseHistory $history, HistoryReading $reading): ?string
    {
        $copy = $history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->latest('id')->first();

        if ($copy === null || $reading->copying) {
            $last = $history->copies()->where('line', $history->line)->where('state', '!=', DatabaseHistoryCopy::RUNNING)->latest('id')->first();

            return $last?->state === DatabaseHistoryCopy::FAILED ? $history->error : null;
        }

        $copied = ($reading->copied['id'] ?? null) === (string) $copy->getKey() ? $reading->copied : null;

        if ($copied === null || isset($copied['failed'])) {
            $copy->forceFill(['state' => DatabaseHistoryCopy::FAILED])->save();
            $said = $copied['failed'] ?? '';
            $why = $said === 'elsewhere' && $history->server !== null ? $this->engineOf($history)->elsewhere($history->server) : MysqlHistory::strangeTable($history->engine(), $said);

            return "Coresmith couldn't make a full copy of {$history->engine()} on {$history->server?->name}. " . ($why === null ? 'It tries again in half an hour.' . ($said === '' ? '' : ' It said: ' . Str::limit($said, 200)) : "{$why} Coresmith tries again in half an hour.");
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
        if ($history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::FAILED)->where('updated_at', '>', now()->subMinutes(self::RETRY_MINUTES))->exists()) {
            return false;
        }

        $last = $this->latest($history);

        if ($last === null) {
            return true;
        }

        $days = $last->bytes > self::BIG_BYTES ? DatabaseHistory::DAYS : 1;
        $age = $last->taken_at->diffInHours(now());

        return $age >= $days * 24 + 12
            || ($age >= $days * 24 - 5 && in_array(now()->hour, self::QUIET_HOURS, true))
            || ($age >= self::EARLIEST_HOURS && $last->log_bytes > $this->engineOf($history)->replays());
    }

    private function startCopy(SSHConnection $connection, DatabaseHistory $history, BackupDestination $destination, HistoryReading $reading): void
    {
        $first = $history->copies()->where('line', $history->line)->where('state', DatabaseHistoryCopy::DONE)->doesntExist();
        $copy = $history->copies()->create(['line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => $reading->major, 'data_bytes' => $reading->bytes]);
        $pieceBytes = HistoryScripts::pieceBytes($reading->bytes);
        $pieces = max(3, (int) ceil($reading->bytes / $pieceBytes * 1.1) + 2);

        $this->engineOf($history)->copy($connection, (string) $copy->getKey(), $this->bucket->copyAddresses($destination, $copy, $pieces), $pieceBytes, $first);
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
