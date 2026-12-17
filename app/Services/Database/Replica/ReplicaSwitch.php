<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Exceptions\ReplicaRefused;
use App\Jobs\BackupDatabase;
use App\Jobs\KeepPool;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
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
use App\Services\Database\QueryStats;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ReplicaSwitch
{
    public function __construct(private PostgresReplica $engine, private DatabaseConnections $databases, private ServerLinks $links, private SSHConnectionManager $connections) {}

    public function over(DatabaseReplica $replica): void
    {
        [$server, $other, $major] = [$replica->server, $replica->replicaServer, (int) $replica->major];
        $disk = $this->engine->facts($this->connections->for($other))->diskMb();

        $this->step($replica, 'stopping');
        $end = $this->engine->stop($this->connections->for($server), $major);

        try {
            $this->step($replica, 'switching');
            $this->engine->promote($this->connections->for($other), $major, $end, $disk);
        } catch (Throwable $e) {
            if (!$this->tookOver($other)) {
                $this->engine->startAgain($this->connections->fresh($server), $major);

                throw $e instanceof ReplicaRefused ? $e : new ReplicaRefused("Coresmith lost touch with {$other->name} during the switch, so PostgreSQL on {$server->name} runs again and nothing changed.");
            }
        }

        $this->finish($replica, true);
    }

    public function without(DatabaseReplica $replica): void
    {
        [$other, $major] = [$replica->replicaServer, (int) $replica->major];
        $this->step($replica, 'switching');
        $last = $this->engine->promote($this->connections->for($other), $major, null, $this->engine->facts($this->connections->for($other))->diskMb());
        $last === null || $replica->forceFill(['current_until' => $last])->save();
        $this->finish($replica, false);
    }

    public function recover(DatabaseReplica $replica): void
    {
        if ($this->tookOver($replica->replicaServer)) {
            $this->finish($replica, (((array) $replica->switch)['without'] ?? false) !== true);

            return;
        }

        $this->engine->startAgain($this->connections->for($replica->server), (int) $replica->major);

        throw new ReplicaRefused("The switch stopped before it finished, so {$replica->server?->name} stays the live one.");
    }

    /**
     * @return Collection<int, Application>
     */
    public function behind(DatabaseReplica $replica): Collection
    {
        return $replica->switched_at === null ? new Collection : Application::query()
            ->whereNotNull('current_release')
            ->whereHas('databases', fn($databases) => $databases->where('databases.server_id', $replica->server_id)->where('databases.type', $replica->type))
            ->where(fn($apps) => $apps->whereNull('settings_at')->orWhere('settings_at', '<', $replica->switched_at))
            ->whereDoesntHave('deployments', fn($deployments) => $deployments->whereColumn('deployments.release', 'applications.current_release')->where('started_at', '>=', $replica->switched_at))
            ->with('server')->orderBy('name')->get();
    }

    private function tookOver(?Server $server): bool
    {
        $facts = $server === null ? null : rescue(fn(): EngineFacts => $this->engine->facts($this->connections->fresh($server)), report: false);

        return $facts !== null && $facts->major !== null && !$facts->follows;
    }

    private function finish(DatabaseReplica $replica, bool $bothAnswer): void
    {
        [$server, $other] = [$replica->server, $replica->replicaServer];
        $this->swap($replica, $bothAnswer ? DatabaseReplica::FOLLOWING : DatabaseReplica::RETURNING);

        if ($bothAnswer) {
            $this->step($replica, 'returning');

            try {
                $this->engine->follow($this->connections->for($server), (int) $replica->major, LinkAddresses::of($other));
                $replica->forceFill(['copied_at' => now()])->save();
            } catch (Throwable $e) {
                $replica->forceFill(['state' => DatabaseReplica::RETURNING, 'error' => $e instanceof ReplicaRefused ? mb_substr($e->getMessage(), 0, 500) : null])->save();
            }
        }

        $this->settle($replica, $server, $other);
    }

    private function swap(DatabaseReplica $replica, string $state): void
    {
        DB::transaction(function () use ($replica, $state): void {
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
            DatabaseHistory::query()->where('server_id', $from->getKey())->where('type', $type)->update(['server_id' => $to->getKey()]);
            $this->installed($to, $type->value);

            $replica->forceFill(['server_id' => $to->getKey(), 'replica_server_id' => $from->getKey(), 'state' => $state, 'error' => null, 'trouble_since' => null, 'told_at' => null, 'behind' => null, 'switched_at' => now()])->save();
            $replica->unsetRelations();
        });
    }

    private function installed(Server $server, string $type): void
    {
        $meta = (array) $server->fresh()?->meta;
        $server->forceFill(['meta' => [...$meta, 'installed_databases' => array_values(array_unique([...(array) ($meta['installed_databases'] ?? []), $type]))]])->save();
    }

    private function settle(DatabaseReplica $replica, Server $left, Server $now): void
    {
        $this->step($replica, 'apps');
        $databases = ManagedDatabase::query()->where('server_id', $now->getKey())->where('type', $replica->type)->where('is_external', false)->with('server')->get();

        if (DatabasePool::onServer($now)->where('state', '!=', DatabasePool::FAILED)->exists()) {
            rescue(fn() => (new KeepPool($now))->runNow());
            KeepPool::dispatch($left);
            ServerLink::query()->where('database_server_id', $now->getKey())->where('state', ServerLink::LINKED)->get()->each(fn(ServerLink $link) => rescue(fn() => $this->links->join($link)));
        }

        $databases->each(function (ManagedDatabase $database): void {
            $this->databases->refresh($database);
            app(DatabaseHealth::class)->forget($database);
            app(QueryStats::class)->forget($database);
            app(DatabaseBackups::class)->forget($database);
            BackupDatabase::dispatch($database, now()->format('YmdHis'));
        });

        $this->behind($replica)->each(fn(Application $application) => RenewApplication::dispatch($application));

        $history = DatabaseHistory::of($now, $replica->type);
        $history === null || rescue(fn() => app(DatabaseHistories::class)->restart($this->connections->for($now), $history));
    }

    private function step(DatabaseReplica $replica, string $step): void
    {
        $replica->forceFill(['switch' => [...(array) $replica->switch, 'step' => $step]])->save();
    }
}
