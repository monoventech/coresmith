<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum DatabaseType: string
{
    case Mysql = 'mysql';
    case Postgresql = 'postgresql';
    case Redis = 'redis';
    case Sqlite = 'sqlite';

    /**
     * @return list<self>
     */
    public static function servers(): array
    {
        return [self::Mysql, self::Postgresql, self::Redis];
    }
}
