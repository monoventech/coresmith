<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Exceptions\ReplicaRefused;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use RuntimeException;

final readonly class ReplicaRemoval
{
    public function __construct(private PostgresReplica $engine, private ReplicaReach $reach, private ServerLinks $links, private SSHConnectionManager $connections) {}

    public function end(DatabaseReplica $replica): void
    {
        if ((int) $replica->major !== 0) {
            if ($this->reach->live($replica->server)?->live !== true) {
                throw new ReplicaRefused("PostgreSQL on {$replica->server?->name} doesn't answer, and {$replica->replicaServer?->name} has a copy of its databases, so nothing was removed. Switch to {$replica->replicaServer?->name}, or bring {$replica->server?->name} back first.");
            }

            $this->engine->release($this->connections->for($replica->server));
        }

        $replica->forceFill(['state' => DatabaseReplica::LEFT, 'error' => null])->save();
        $this->clear($replica);
    }

    public function clear(DatabaseReplica $replica): void
    {
        [$server, $other, $major] = [$replica->server, $replica->replicaServer, (int) $replica->major];

        if ($major !== 0) {
            if (!ReplicaReach::gone($other) && !$this->forget($replica, $other, $major)) {
                return;
            }

            if (!ReplicaReach::gone($server) && !$this->forbid($replica, $server, $major)) {
                return;
            }
        }

        if ($other !== null) {
            $meta = (array) $other->meta;
            $other->forceFill(['meta' => [...$meta, 'installed_databases' => array_values(array_diff((array) ($meta['installed_databases'] ?? []), [$replica->type->value]))]])->save();
            DatabaseEngine::query()->where('server_id', $other->getKey())->where('type', $replica->type)->delete();
        }

        $replica->delete();
        $this->links->sweep();
    }

    private function forget(DatabaseReplica $replica, Server $other, int $major): bool
    {
        if ($other->unreachable_since !== null || $this->reach->copy($replica) === null) {
            return false;
        }

        ReplicaTurn::hold($replica, PostgresReplica::INSTALL_SECONDS + ReplicaTurn::SECONDS);
        $this->engine->forget($this->connections->for($other), $major, left: $replica->leftBehind());

        return true;
    }

    private function forbid(DatabaseReplica $replica, Server $server, int $major): bool
    {
        if (DatabaseReplica::of($server, $replica->type) !== null) {
            return true;
        }

        try {
            $this->engine->forbid($this->connections->for($server), $major);
            $this->engine->sweep($this->connections->for($server), $major, 0);
        } catch (RuntimeException $e) {
            report($e);

            return false;
        }

        return true;
    }
}
