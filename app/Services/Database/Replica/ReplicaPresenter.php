<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\User;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Spatie\Activitylog\Models\Activity;

final readonly class ReplicaPresenter
{
    private const CLOSE_BYTES = 1024 ** 2;

    private const SHOWN_HOURS = 24;

    public function __construct(private DatabaseReplicas $replicas, private ReplicaPlaces $places, private ReplicaSwitch $switch, private TeamAccess $access) {}

    /**
     * @return array<string, mixed>|null
     */
    public function for(User $user, Server $server, ManagedDatabase $database): ?array
    {
        if (!$database->replicates()) {
            return null;
        }

        $replica = DatabaseReplica::of($server, $database->type);
        $mayChange = $user->can('update', $server);
        $refusal = $this->places->refusal($server, $database->type);

        if ($replica === null && (!$mayChange || $refusal !== null)) {
            return null;
        }

        $planNote = $this->replicas->planNote($server);

        return [
            'engine' => DatabaseEngine::nameOn($server, $database->type),
            'state' => $replica->state ?? 'off',
            'stuck' => $replica !== null && in_array($replica->state, [DatabaseReplica::STARTING, DatabaseReplica::STOPPING], true) && !$replica->busy(),
            'plan_note' => $replica === null ? $planNote : null,
            'restarts' => ($replica === null || $replica->state === DatabaseReplica::STARTING) && $database->type === DatabaseType::Mysql && MysqlDriver::isMariaDb($server->os_name) && DatabaseHistory::of($server, $database->type)?->state !== DatabaseHistory::ON,
            'left' => $this->left($user, $server, $database->type),
            'places' => $replica === null && $planNote === null ? $this->places->for($user, $server, $database->type) : [],
            'can_change' => $mayChange && ($replica?->replicaServer === null || $user->can('update', $replica->replicaServer)),
            ...($replica === null ? $this->nothing() : $this->about($user, $server, $replica)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nothing(): array
    {
        return ['on' => null, 'error' => null, 'progress' => null, 'size' => null, 'behind' => null, 'catching_up' => false, 'current_until' => null, 'down' => false, 'address' => null, 'switch' => null, 'apps' => [], 'unlinked' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function about(User $user, Server $server, DatabaseReplica $replica): array
    {
        $other = $replica->replicaServer;
        $following = $replica->state === DatabaseReplica::FOLLOWING;
        $port = $replica->type === DatabaseType::Postgresql ? PostgresDriver::PORT : MysqlDriver::PORT;

        return [
            'on' => $other === null ? null : ['name' => (string) $other->name, 'href' => $this->access->canSeeServer($user, $other) ? route('servers.show', $other) : null],
            'error' => $replica->error,
            'progress' => $replica->state === DatabaseReplica::COPYING && $replica->bytes > 0 ? min(99, intdiv((int) $replica->copied * 100, (int) $replica->bytes)) : null,
            'size' => $replica->bytes === null ? null : Formats::bytes($replica->bytes),
            'behind' => $following && $replica->behind >= self::CLOSE_BYTES ? Formats::bytes($replica->behind) : null,
            'catching_up' => $following && $replica->error === null && ($replica->trouble_since !== null || $replica->current_until === null),
            'current_until' => $replica->current_until === null ? null : $replica->current_until->format('M j, H:i:s T'),
            'down' => $following && $replica->down(),
            'address' => $following && $other !== null ? ['here' => "127.0.0.1:{$port}", 'elsewhere' => $other->link_address === null ? null : "{$other->link_address}:{$port}"] : null,
            'switch' => $this->switched($replica),
            'apps' => $this->switch->behind($replica)->filter(fn(Application $application): bool => $this->access->canSeeApplication($user, $application))->map(fn(Application $application): array => $this->waiting($application, $replica))->values()->all(),
            'unlinked' => $this->unlinked($user, $replica),
        ];
    }

    /**
     * @return array{step: string|null, error: string|null, when: string|null, from: string|null}|null
     */
    private function switched(DatabaseReplica $replica): ?array
    {
        $switch = (array) $replica->switch;
        $finished = is_string($switch['finished_at'] ?? null) ? CarbonImmutable::parse($switch['finished_at']) : null;

        if ($switch === [] || ($finished !== null && $finished->lt(now()->subHours(self::SHOWN_HOURS)))) {
            return null;
        }

        return ['step' => $switch['step'] ?? null, 'error' => $switch['error'] ?? null, 'when' => Formats::when($finished), 'from' => $switch['from'] ?? null];
    }

    /**
     * @return array{name: string, href: string, error: string|null}
     */
    private function waiting(Application $application, DatabaseReplica $replica): array
    {
        $tried = Activity::query()->forSubject($application)->where('description', 'application_not_renewed')->where('created_at', '>=', $replica->switched_at)->latest('id')->first();

        return ['name' => (string) $application->name, 'href' => route('servers.applications.show', [$application->server, $application]), 'error' => $tried?->getProperty('error')];
    }

    /**
     * @return list<string>
     */
    private function left(User $user, Server $server, DatabaseType $type): array
    {
        return DatabaseReplica::query()->where('server_id', $server->getKey())->where('type', $type)->where('state', DatabaseReplica::LEFT)->with('replicaServer')->get()
            ->filter(fn(DatabaseReplica $left): bool => !ReplicaReach::gone($left->replicaServer) && $this->access->canSeeServer($user, $left->replicaServer))
            ->map(fn(DatabaseReplica $left): string => (string) $left->replicaServer->name)->sort()->values()->all();
    }

    /**
     * @return list<string>
     */
    private function unlinked(User $user, DatabaseReplica $replica): array
    {
        return ServerLink::query()->where('database_server_id', $replica->replica_server_id)->where('app_server_id', '!=', $replica->server_id)->where('state', ServerLink::FAILED)->with('appServer')->get()
            ->filter(fn(ServerLink $link): bool => $link->appServer !== null && $this->access->canSeeServer($user, $link->appServer))
            ->map(fn(ServerLink $link): string => (string) $link->appServer->name)->sort()->values()->all();
    }
}
