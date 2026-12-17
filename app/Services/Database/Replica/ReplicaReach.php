<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use RuntimeException;

final readonly class ReplicaReach
{
    public const CONNECT_SECONDS = 15;

    public function __construct(private PostgresReplica $engine, private SSHConnectionManager $connections) {}

    public static function gone(?Server $server): bool
    {
        return $server === null || $server->trashed();
    }

    public function live(?Server $server): ?ReplicaReading
    {
        return $this->briefly($server, fn(SSHConnection $connection): ReplicaReading => $this->engine->look($connection));
    }

    public function copy(DatabaseReplica $replica): ?CopyReading
    {
        return $this->briefly($replica->replicaServer, fn(SSHConnection $connection): CopyReading => $this->engine->lookAtReplica($connection, (int) $replica->major));
    }

    /**
     * @template T
     *
     * @param  callable(SSHConnection): T  $read
     * @return T|null
     */
    private function briefly(?Server $server, callable $read): mixed
    {
        if (self::gone($server)) {
            return null;
        }

        $connection = $this->connections->brief($server, self::CONNECT_SECONDS);

        try {
            return $read($connection);
        } catch (RuntimeException) {
            return null;
        } finally {
            $connection->disconnect();
        }
    }
}
