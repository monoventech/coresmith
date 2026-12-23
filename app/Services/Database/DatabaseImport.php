<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Exceptions\ImportFailed;
use App\Exceptions\SSHCommandFailedException;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Network\ProviderMetadata;
use App\Services\SSH\SSHConnection;

final class DatabaseImport
{
    public const SECONDS = 2400;

    private const STOPPED = 'coresmith-import: ';

    private const BRING = <<<'BASH'
        set -o pipefail
        umask 077
        secret=$1 kind=$2 done=$3 room=$4 keep=$5 ssl=$6 never=$7
        shift 7
        stop() { echo "coresmith-import: $1"; exit 1; }
        [ "$room" != 0 ] || stop full
        case "$keep" in
          mysql*) ;;
          *) case "$(psql --help=commands 2>/dev/null)" in *'\restrict'*) ;; *) stop old ;; esac ;;
        esac
        work=$(mktemp -d "$(dirname "$done")/.import.XXXXXX") || exit 1
        raw="$work/raw" sample="$work/sample" facts="$work/facts" problems="$work/problems"
        trap 'rm -rf "$work"' EXIT
        limited() { if [ -n "$room" ]; then head -c "$room"; else cat; fi; }
        filled() { [ -n "$room" ] && [ "$(wc -c < "$1")" -ge "$room" ]; }
        names=$(awk '$1 == "nameserver" { sub(/%.*/, "", $2); if ($2 ~ /^(169\.254\.|fe80:)/) near = near " " $2; else other = 1 } END { if (!other) print near }' /etc/resolv.conf 2>/dev/null)
        alone() { systemd-run --quiet --collect --wait --pipe --working-directory=/ --property=User=nobody --property=IPAddressDeny="$never" --property=IPAddressAllow="$names" --property=RuntimeMaxSec=2400 -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent LANG=C.UTF-8 "$@"; }
        outsider() { { alone "$@" 2>&1 1>&3 | cat > "$problems"; } 3>&1; }
        case "$kind" in
          link)
            outsider curl --config "$secret" --fail --silent --show-error --location --proto '=http,https' --proto-redir '=http,https' --connect-timeout 20 --speed-limit 1 --speed-time 120 --retry 2 < /dev/null | limited > "$raw" ;;
          postgres)
            dumper=$(command -v /etc/coresmith-postgresql/pg_dump || echo pg_dump)
            outsider PGPASSFILE="$secret" PGCONNECT_TIMEOUT=20 PGSSLMODE="$ssl" "$dumper" --no-owner --no-acl --no-publications --no-subscriptions "$@" < /dev/null | limited > "$raw" ;;
          mysql)
            extra=()
            help=$(mysqldump --help 2>/dev/null)
            case "$help" in *set-gtid-purged*) extra+=(--set-gtid-purged=OFF) ;; esac
            case "$help" in *column-statistics*) extra+=(--column-statistics=0) ;; esac
            outsider mysqldump --defaults-file="$secret" --single-transaction --quick --routines --triggers --no-tablespaces "${extra[@]}" "$@" < /dev/null | limited > "$raw" ;;
        esac
        code=$?
        if filled "$raw"; then stop full; fi
        [ $code -eq 0 ] || { tail -n 5 "$problems"; exit 1; }
        magic() { head -c 5 | od -An -tx1 | tr -d ' \n'; }
        unpack() { cat "$raw"; }
        case "$(magic < "$raw")" in 1f8b*) unpack() { gunzip -c "$raw"; } ;; esac
        plain() { cat; }
        unpack 2> /dev/null | head -c 400000 > "$sample"
        case "$(magic < "$sample")" in
          '') stop empty ;;
          5047444d50)
            case "$keep" in mysql*) stop other ;; esac
            restorer=$(command -v /etc/coresmith-postgresql/pg_restore || echo pg_restore)
            plain() { outsider "$restorer" --no-owner --no-acl --file=-; } ;;
          504b*|28b52ffd*|425a68*|fd377a*|1f8b*|fffe*|feff*) stop format ;;
          *)
            if grep -qi '<html\|<!doctype' < <(head -c 2000 "$sample"); then stop page; fi
            if ! LC_ALL=C grep -aEqi '^(create|insert|copy|set|drop|lock|begin|start transaction|--|/\*)' "$sample"; then stop format; fi ;;
        esac
        [ -z "$room" ] || room=$((room - $(wc -c < "$raw")))
        : > "$problems"
        unpack | plain | awk -v keep="$keep" -v told="$facts" "$FILTER" | gzip | limited > "$done"
        code=$?
        if filled "$done"; then rm -f "$done"; stop full; fi
        [ $code -eq 0 ] || { rm -f "$done"; tail -n 5 "$problems"; exit 1; }
        cat "$facts"
        echo "@@size $(wc -c < "$done")"
        BASH;

    private const POSTGRES = <<<'AWK'
        function plain(name) { gsub(/"/, "", name); return name }
        function relation(name) { sub(/ \(.*$/, "", name); sub(/ +FROM stdin;.*$/, "", name); return plain(name) }
        function orphan(name, made, home) {
            if (left == "" || !tables || (name in made) || index(name, ".") == 0) return 0
            home = name; sub(/\..*$/, "", home)
            return home != "public" && !(home in kept)
        }
        function anyone(line, at, from, size) {
            at = line ~ /^CREATE POLICY "/ ? index(line, "\" ON ") + 5 : index(line, " ON ") + 4
            if (!match(substr(line, at), / TO [^()]+( USING \(| WITH CHECK \(|;$)/)) return line
            from = at + RSTART - 1; size = RLENGTH
            match(substr(line, from, size), /( USING \(| WITH CHECK \(|;)$/)
            return substr(line, 1, from - 1) substr(line, from + RSTART - 1)
        }
        BEGIN { left = "" }
        copying { if (copying == 1) print; if ($0 == "\\.") copying = 0; next }
        skipping { if (/;[ \t\r]*$/) skipping = 0; next }
        quoted { print; if (index($0, tag)) quoted = 0; next }
        /^COPY .* FROM stdin;/ { copying = orphan(relation(substr($0, 6)), tabled) ? 2 : 1; if (copying == 1) print; next }
        /^\\(un)?restrict / { next }
        /^\\/ { next }
        /^(GRANT|REVOKE|ALTER DEFAULT PRIVILEGES|SECURITY LABEL|CREATE ROLE|ALTER ROLE|CREATE DATABASE|ALTER DATABASE|DROP DATABASE|CREATE PUBLICATION|ALTER PUBLICATION|CREATE SUBSCRIPTION|ALTER SUBSCRIPTION|COMMENT ON EXTENSION|COMMENT ON SCHEMA public|CREATE SCHEMA public|CREATE SCHEMA IF NOT EXISTS public|DROP SCHEMA IF EXISTS public|DROP SCHEMA public)( .*)?;$/ { next }
        /^(CREATE|ALTER|DROP|COMMENT ON) EVENT TRIGGER / { if (!/;[ \t\r]*$/) skipping = 1; next }
        /^ALTER .* OWNER TO .*;$/ { next }
        /^SET (transaction_timeout|default_table_access_method) .*;$/ { next }
        /^CREATE EXTENSION / {
            name = $0; sub(/^CREATE EXTENSION (IF NOT EXISTS )?"?/, "", name); sub(/[" ;].*$/, "", name)
            if (index(keep, " " name " ") == 0) { left = left " " name; next }
            wanted = wanted " " name
            home = $0; if (sub(/^.* SCHEMA /, "", home)) { sub(/[ ;].*$/, "", home); kept[plain(home)] = 1 }
        }
        /^DROP EXTENSION / { next }
        /^CREATE (UNLOGGED |FOREIGN )?TABLE / {
            name = $0; sub(/^CREATE (UNLOGGED |FOREIGN )?TABLE (IF NOT EXISTS )?/, "", name); tabled[relation(name)] = 1
            if ($2 != "FOREIGN") tables++
        }
        /^CREATE SEQUENCE / { name = $0; sub(/^CREATE SEQUENCE (IF NOT EXISTS )?/, "", name); sub(/;.*$/, "", name); counted[plain(name)] = 1 }
        /^ +SEQUENCE NAME / { name = $0; sub(/^ +SEQUENCE NAME /, "", name); counted[plain(name)] = 1 }
        /^SELECT pg_catalog\.setval\('/ { name = $0; sub(/^SELECT pg_catalog\.setval\('/, "", name); sub(/', .*$/, "", name); if (orphan(plain(name), counted)) next }
        /^CREATE POLICY / { $0 = anyone($0) }
        /(^|[ \t])(AS|DO|IS) \$[A-Za-z_0-9]*\$/ {
            match($0, /\$[A-Za-z_0-9]*\$/); tag = substr($0, RSTART, RLENGTH)
            if (!index(substr($0, RSTART + RLENGTH), tag)) quoted = 1
        }
        { print }
        END { print "@@tables " (tables + 0) > told; print "@@wanted" wanted > told; print "@@left" left > told }
        AWK;

    private const MYSQL = <<<'AWK'
        skipping { if (/;[ \t\r]*$/) skipping = 0; next }
        /^SET @@(GLOBAL|SESSION)\.(GTID_PURGED|SQL_LOG_BIN)/ || /^SET @(MYSQLDUMP_TEMP_LOG_BIN|@GLOBAL)/ { if (!/;[ \t\r]*$/) skipping = 1; next }
        /^(USE|CREATE DATABASE|DROP DATABASE|GRANT|REVOKE|CREATE USER|FLUSH) / { next }
        /^\/\*![0-9]+ (DROP|CREATE) DATABASE / || /^CREATE DATABASE / { next }
        /^\/\*M?!999999/ { next }
        /^(\/\*!|CREATE )/ { gsub(/DEFINER=`[^`]+`@`[^`]+`/, "") }
        keep == "mysql mariadb" && !/^INSERT / { gsub(/utf8mb4_0900_[a-z_]+/, "utf8mb4_unicode_ci"); gsub(/utf8mb3_uca1400_[a-z_]+|utf8mb4_uca1400_[a-z_]+/, "utf8mb4_unicode_ci") }
        keep == "mysql" && !/^INSERT / { gsub(/utf8mb4_uca1400_[a-z_]+/, "utf8mb4_0900_ai_ci"); gsub(/utf8mb3_uca1400_[a-z_]+/, "utf8mb3_general_ci") }
        keep == "mysql" && /sql_mode/ && !/^INSERT / { gsub(/,NO_AUTO_CREATE_USER/, ""); gsub(/NO_AUTO_CREATE_USER,?/, "") }
        /^CREATE TABLE / { tables++ }
        { print }
        END { print "@@tables " (tables + 0) > told }
        AWK;

    public function __construct(
        private readonly DatabaseManager $databases,
        private readonly PostgresDriver $postgres,
        private readonly MysqlDriver $mysql,
    ) {}

    /**
     * @return array{size: int, tables: int, wanted: list<string>, left: list<string>}
     */
    public function bring(SSHConnection $connection, ManagedDatabase $database, DataSource $source, string $destination): array
    {
        $postgres = $database->type === DatabaseType::Postgresql;
        $server = $connection->server();
        $folder = dirname($destination);

        $connection->execute('mkdir -p ' . escapeshellarg($folder), sudo: true)->throw();
        $secret = trim($connection->execute('mktemp', sudo: true)->throw()->output);

        try {
            $connection->uploadContent($this->secret($database->type, $source), $secret);
            $connection->execute('chown nobody ' . escapeshellarg($secret) . ' && chmod 600 ' . escapeshellarg($secret), sudo: true)->throw();

            $result = $connection->execute(implode(' ', array_map(escapeshellarg(...), [
                'env', 'FILTER=' . ($postgres ? self::POSTGRES : self::MYSQL), 'bash', '-c', self::BRING, 'import',
                $secret,
                $source->link !== null ? 'link' : ($postgres ? 'postgres' : 'mysql'),
                $destination,
                trim($connection->execute($this->databases->room($folder), sudo: true)->output),
                $postgres ? $this->extensions($connection, $database) : $this->flavour($connection),
                $source->sslMode ?? 'prefer',
                implode(' ', ProviderMetadata::RANGES),
                ...$this->arguments($database->type, $source),
            ])), sudo: true, timeout: self::SECONDS);
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($secret), sudo: true);
        }

        if ($result->failed()) {
            throw ImportFailed::because($this->reason($result->output, $database, $source, $server), new SSHCommandFailedException($result->output, $result->exitCode));
        }

        $facts = [];
        preg_match_all('/^@@(\w+)(.*)$/m', $result->output, $lines, PREG_SET_ORDER);

        foreach ($lines as $line) {
            $facts[$line[1]] = array_values(array_filter(explode(' ', trim($line[2])), fn(string $word): bool => $word !== ''));
        }

        return [
            'size' => (int) ($facts['size'][0] ?? 0),
            'tables' => (int) ($facts['tables'][0] ?? 0),
            'wanted' => $facts['wanted'] ?? [],
            'left' => array_values(array_diff($facts['left'] ?? [], ['plpgsql'])),
        ];
    }

    private function secret(DatabaseType $type, DataSource $source): string
    {
        if ($source->link !== null) {
            return 'url = "' . addcslashes($source->link, '\\"') . "\"\n";
        }

        return $type === DatabaseType::Postgresql
            ? $this->postgres->outsidePassfile($source)
            : $this->mysql->outsideCredentials($source);
    }

    /**
     * @return list<string>
     */
    private function arguments(DatabaseType $type, DataSource $source): array
    {
        return match (true) {
            $source->link !== null => [],
            $type === DatabaseType::Postgresql => ['--host', $source->host, '--port', (string) $source->port, '--username', $source->user, '--dbname', $source->name],
            default => [$source->name],
        };
    }

    private function extensions(SSHConnection $connection, ManagedDatabase $database): string
    {
        if (!$database->is_external) {
            $this->databases->installExtensions($connection);
        }

        $names = $connection->execute($this->postgres->reader() . ' -At -c ' . escapeshellarg("SELECT DISTINCT name FROM pg_available_extension_versions WHERE trusted OR name IN ('" . implode("', '", PostgresDriver::SAFE_EXTENSIONS) . "')"), sudo: true)->throw()->output;

        return ' ' . implode(' ', array_unique([...(preg_split('/\s+/', trim($names)) ?: []), ...($database->is_external ? [] : PostgresExtensions::installableOn($connection->server()))])) . ' ';
    }

    private function flavour(SSHConnection $connection): string
    {
        return str_contains(strtolower($connection->execute($this->mysql->client() . ' -NBe ' . escapeshellarg('SELECT VERSION()'), sudo: true)->throw()->output), 'mariadb') ? 'mysql mariadb' : 'mysql';
    }

    private function reason(string $output, ManagedDatabase $database, DataSource $source, Server $server): string
    {
        $engine = $database->type === DatabaseType::Postgresql ? 'PostgreSQL' : 'MySQL';
        $host = $source->host;
        $says = fn(string ...$needles): bool => (bool) array_filter($needles, fn(string $needle): bool => stripos($output, $needle) !== false);

        return match (true) {
            $says(self::STOPPED . 'full') => "There isn't room for it on {$server->name}: its disk would go past " . DatabaseManager::DISK_LIMIT_PERCENT . '%. Free some space, then try again.',
            $says(self::STOPPED . 'old') => "PostgreSQL on {$server->name} is missing a security update it needs before it can load data from outside. Install the server's package updates, then try again.",
            $says(self::STOPPED . 'empty') => 'The file at that link is empty.',
            $says(self::STOPPED . 'page') => 'That link opens a web page. Use one that downloads the dump itself.',
            $says(self::STOPPED . 'other') => "That's a PostgreSQL dump, and {$database->name} is MySQL.",
            $says(self::STOPPED . 'format') => "That file isn't a dump Coresmith can read. Use " . ($engine === 'PostgreSQL' ? ".sql, .sql.gz, or a file from pg_dump's custom format." : '.sql or .sql.gz.'),
            $says('unsupported version') => "That dump comes from a newer PostgreSQL than {$server->name} has. Export it as plain SQL with pg_dump --no-owner, then import that.",
            $says('server version mismatch') => "{$host} runs a newer PostgreSQL than {$server->name}. Export it there with pg_dump --no-owner, then import that file from a link.",
            $says('password authentication failed', 'Access denied for user', 'no password supplied') => "{$host} refused the user or password.",
            $says('could not translate host name', 'Unknown MySQL server host', 'Unknown server host', 'Could not resolve host') => "{$server->name} can't find {$host}. Check the address.",
            $says('Network is unreachable') => "{$server->name} can't reach {$host}, which may only answer over IPv6. Use the address of its connection pooler if it has one.",
            $says('no pg_hba.conf entry', 'is not allowed to connect', 'timeout expired', 'timed out', 'Connection refused', "Can't connect to", 'Failed to connect to') => "{$host} doesn't let {$server->name} in. Allow {$server->ip_address} there, then try again.",
            $says('does not exist', 'Unknown database') && $source->link === null => "{$host} has no database called {$source->name} that {$source->user} can open.",
            preg_match('/returned error: (\d{3})/', $output, $answer) === 1 => "The link answered {$answer[1]}. Check it opens without signing in.",
            default => SSHCommandFailedException::reason(new SSHCommandFailedException($output, 1)),
        };
    }
}
