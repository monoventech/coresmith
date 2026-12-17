<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use InvalidArgumentException;

final readonly class ReplicaEngines
{
    public function __construct(public PostgresReplica $postgres, public MysqlReplica $mysql) {}

    public function for(DatabaseType $type): ReplicaEngine
    {
        return match ($type) {
            DatabaseType::Postgresql => $this->postgres,
            DatabaseType::Mysql => $this->mysql,
            default => throw new InvalidArgumentException("{$type->value} has no replicas."),
        };
    }
}
