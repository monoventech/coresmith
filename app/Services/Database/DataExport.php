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
use Closure;
use Illuminate\Support\Str;

final class DataExport
{
    public const ROWS = 100_000;

    public const BYTES = 52_428_800;

    public const BLOCK_BYTES = 8_388_608;

    public const SECONDS = 60;

    private const TOO_OLD = 'export old';

    private const FOLDER = '~^/tmp/coresmith-export\.[A-Za-z0-9]{10}$~D';

    private const WRITE = <<<'BASH'
        umask 077
        cap=$1 seconds=$2 kind=$3
        shift 3
        IFS= read -r secret
        case "$kind" in
          postgres) case "$(psql --help=commands 2>/dev/null)" in *'\restrict'*) ;; *) echo "export old"; exit 1 ;; esac ;;
        esac
        find /tmp -maxdepth 1 -name 'coresmith-export.*' -mmin +60 -exec rm -rf {} + 2>/dev/null
        work=$(mktemp -d /tmp/coresmith-export.XXXXXXXXXX) || exit 1
        trap 'rm -f "$work/secret"' EXIT
        setsid bash -c 'sleep 900; rm -rf "$1"' sweep "$work" > /dev/null 2>&1 < /dev/null &
        printf '%s' "$secret" | base64 -d > "$work/secret"
        chmod 711 "$work" && chown nobody "$work/secret"
        runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent LC_ALL=C.UTF-8 SECRET="$work/secret" \
          timeout -s INT -k 3 "$seconds" bash -c 'ulimit -v 524288; exec env "${@//@secret@/$SECRET}"' sql "$@" 2> "$work/said" | head -c "$cap" > "$work/rows.csv"
        codes=("${PIPESTATUS[@]}")
        code=${codes[0]} bytes=$(wc -c < "$work/rows.csv")
        [ "${codes[1]}" -eq 0 ] || { code=1; echo 'The disk of the server is full.' > "$work/said"; }
        echo "export $code $bytes $work"
        head -c 4000 "$work/said"
        BASH;

    public function __construct(private readonly DataQueries $queries, private readonly PostgresDriver $postgres, private readonly MysqlDriver $mysql) {}

    /**
     * @return array{folder: string, bytes: int}|SqlAnswer
     */
    public function write(SSHConnection $connection, ManagedDatabase $database, DataTable $table, RowsAsked $asked): array|SqlAnswer
    {
        $postgres = $database->type === DatabaseType::Postgresql;
        $name = SafeName::assertDatabaseIdentifier((string) $database->name);
        $user = SafeName::assertDatabaseIdentifier((string) $database->db_user);
        $port = (int) $database->port;
        $milliseconds = self::SECONDS * 1000;
        $mark = Str::random(12);

        [$secret, $arguments] = $postgres ? [
            $this->postgres->passfile($name, $user, $port, (string) $database->db_password),
            ['PGPASSFILE=@secret@', 'PGCONNECT_TIMEOUT=5', 'PGCLIENTENCODING=UTF8', "PGOPTIONS=-c statement_timeout={$milliseconds} -c default_transaction_read_only=on", 'psql', '-Xq', '-v', 'ON_ERROR_STOP=1', '-h', '127.0.0.1', '-p', (string) $port, '-U', $user, '-d', $name, '-c', "\\restrict {$mark}", '-f', '-'],
        ] : [
            $this->mysql->credentials($user, (string) $database->db_password),
            ['mysql', '--defaults-file=@secret@', '--no-auto-rehash', '--default-character-set=utf8mb4', '--connect-timeout=5', '--binary-mode', '--local-infile=0', '--quick', '--batch', '--raw', '--skip-column-names', $name],
        ];

        $output = $connection->executeWithInput(
            'bash ' . implode(' ', array_map(escapeshellarg(...), ['-c', self::WRITE, 'export', (string) self::BYTES, (string) self::SECONDS, $postgres ? 'postgres' : 'mysql', ...$arguments])),
            base64_encode($secret) . "\n" . $this->queries->export($database->type, $table, $asked, self::ROWS) . "\n",
            self::SECONDS + 30,
            sudo: true,
        )->output;

        if (str_contains($output, self::TOO_OLD)) {
            return new SqlAnswer(trouble: SqlAnswer::TOO_OLD);
        }

        if (preg_match('/^export (\d+) (\d+) (\S+)$/m', $output, $wrote) !== 1 || preg_match(self::FOLDER, $wrote[3]) !== 1) {
            throw new SSHCommandFailedException($output, 1);
        }

        [, $code, $bytes, $folder] = $wrote;
        $said = trim(mb_scrub(substr($output, strpos($output, $wrote[0]) + strlen($wrote[0]))));
        $trouble = match (true) {
            (int) $bytes >= self::BYTES, (int) $code === 124, str_contains($said, 'statement timeout') => SqlAnswer::TOO_MUCH,
            (int) $code === 0 => null,
            default => SqlAnswer::REFUSED,
        };

        if ($trouble !== null) {
            $this->clean($connection, $folder);

            return new SqlAnswer(trouble: $trouble, error: $said === '' ? null : $said);
        }

        return ['folder' => $folder, 'bytes' => (int) $bytes];
    }

    /**
     * @param  Closure(string): void  $send
     */
    public function send(SSHConnection $connection, string $folder, int $bytes, Closure $send): void
    {
        for ($block = 0; $block * self::BLOCK_BYTES < $bytes && connection_aborted() === 0; $block++) {
            $send($connection->execute('dd if=' . escapeshellarg("{$folder}/rows.csv") . ' bs=' . self::BLOCK_BYTES . " skip={$block} count=1 2>/dev/null", sudo: true)->throw()->output);
        }
    }

    public function clean(SSHConnection $connection, string $folder): void
    {
        $connection->execute('rm -rf ' . escapeshellarg($folder), sudo: true);
    }
}
