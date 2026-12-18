<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Exceptions\EngineBusy;
use App\Exceptions\ReplicaRefused;
use App\Exceptions\ReplicaUnsettled;
use App\Jobs\BackupDatabase;
use App\Jobs\FinishHistory;
use App\Jobs\KeepPool;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\EngineSettings;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryEngines;
use App\Services\Database\QueryStats;
use App\Services\Deployment\AppSettings;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use App\Services\Panel\Formats;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class ReplicaSwitch
{
    public const QUEUED = 'queued';

    public const CHECKING = 'checking';

    public const STOPPING = 'stopping';

    public const SWITCHING = 'switching';

    public const RETURNING = 'returning';

    public const APPS = 'apps';

    public const CLOSE_BYTES = 64 * 1024 ** 2;

    public const WAIT_MINUTES = 3;

    public const LOST_MINUTES = 10;

    public const QUEUE_MINUTES = 20;

    public const RENEW_MINUTES = 10;

    public const RENEW_DAYS = 7;

    public function __construct(private ReplicaEngines $engines, private ReplicaReach $reach, private DatabaseConnections $databases, private ServerLinks $links, private SSHConnectionManager $connections, private AppSettings $settings) {}

    public function over(DatabaseReplica $replica): void
    {
        [$server, $other, $major] = [$replica->server, $replica->replicaServer, (int) $replica->major];
        $this->step($replica, self::CHECKING);
        $reading = $this->engines->for($replica->type)->look($this->connections->for($server));

        if (!$reading->live || !$reading->follows) {
            throw new ReplicaRefused("The replica on {$other->name} isn't following, so nothing changed. Switch once it's up to date.");
        }

        if ($reading->behind > self::CLOSE_BYTES) {
            throw new ReplicaRefused("The replica on {$other->name} is " . Formats::bytes($reading->behind) . " behind, and your databases would be down until it caught up. Nothing changed. Switch once it's closer.");
        }

        $disk = $this->engines->for($replica->type)->facts($this->connections->for($other))->diskMb();
        $end = $this->stop($replica, $major);

        try {
            $this->step($replica, self::SWITCHING);
            ReplicaTurn::hold($replica, ReplicaEngine::TAKEOVER_SECONDS + ReplicaTurn::SECONDS);
            $took = $this->engines->for($replica->type)->promote($this->connections->for($other), $major, $end, $disk, $replica->enabled_events);
            $this->note($replica, ['at' => $took->at, 'reached' => $took->reached]);
        } catch (Throwable $e) {
            if ($this->tookOver($replica) !== true) {
                $this->startAgain($replica);

                throw $e instanceof ReplicaRefused ? $e : new ReplicaRefused("Coresmith lost touch with {$other->name} during the switch, so {$replica->engine()} on {$server->name} runs again and nothing changed.");
            }
        }

        $this->finish($replica, follows: true);
    }

    public function without(DatabaseReplica $replica): void
    {
        [$server, $other, $major] = [$replica->server, $replica->replicaServer, (int) $replica->major];
        $this->step($replica, self::CHECKING);
        $reading = $this->reach->live($replica);

        if ($reading?->live === true) {
            if (!$reading->follows) {
                throw new ReplicaRefused("{$server->name} answers again, so nothing changed. Switch once the replica is up to date.");
            }

            $this->over($replica);

            return;
        }

        $this->step($replica, self::SWITCHING);
        $reading === null || $this->engines->for($replica->type)->fence($this->connections->for($server), $major);
        $disk = $this->engines->for($replica->type)->facts($this->connections->for($other))->diskMb();
        ReplicaTurn::hold($replica, ReplicaEngine::TAKEOVER_SECONDS + ReplicaTurn::SECONDS);
        $took = $this->engines->for($replica->type)->promote($this->connections->for($other), $major, null, $disk, $replica->enabled_events);
        $took->lastChange === null || $replica->forceFill(['current_until' => $took->lastChange])->save();
        $this->note($replica, ['at' => $took->at, 'reached' => $took->reached]);
        $this->finish($replica, follows: false);
    }

    public function recover(DatabaseReplica $replica): void
    {
        $without = ((array) $replica->switch)['without'] ?? false;
        $took = $this->tookOver($replica);

        if ($took === true) {
            $this->finish($replica, follows: $without !== true);
        } elseif ($without === true) {
            $this->without($replica);
        } elseif ($took === null && $replica->updated_at?->gt(now()->subMinutes(self::WAIT_MINUTES)) === true) {
            throw new ReplicaUnsettled;
        } else {
            $this->startAgain($replica);

            throw new ReplicaRefused("The switch stopped before it finished, so {$replica->server?->name} stays the live one.");
        }
    }

    public function waiting(DatabaseReplica $replica): bool
    {
        return $replica->state === DatabaseReplica::SWITCHING
            && (((array) $replica->switch)['step'] ?? self::QUEUED) === self::QUEUED
            && $replica->updated_at?->gt(now()->subMinutes(self::QUEUE_MINUTES)) === true;
    }

    public function lost(DatabaseReplica $replica): bool
    {
        return $replica->updated_at?->lt(now()->subMinutes(self::LOST_MINUTES)) === true;
    }

    public function unfinished(DatabaseReplica $replica): bool
    {
        return $replica->state !== DatabaseReplica::SWITCHING && in_array(((array) $replica->switch)['step'] ?? null, [self::RETURNING, self::APPS], true);
    }

    public function resume(DatabaseReplica $replica): void
    {
        $this->settle($replica);
    }

    /**
     * @return Collection<int, Application>
     */
    public function behind(DatabaseReplica $replica): Collection
    {
        if ($replica->switched_at === null) {
            return new Collection;
        }

        $held = fn($databases) => $databases->where('databases.server_id', $replica->server_id)->where('databases.type', $replica->type);
        $apps = Application::query()->whereNotNull('current_release')->whereHas('databases', $held);
        $older = (clone $apps)->onSettingsFromBefore($replica->switched_at)->pluck('id')->all();

        return $apps->with(['server', 'databases' => $held, 'databases.server', 'databases.pool'])->orderBy('name')->get()
            ->filter(fn(Application $application): bool => $application->running_env === null ? in_array($application->getKey(), $older, true) : $application->databases->contains(fn(ManagedDatabase $database): bool => $this->databases->behind($application, $database) === true))
            ->values();
    }

    public function renew(DatabaseReplica $replica): void
    {
        if ($replica->switched_at?->gt(now()->subDays(self::RENEW_DAYS)) === true) {
            $reached = in_array($replica->state, [DatabaseReplica::COPYING, DatabaseReplica::FOLLOWING], true) && $replica->trouble_since === null ? $replica->replica_server_id : null;
            $this->behind($replica)
                ->filter(fn(Application $application): bool => $application->server !== null && ($application->server->unreachable_since === null || $application->server_id === $reached))
                ->filter(fn(Application $application): bool => Cache::add("database-replica-renews:{$application->getKey()}:{$replica->switched_at->getTimestamp()}", true, now()->addMinutes(self::RENEW_MINUTES)))
                ->each(fn(Application $application) => $this->settings->renew($application, []));
        }
    }

    public function startAgain(DatabaseReplica $replica): void
    {
        $this->engines->for($replica->type)->startAgain($this->connections->fresh($replica->server), (int) $replica->major);
        $this->note($replica, ['stopped' => false]);
    }

    private function stop(DatabaseReplica $replica, int $major): string
    {
        $this->note($replica, ['stopped' => true]);
        $this->step($replica, self::STOPPING);

        try {
            return $this->engines->for($replica->type)->stop($this->connections->for($replica->server), $major);
        } catch (EngineBusy | ReplicaRefused $refused) {
            throw $refused;
        } catch (Throwable $e) {
            report($e);
            $this->startAgain($replica);

            throw new ReplicaRefused("Coresmith lost touch with {$replica->server->name} while it stopped {$replica->engine()}, so {$replica->engine()} runs there again and nothing changed.");
        }
    }

    private function tookOver(DatabaseReplica $replica): ?bool
    {
        $server = $replica->replicaServer;
        $facts = $server === null ? null : rescue(fn(): EngineFacts => $this->engines->for($replica->type)->facts($this->connections->fresh($server)), report: false);

        return $facts?->major === null ? null : !$facts->follows;
    }

    private function finish(DatabaseReplica $replica, bool $follows): void
    {
        $this->swap($replica, $follows);
        $this->settle($replica);
    }

    private function letFollow(DatabaseReplica $replica): void
    {
        ReplicaTurn::hold($replica);

        try {
            $engine = $this->engines->for($replica->type);
            $engine->keepHistoryReady($this->connections->for($replica->replicaServer), DatabaseHistory::of($replica->server, $replica->type)?->state === DatabaseHistory::ON);
            $engine->follow($this->connections->for($replica->replicaServer), (int) $replica->major, LinkAddresses::of($replica->server), ((array) $replica->switch)['at'] ?? null);
            $replica->forceFill(['copied_at' => now()])->save();
        } catch (Throwable $e) {
            $replica->forceFill(['state' => DatabaseReplica::RETURNING, 'error' => $e instanceof ReplicaRefused ? mb_substr($e->getMessage(), 0, 500) : null])->save();
        }
    }

    private function swap(DatabaseReplica $replica, bool $follows): void
    {
        DB::transaction(function () use ($replica, $follows): void {
            [$from, $to, $type] = [$replica->server, $replica->replicaServer, $replica->type];
            $was = DatabaseEngine::of($from, $type);
            $now = DatabaseEngine::of($to, $type);
            $now->forceFill([
                'version' => $was->version,
                'memory_mb' => EngineSettings::suggested($type, ServerMemory::mb($to))->memoryMb,
                'max_connections' => $was->max_connections ?? EngineSettings::usualConnections($type),
                'suggested' => true,
                'isolated' => $was->isolated,
                'restarts_itself' => false,
                'trouble' => null,
                'trouble_since' => null,
            ])->save();
            $was->delete();

            ManagedDatabase::withTrashed()->where('server_id', $from->getKey())->where('type', $type)->where('is_external', false)->update(['server_id' => $to->getKey()]);
            $this->bringHistory($from, $to, $replica, $follows);
            $this->installed($to, $type->value);

            $replica->forceFill([
                'server_id' => $to->getKey(),
                'replica_server_id' => $from->getKey(),
                'state' => $follows ? DatabaseReplica::FOLLOWING : DatabaseReplica::RETURNING,
                'error' => null,
                'trouble_since' => null,
                'told_at' => null,
                'behind' => null,
                'switched_at' => now(),
                'switch' => [...(array) $replica->switch, 'step' => self::APPS, 'stopped' => false, 'old' => ((array) $was->upgrade)['kept'] ?? null],
            ])->save();
            $replica->unsetRelations();
        });
    }

    private function bringHistory(Server $from, Server $to, DatabaseReplica $replica, bool $follows): void
    {
        $history = DatabaseHistory::of($from, $replica->type);
        $leftover = DatabaseHistory::of($to, $replica->type);

        if ($history === null) {
            return;
        }

        if ($leftover !== null) {
            $leftover->copies()->update(['database_history_id' => $history->getKey(), 'state' => DatabaseHistoryCopy::FAILED]);
            $leftover->delete();
        }

        if ($follows && $history->line !== null) {
            FinishHistory::dispatch($history, $from, $history->only(['line', 'bucket', 'folder']))->afterCommit();
        }

        $history->forceFill(['server_id' => $to->getKey()])->save();
        $cut = ((array) $replica->switch)['reached'] ?? null;
        app(DatabaseHistories::class)->switched($history->setRelation('server', $to), $cut === null ? null : $this->startsAt($replica), $cut);
    }

    private function installed(Server $server, string $type): void
    {
        $meta = (array) $server->fresh()?->meta;
        $server->forceFill(['meta' => [...$meta, 'installed_databases' => array_values(array_unique([...(array) ($meta['installed_databases'] ?? []), $type]))]])->save();
    }

    private function settle(DatabaseReplica $replica): void
    {
        $this->step($replica, self::APPS);
        [$now, $left] = [$replica->server, $replica->replicaServer];
        $databases = ManagedDatabase::query()->where('server_id', $now->getKey())->where('type', $replica->type)->where('is_external', false)->with('server')->get();

        if (DatabasePool::onServer($now)->where('state', '!=', DatabasePool::FAILED)->exists()) {
            rescue(fn() => (new KeepPool($now))->runNow());
            KeepPool::dispatch($left);
            ServerLink::query()->where('database_server_id', $now->getKey())->where('state', ServerLink::LINKED)->get()->each(function (ServerLink $link) use ($replica): void {
                ReplicaTurn::hold($replica);
                rescue(fn() => $this->links->join($link));
            });
        }

        $databases->each(function (ManagedDatabase $database): void {
            $this->databases->refresh($database, dead: true);
            app(DatabaseHealth::class)->forget($database);
            app(QueryStats::class)->forget($database);
            app(DatabaseBackups::class)->forget($database);
            BackupDatabase::dispatch($database, now()->format('YmdHis'));
        });

        $this->renew($replica);

        if ($replica->state === DatabaseReplica::FOLLOWING) {
            $this->step($replica, self::RETURNING);
            $this->letFollow($replica);
        }

        ReplicaTurn::hold($replica);
        $history = DatabaseHistory::of($now, $replica->type);

        if ($history?->state === DatabaseHistory::ON) {
            rescue(fn() => app(DatabaseHistories::class)->restart($this->connections->for($now), $history, newLine: false, from: ((array) $replica->switch)['reached'] ?? null ? $this->startsAt($replica) : null));
        } elseif ($replica->type === DatabaseType::Postgresql && ($history === null || $history->state === DatabaseHistory::FAILED)) {
            rescue(fn() => app(HistoryEngines::class)->for($replica->type)->turnOffLeftover($this->connections->for($now)));
        }
    }

    private function step(DatabaseReplica $replica, string $step): void
    {
        ReplicaTurn::hold($replica);
        $this->note($replica, ['step' => $step]);
    }

    /**
     * @param  array<string, mixed>  $more
     */
    private function startsAt(DatabaseReplica $replica): ?string
    {
        $at = ((array) $replica->switch)['at'] ?? null;

        return is_string($at) ? Str::beforeLast($at, ':') : null;
    }

    private function note(DatabaseReplica $replica, array $more): void
    {
        $replica->forceFill(['switch' => [...(array) $replica->switch, ...$more]])->save();
    }
}
