<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Enums\DatabaseType;
use InvalidArgumentException;

final readonly class HistoryEngines
{
    public function __construct(public PostgresHistory $postgres, public MysqlHistory $mysql) {}

    public function for(DatabaseType $type): HistoryEngine
    {
        return match ($type) {
            DatabaseType::Postgresql => $this->postgres,
            DatabaseType::Mysql => $this->mysql,
            default => throw new InvalidArgumentException("{$type->value} keeps no history."),
        };
    }

    /**
     * @return list<HistoryEngine>
     */
    public function all(): array
    {
        return [$this->postgres, $this->mysql];
    }
}
