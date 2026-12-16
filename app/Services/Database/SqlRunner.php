<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Exceptions\SSHCommandFailedException;
use App\Models\ManagedDatabase;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Str;

final class SqlRunner
{
    public const SECONDS = 15;

    public const ROWS = 200;

    public const BYTES = 2_097_152;

    private const ALLOWANCE = 15;

    private const STOPPED_LATE = 124;

    private const TOO_OLD = 'coresmith-sql: old';

    private const RUN = <<<'BASH'
        umask 077
        kind=$1 mark=$2 cap=$3 seconds=$4
        shift 4
        IFS= read -r secret
        case "$kind" in
          postgres) case "$(psql --help=commands 2>/dev/null)" in *'\restrict'*) ;; *) echo "coresmith-sql: old"; exit 1 ;; esac ;;
        esac
        work=$(mktemp -d) || exit 1
        trap 'rm -rf "$work"' EXIT
        printf '%s' "$secret" | base64 -d > "$work/secret"
        chown -R nobody "$work"
        runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent LC_ALL=C.UTF-8 SECRET="$work/secret" \
          timeout -s INT -k 3 "$seconds" bash -c 'ulimit -v 524288; exec env "${@//@secret@/$SECRET}"' sql "$@" 2> "$work/said" | head -c "$cap"
        code=${PIPESTATUS[0]}
        printf '\n%s %s\n' "$mark" "$code"
        head -c 6000 "$work/said"
        BASH;

    public function __construct(private readonly PostgresDriver $postgres, private readonly MysqlDriver $mysql) {}

    public function run(SSHConnection $connection, ManagedDatabase $database, #[\SensitiveParameter] string $sql, bool $changes = false, int $rows = self::ROWS): SqlAnswer
    {
        $postgres = $database->type === DatabaseType::Postgresql;
        $name = SafeName::assertDatabaseIdentifier((string) $database->name);
        $user = SafeName::assertDatabaseIdentifier((string) $database->db_user);
        $port = (int) $database->port;
        $key = Str::random(12);
        $limit = self::SECONDS + 2;

        [$secret, $before, $arguments] = $postgres ? [
            $this->postgres->passfile($name, $user, $port, (string) $database->db_password),
            '',
            [
                'PGPASSFILE=@secret@', 'PGCONNECT_TIMEOUT=5', 'PGCLIENTENCODING=UTF8',
                "PGOPTIONS=-c statement_timeout={$limit}s -c default_transaction_read_only=" . ($changes ? 'off' : 'on'),
                'psql', '-X', '-v', 'ON_ERROR_STOP=1', '-v', 'FETCH_COUNT=' . ($rows + 1),
                '-P', 'format=unaligned', '-P', "title=t{$key}", '-P', "fieldsep=f{$key}", '-P', "recordsep=r{$key}", '-P', "null=n{$key}",
                '-h', '127.0.0.1', '-p', (string) $port, '-U', $user, '-d', $name,
                '-c', '\timing on', '-c', "\\restrict {$key}", '-f', '-',
            ],
        ] : [
            $this->mysql->credentials($user, (string) $database->db_password),
            'SET SESSION sql_select_limit = ' . ($rows + 1) . " /*!50708 , max_execution_time = {$limit}000 */ /*M!100100 , max_statement_time = {$limit} */;" . ($changes ? '' : ' SET SESSION TRANSACTION READ ONLY;') . "\n",
            [
                'mysql', '--defaults-file=@secret@', '--no-auto-rehash', '--default-character-set=utf8mb4', '--connect-timeout=5',
                '--binary-mode', '--local-infile=0', '--loose-binary-as-hex', '--comments', '--quick', '--xml', '-vvv', $name,
            ],
        ];

        $command = implode(' ', array_map(escapeshellarg(...), ['-c', self::RUN, 'sql', $postgres ? 'postgres' : 'mysql', "m{$key}", (string) self::BYTES, (string) self::SECONDS, ...$arguments]));
        $output = $connection->executeWithInput('bash ' . $command, base64_encode($secret) . "\n{$before}{$sql}\n", self::SECONDS + self::ALLOWANCE, sudo: true)->output;
        $end = strrpos($output, "\nm{$key} ");

        if ($end === false) {
            return str_contains($output, self::TOO_OLD) ? new SqlAnswer(trouble: SqlAnswer::TOO_OLD) : throw new SSHCommandFailedException($output, 1);
        }

        [$code, $said] = explode("\n", substr($output, $end + strlen("\nm{$key} ")), 2) + [1 => ''];
        $text = substr($output, 0, $end);
        $said = mb_scrub($said);

        return $postgres
            ? $this->postgresAnswer($text, $said, (int) $code, $key, $rows)
            : $this->mysqlAnswer($text, $said, (int) $code, $rows, $changes ? 1 : 2);
    }

    private function postgresAnswer(string $text, string $said, int $code, string $key, int $rows): SqlAnswer
    {
        [$results, $cut] = SqlOutput::postgres($text, $key, $rows);
        [$error, $notices] = SqlOutput::postgresSays($said);
        $says = fn(string $words): bool => str_contains((string) $error, $words);

        return $this->answer($results, $notices, $cut, match (true) {
            $cut => null,
            $code === self::STOPPED_LATE, $says('canceling statement due to statement timeout') => SqlAnswer::LATE,
            $error === null => $code === 0 ? null : SqlAnswer::REFUSED,
            $says('in a read-only transaction') => SqlAnswer::CHANGES,
            $says('backslash commands are restricted'), $says('\unrestrict: wrong key') => SqlAnswer::COMMAND,
            $says('out of memory for query result') => SqlAnswer::TOO_BIG,
            !str_contains($text, 'Timing is on.') => SqlAnswer::SIGN_IN,
            default => SqlAnswer::REFUSED,
        }, $error);
    }

    private function mysqlAnswer(string $text, string $said, int $code, int $rows, int $skip): SqlAnswer
    {
        [$results, $cut] = SqlOutput::mysql($text, $rows, $skip);
        $error = SqlOutput::mysqlSays($said);
        $says = fn(string $words): bool => str_contains((string) $error, $words);

        return $this->answer($results, null, $cut, match (true) {
            $cut => null,
            $code === self::STOPPED_LATE, $says('(error 3024)'), $says('(error 1969)') => SqlAnswer::LATE,
            $error === null => $code === 0 ? null : SqlAnswer::REFUSED,
            $says('(error 1792)') => SqlAnswer::CHANGES,
            $says('Unknown command') => SqlAnswer::COMMAND,
            !str_contains($text, '--------------') => SqlAnswer::SIGN_IN,
            default => SqlAnswer::REFUSED,
        }, $error);
    }

    /**
     * @param  list<SqlResult>  $results
     */
    private function answer(array $results, ?string $notices, bool $cut, ?string $trouble, ?string $error): SqlAnswer
    {
        return new SqlAnswer($results, $trouble, $trouble === null ? null : $error, $notices, $cut);
    }
}
