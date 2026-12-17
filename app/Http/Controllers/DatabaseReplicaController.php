<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\EndReplica;
use App\Jobs\StartReplica;
use App\Jobs\SwitchToReplica;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaPlaces;
use App\Services\Database\Replica\ReplicaSwitch;
use App\Services\Deployment\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class DatabaseReplicaController extends Controller
{
    private const BUSY = 'Coresmith is still working on the last change. Try again in a minute.';

    private const ADD_SECONDS = 10;

    public function store(Request $request, Server $server, ManagedDatabase $database, DatabaseReplicas $replicas, ReplicaPlaces $places): RedirectResponse
    {
        $this->allow($server, $database);
        $refusal = $replicas->planNote($server) ?? $places->refusal($server, $database->type);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        if (DatabaseReplica::of($server, $database->type) !== null) {
            return back();
        }

        $other = Server::query()->where('team_id', $server->team_id)->whereKeyNot($server->getKey())->find((string) $request->validate(['server' => ['required', 'string']], ['server.*' => 'Pick a server.'])['server']);
        $reason = $other === null || !$request->user()->can('view', $other) ? 'Pick a server.' : $places->reason($request->user(), $server, $other, $database->type);

        if ($other === null || $reason !== null) {
            throw ValidationException::withMessages(['server' => $reason]);
        }

        $replica = Cache::lock("database-replica-add:{$server->getKey()}:{$database->type->value}", self::ADD_SECONDS)->get(fn(): ?DatabaseReplica => DatabaseReplica::of($server, $database->type) === null
            ? DatabaseReplica::create(['server_id' => $server->getKey(), 'replica_server_id' => $other->getKey(), 'type' => $database->type, 'state' => DatabaseReplica::STARTING])
            : null);

        if (!$replica instanceof DatabaseReplica) {
            return back();
        }

        StartReplica::dispatch($replica);

        return back()->with('success', "Copying {$replica->engine()} to {$other->name}.");
    }

    public function again(Server $server, ManagedDatabase $database): RedirectResponse
    {
        $replica = $this->replica($server, $database);

        if ($replica->state !== DatabaseReplica::FAILED && !($replica->state === DatabaseReplica::STARTING && !$replica->busy())) {
            return back();
        }

        $aside = $replica->leftBehind();
        $replica->forceFill(['state' => DatabaseReplica::STARTING, 'error' => null, 'trouble_since' => null])->touch();
        StartReplica::dispatch($replica, $aside);

        return back()->with('success', "Copying {$replica->engine()} to {$replica->replicaServer?->name} again.");
    }

    public function switch(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $replica = $this->replica($server, $database);
        $without = (bool) $request->validate(['without' => ['required', 'boolean']])['without'] && $replica->down();

        if ($replica->state !== DatabaseReplica::FOLLOWING || DatabaseEngine::changingOn($server, $database->type) !== null) {
            return back()->with('error', $replica->busy() ? self::BUSY : "The replica on {$replica->replicaServer?->name} isn't ready to take over.");
        }

        if (!$without && $replica->trouble_since !== null) {
            return back()->with('error', "The replica on {$replica->replicaServer?->name} stopped following, so it lacks the newest changes. Wait until it's up to date.");
        }

        $moving = $without ? null : ApplicationMove::query()->whereIn('state', ApplicationMove::BEFORE_CUT_OVER)->where(fn(Builder $moves) => $moves->where('from_server_id', $server->getKey())->orWhere('to_server_id', $server->getKey()))->with('application')->first();

        if ($moving !== null) {
            return back()->with('error', "{$moving->application?->name} is moving to {$moving->toServer?->name}. Switch once it's there.");
        }

        $replica->forceFill(['state' => DatabaseReplica::SWITCHING, 'switch' => ['step' => 'queued', 'from' => $server->name, 'without' => $without, 'by' => (string) $request->user()->getKey(), 'error' => null, 'started_at' => now()->toIso8601String(), 'finished_at' => null]])->touch();
        SwitchToReplica::dispatch($replica, $without);

        return back()->with('success', "Switching to {$replica->replicaServer?->name}.");
    }

    public function renew(Server $server, ManagedDatabase $database, ReplicaSwitch $switch, AppSettings $settings): RedirectResponse
    {
        $replica = $this->replica($server, $database);
        $switch->behind($replica)->each(fn(Application $application) => $settings->renew($application, []));

        return back()->with('success', "Giving your apps the address on {$server->name}.");
    }

    public function destroy(Server $server, ManagedDatabase $database): RedirectResponse
    {
        $replica = $this->replica($server, $database);

        if ($replica->busy()) {
            return back()->with('error', self::BUSY);
        }

        if ($replica->state === DatabaseReplica::FOLLOWING && $replica->down()) {
            return back()->with('error', "{$replica->engine()} on {$server->name} doesn't answer, and {$replica->replicaServer?->name} has its databases. Switch to {$replica->replicaServer?->name} first.");
        }

        $before = $replica->state;
        $replica->forceFill(['state' => DatabaseReplica::STOPPING, 'error' => null])->touch();
        EndReplica::dispatch($replica, $before);

        return back()->with('success', "Removing the replica from {$replica->replicaServer?->name}.");
    }

    private function allow(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('view', $database);
        $this->authorize('update', $server);
        abort_unless($database->server_id === $server->getKey() && $database->replicates(), 404);
    }

    private function replica(Server $server, ManagedDatabase $database): DatabaseReplica
    {
        $this->allow($server, $database);
        $replica = DatabaseReplica::of($server, $database->type);
        abort_if($replica === null, 404);
        $replica->replicaServer === null || $this->authorize('update', $replica->replicaServer);

        return $replica;
    }
}
