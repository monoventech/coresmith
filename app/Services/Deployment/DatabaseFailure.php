<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\ApplicationType;
use Illuminate\Support\Str;

final class DatabaseFailure
{
    private const DENIED = [
        'MySQL' => ['(using password:'],
        'PostgreSQL' => ['password authentication failed for user', 'no password supplied'],
    ];

    private const REFUSED = [
        'MySQL' => ['SQLSTATE[HY000] [2002]', 'SQLSTATE[HY000] [2006]', 'Mysql2::Error::ConnectionError'],
        'PostgreSQL' => ['SQLSTATE[08006]', 'SQLSTATE[08001]', 'PG::ConnectionBad'],
    ];

    public static function reason(string $output, ApplicationType $type = ApplicationType::Php): ?string
    {
        if ($type === ApplicationType::Ruby && str_contains($output, 'No database file specified')) {
            return 'A production database in config/database.yml has no file, so migrations stopped and nothing was changed. In Edit setup, pick SQLite, kept across deploys, and Coresmith gives each production database a file it keeps.';
        }

        $denied = self::engine($output, self::DENIED);

        if ($denied !== null) {
            return "{$denied} refused the user or password in the app's variables, so nothing was changed. Correct them, then deploy again.";
        }

        $engine = self::engine($output, self::REFUSED);

        return $engine === null ? null : "Migrations couldn't connect to {$engine} where the app's settings point, so nothing was changed. Add a {$engine} database for the app on its server, " . ($type === ApplicationType::Ruby
            ? "then set DATABASE_URL in its environment to that database's URL."
            : 'or check its DB_ settings. To use SQLite instead, set DB_CONNECTION=sqlite.');
    }

    /**
     * @param  array<string, list<string>>  $markers
     */
    private static function engine(string $output, array $markers): ?string
    {
        return collect($markers)->keys()->first(fn(string $engine): bool => Str::contains($output, $markers[$engine]));
    }
}
