<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use RuntimeException;

final class DatabaseIsolation
{
    private const FAILED = 'coresmith-isolation-failed';

    private const SQL = <<<'SQL'
        WITH door AS (
            SELECT 1 WHERE has_database_privilege('public', current_database(), 'CONNECT')
        ), floor AS (
            SELECT 1 FROM pg_namespace n WHERE n.nspname = 'public' AND has_schema_privilege('public', n.oid, 'CREATE')
        ), kept AS (
            SELECT r.rolname FROM pg_roles r
            WHERE r.rolcanlogin AND NOT r.rolsuper AND r.rolname <> :'owner' AND (
                r.rolname <> ALL (string_to_array(:'neighbours', ','))
                OR EXISTS (SELECT FROM pg_shdepend d JOIN pg_database b ON b.oid = d.dbid WHERE b.datname = current_database() AND d.refclassid = 'pg_authid'::regclass AND d.refobjid = r.oid)
                OR EXISTS (SELECT FROM pg_stat_activity a WHERE a.datname = current_database() AND a.usesysid = r.oid)
            )
        )
        SELECT statement FROM (
            SELECT 1 AS step, format('GRANT CONNECT, TEMPORARY ON DATABASE %I TO %I', current_database(), rolname) AS statement FROM kept, door
            UNION ALL SELECT 2, format('GRANT CREATE ON SCHEMA public TO %I', rolname) FROM kept, floor
            UNION ALL SELECT 3, format('REVOKE CONNECT, TEMPORARY ON DATABASE %I FROM PUBLIC', current_database()) FROM door
            UNION ALL SELECT 4, 'REVOKE CREATE ON SCHEMA public FROM PUBLIC' FROM floor
        ) steps ORDER BY step
        \gexec
        SQL;

    private const EACH = 'cd /; sql=$(cat); neighbours=$1; shift; while [ $# -gt 1 ]; do printf "%s\n" "$sql" | sudo -u postgres env PGOPTIONS="-c search_path=pg_catalog" psql -X -q -v ON_ERROR_STOP=1 -v owner="$2" -v neighbours="$neighbours" -d "$1" >/dev/null || echo "' . self::FAILED . ' $1"; shift 2; done';

    public function __construct(private readonly CoresmithDatabase $own) {}

    public function putUp(SSHConnection $connection): void
    {
        $server = $connection->server();
        $databases = ManagedDatabase::query()
            ->where('server_id', $server->getKey())
            ->where('type', DatabaseType::Postgresql)
            ->where('status', ManagedDatabase::READY)
            ->where('is_external', false)
            ->orderBy('name')
            ->get()
            ->reject(fn(ManagedDatabase $database): bool => $this->own->holds($database));

        if ($databases->isEmpty()) {
            return;
        }

        $pairs = $databases->flatMap(fn(ManagedDatabase $database): array => [SafeName::assertDatabaseIdentifier((string) $database->name), SafeName::assertDatabaseIdentifier((string) $database->db_user)]);
        $command = ['bash', '-c', self::EACH, 'isolate', $databases->pluck('db_user')->implode(','), ...$pairs];
        $output = $connection->executeWithInput(implode(' ', array_map(escapeshellarg(...), $command)), self::SQL . "\n", sudo: true)->throw()->output;

        if (preg_match_all('/^' . self::FAILED . ' (\S+)$/m', $output, $failed) > 0) {
            report(new RuntimeException("Other databases' users can still connect to " . implode(', ', $failed[1]) . " on {$server->name}: " . mb_substr($output, 0, 500)));
        }
    }
}
