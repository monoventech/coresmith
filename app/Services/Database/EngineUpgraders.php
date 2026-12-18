<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\Server;
use InvalidArgumentException;

final readonly class EngineUpgraders
{
    public function __construct(private PostgresUpgrade $postgres, private MysqlUpgrade $mysql) {}

    public function for(DatabaseType $type): EngineUpgrader
    {
        return match ($type) {
            DatabaseType::Postgresql => $this->postgres,
            DatabaseType::Mysql => $this->mysql,
            default => throw new InvalidArgumentException("{$type->value} has no versions to change to."),
        };
    }

    public static function major(DatabaseType $type, ?string $version): ?int
    {
        return $type === DatabaseType::Mysql ? MysqlVersions::major($version) : PostgresVersions::major($version);
    }

    /**
     * @return list<int>
     */
    public static function newer(DatabaseType $type, Server $server, ?string $version): array
    {
        return $type === DatabaseType::Mysql ? MysqlVersions::newerThan($server, $version) : PostgresVersions::newerThan($version);
    }
}
