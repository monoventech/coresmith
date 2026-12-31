<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Pool;

use App\Exceptions\PoolRefused;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Services\Database\PostgresDriver;
use App\Services\Database\PostgresRepository;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;

final class PoolServer
{
    public const SECONDS = 600;

    private const LOOK_SECONDS = 20;

    private const SAYS = 'coresmith-pool:';

    private const BEGIN = <<<'BASH'
        set -u
        cd /
        export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
        home=/etc/coresmith-pooler; unit=coresmith-pooler; file=/etc/systemd/system/coresmith-pooler.service
        say() { echo "coresmith-pool: $*"; }
        outdated() { case "$(readlink "/proc/$(systemctl show -p MainPID --value "$unit" 2> /dev/null)/exe" 2> /dev/null)" in *' (deleted)') return 0 ;; esac; return 1; }

        BASH;

    private const INSTALL = <<<'BASH'
        install() {
            if command -v pgbouncer > /dev/null; then
                [ ! -f /etc/yum.repos.d/coresmith-pgbouncer.repo ] || grep -q '^skip_if_unavailable' /etc/yum.repos.d/coresmith-pgbouncer.repo || sed -i '/^enabled=1$/a skip_if_unavailable=1' /etc/yum.repos.d/coresmith-pgbouncer.repo
                [ "$upkeep" = 0 ] || ! command -v dnf > /dev/null || dnf upgrade -y pgbouncer > /dev/null 2>&1
                return 0
            fi
            systemctl mask pgbouncer.service pgbouncer.socket > /dev/null 2>&1
            if command -v apt-get > /dev/null; then
                repository
                packages pgbouncer || exit 3
                return 0
            fi
            . /etc/os-release
            local arch key system log
            arch=$(uname -m); key=PGDG-RPM-GPG-KEY; [ "$arch" != aarch64 ] || key=$key-AARCH64
            case "$ID" in
                fedora) system= ;;
                amzn) system=amzn/amzn-$VERSION_ID; key=$key-AMAZONLINUX ;;
                *) system=redhat/rhel-${VERSION_ID%%.*}; key=$key-RHEL ;;
            esac
            [ -z "$system" ] || printf '[coresmith-pgbouncer]\nname=PgBouncer from the repository of PostgreSQL\nbaseurl=https://download.postgresql.org/pub/repos/yum/common/%s-%s\nenabled=1\nskip_if_unavailable=1\ngpgcheck=1\ngpgkey=https://download.postgresql.org/pub/repos/yum/keys/%s\nincludepkgs=pgbouncer\n' "$system" "$arch" "$key" > /etc/yum.repos.d/coresmith-pgbouncer.repo
            log=$(mktemp)
            dnf install -y --setopt=install_weak_deps=False pgbouncer > "$log" 2>&1 || { tail -n 25 "$log"; say "install $(grep -m 1 '^Error' "$log")"; rm -f "$log"; exit 3; }
            rm -f "$log"
        }

        BASH;

    private const SETUP = <<<'BASH'
        port=$1; upkeep=$2; shift 2
        ask() { sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' psql -X -At -q -v ON_ERROR_STOP=1 "$@"; }
        install
        systemctl is-active --quiet "$unit" || [ -z "$(ss -Hltn "sport = :$port")" ] || { say port; exit 3; }
        install_folder() { mkdir -p "$home" && chown root:postgres "$home" && chmod 750 "$home"; }
        install_folder || exit 1
        changed=0
        put() { chown root:"$2" "$1.next" && chmod "$3" "$1.next" || exit 1; if cmp -s "$1.next" "$1"; then rm -f "$1.next"; else mv -f "$1.next" "$1"; changed=1; fi; }
        secret=$(sed -n 's/^"coresmith_pooler" "\([0-9a-f]\{48\}\)"$/\1/p' "$home/users" 2> /dev/null)
        [ -n "$secret" ] || secret=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
        said=$(ask 2>&1 <<SQL
        SET log_statement = 'none'; SET log_min_duration_statement = -1; SET log_min_error_statement = 'panic';
        DO \$\$ BEGIN
            IF to_regrole('coresmith_pooler') IS NULL THEN CREATE ROLE coresmith_pooler; COMMENT ON ROLE coresmith_pooler IS 'Coresmith connection pooling';
            ELSIF shobj_description(to_regrole('coresmith_pooler'), 'pg_authid') IS DISTINCT FROM 'Coresmith connection pooling' THEN RAISE EXCEPTION 'someone else has a role called coresmith_pooler'; END IF;
        END \$\$;
        ALTER ROLE coresmith_pooler WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOINHERIT CONNECTION LIMIT 5 PASSWORD '$secret';
        CREATE SCHEMA IF NOT EXISTS coresmith_pooler AUTHORIZATION postgres;
        CREATE OR REPLACE FUNCTION coresmith_pooler.password_of(wanted text) RETURNS TABLE (usename name, passwd text) LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp
            AS \$\$ SELECT rolname, rolpassword FROM pg_catalog.pg_authid WHERE rolname = wanted AND rolcanlogin AND NOT rolsuper AND NOT rolreplication AND (rolvaliduntil IS NULL OR rolvaliduntil > now()) \$\$;
        REVOKE ALL ON SCHEMA coresmith_pooler FROM PUBLIC; REVOKE ALL ON FUNCTION coresmith_pooler.password_of(text) FROM PUBLIC;
        GRANT CONNECT ON DATABASE postgres TO coresmith_pooler; GRANT USAGE ON SCHEMA coresmith_pooler TO coresmith_pooler; GRANT EXECUTE ON FUNCTION coresmith_pooler.password_of(text) TO coresmith_pooler;
        SQL
        ) || { say "refused $(printf '%s\n' "$said" | grep -m 1 'ERROR:')"; exit 3; }
        printf '"coresmith_pooler" "%s"\n' "$secret" > "$home/users.next"; put "$home/users" postgres 640
        IFS='|' read -r tls cert key data <<< "$(ask -c "SELECT current_setting('ssl'), current_setting('ssl_cert_file'), current_setting('ssl_key_file'), current_setting('data_directory')")"
        case "$cert" in /*) ;; *) cert=$data/$cert ;; esac
        case "$key" in /*) ;; *) key=$data/$key ;; esac
        [ "$tls" = on ] && sudo -u postgres test -r "$cert" && sudo -u postgres test -r "$key" || tls=off
        {
            echo '[databases]'
            for pool in "$@"; do
                read -r name engine mode size <<< "$pool"
                printf '%s = host=127.0.0.1 port=%s dbname=%s pool_mode=%s pool_size=%s max_db_connections=%s\n' "$name" "$engine" "$name" "$mode" "$size" "$size"
            done
            printf 'coresmith-lookup = host=127.0.0.1 port=%s dbname=postgres pool_size=2\n\n[pgbouncer]\n' "$engine"
            printf '%s\n' 'listen_addr = 127.0.0.1' "listen_port = $port" "unix_socket_dir = /run/$unit" 'auth_type = md5' "auth_file = $home/users" 'auth_user = coresmith_pooler' 'auth_dbname = coresmith-lookup' 'auth_query = SELECT usename, passwd FROM coresmith_pooler.password_of($1)' 'max_client_conn = 2000' 'max_prepared_statements = 200' 'server_tls_sslmode = disable' 'server_idle_timeout = 300' 'server_login_retry = 1' 'ignore_startup_parameters = extra_float_digits' 'log_connections = 0' 'log_disconnections = 0'
            [ "$tls" != on ] || printf '%s\n' 'client_tls_sslmode = allow' "client_tls_cert_file = $cert" "client_tls_key_file = $key"
        } > "$home/pooler.ini.next"; put "$home/pooler.ini" postgres 640
        settings=$changed; changed=0
        printf '%s\n' '[Unit]' 'Description=Coresmith database pooler' 'After=network.target postgresql.service' 'StartLimitIntervalSec=0' '' '[Service]' 'Type=notify' 'User=postgres' "RuntimeDirectory=$unit" "ExecStart=$(command -v pgbouncer) $home/pooler.ini" 'ExecReload=/bin/kill -HUP $MAINPID' 'KillSignal=SIGQUIT' 'TimeoutStopSec=10' 'Restart=always' 'RestartSec=2' 'LimitNOFILE=16384' '' '[Install]' 'WantedBy=multi-user.target' > "$file.next"; put "$file" root 644
        began=$(date +%s)
        if [ "$changed" = 1 ] || outdated || ! systemctl is-active --quiet "$unit"; then
            systemctl daemon-reload; systemctl reset-failed "$unit" 2> /dev/null; systemctl enable --quiet "$unit"; systemctl restart "$unit"
        elif [ "$settings" = 1 ]; then
            systemctl reload "$unit"
        fi
        for try in 1 2 3 4 5 6 7 8 9 10; do pg_isready -q -h 127.0.0.1 -p "$port" -t 2 && exit 0; sleep 1; done
        say "down $(journalctl -u "$unit" --since "@$began" -o cat 2> /dev/null | grep -m 1 -iE 'fatal|error|could not|cannot')"
        exit 3
        BASH;

    private const REMOVE = <<<'BASH'
        systemctl disable --now "$unit" 2> /dev/null
        rm -rf "$home" "$file"; systemctl daemon-reload
        sudo -u postgres psql -X -q -c 'DROP SCHEMA IF EXISTS coresmith_pooler CASCADE' -c 'DROP OWNED BY coresmith_pooler' -c 'DROP ROLE IF EXISTS coresmith_pooler' > /dev/null 2>&1 || true
        BASH;

    private const SIGN_IN = <<<'BASH'
        umask 077; pass=$(mktemp) || exit 1; trap 'rm -f "$pass"' EXIT; cat > "$pass"
        [ "$(PGPASSFILE="$pass" PGCONNECT_TIMEOUT=10 psql -XAt -h 127.0.0.1 -p "$1" -U "$2" -d "$3" -c 'SELECT 1' 2>&1)" = 1 ]
        BASH;

    private const READY = <<<'BASH'
        if pg_isready -q -h 127.0.0.1 -p "$1" -t 5; then say up; else say stopped; fi
        BASH;

    private const LOOK = "if outdated; then say outdated; fi\n" . self::READY;

    private const RESTART = "systemctl restart \"\$unit\"\n" . self::READY;

    private const NUMBERS = "runuser -u postgres -- psql -h /run/coresmith-pooler -p %d -U pgbouncer -d pgbouncer -XAt -c 'SHOW POOLS'";

    public function __construct(private readonly PostgresDriver $postgres) {}

    /**
     * @param  list<DatabasePool>  $pools
     */
    public function keep(SSHConnection $connection, array $pools, bool $upkeep = false): void
    {
        $listed = array_map(fn(DatabasePool $pool): string => implode(' ', [
            SafeName::assertDatabaseIdentifier((string) $pool->database->name), (string) (int) $pool->database->port, $pool->mode->value, (string) $pool->size,
        ]), $pools);
        $result = $this->run($connection, PostgresRepository::FUNCTIONS . self::INSTALL . self::SETUP, self::SECONDS, (string) DatabasePool::PORT, $upkeep ? '1' : '0', ...$listed);

        if (!$result->successful()) {
            throw new PoolRefused($this->reason($connection, $result->output));
        }
    }

    public function letsIn(SSHConnection $connection, ManagedDatabase $database): bool
    {
        return $connection->executeWithInput(
            'bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::SIGN_IN, 'pool', (string) DatabasePool::PORT, (string) $database->db_user, (string) $database->name])),
            $this->postgres->passfile((string) $database->name, (string) $database->db_user, DatabasePool::PORT, (string) $database->db_password),
        )->successful();
    }

    public function runs(SSHConnection $connection): ?bool
    {
        $output = $connection->execute($this->script(self::LOOK, (string) DatabasePool::PORT), sudo: true, timeout: self::LOOK_SECONDS, record: false)->output;

        if (str_contains($output, self::SAYS . ' outdated')) {
            $output = $this->run($connection, self::RESTART, self::LOOK_SECONDS, (string) DatabasePool::PORT)->output;
        }

        return match (true) {
            str_contains($output, self::SAYS . ' up') => true,
            str_contains($output, self::SAYS . ' stopped') => false,
            default => null,
        };
    }

    public function remove(SSHConnection $connection): void
    {
        $this->run($connection, self::REMOVE, self::SECONDS)->throw();
    }

    /**
     * @return array<string, array{clients: int, waiting: int, busy: int, open: int}>
     */
    public function numbers(SSHConnection $connection): array
    {
        $numbers = [];

        foreach (explode("\n", trim($connection->execute(sprintf(self::NUMBERS, DatabasePool::PORT), sudo: true)->output)) as $line) {
            $cells = explode('|', $line);

            if (count($cells) < 10 || !ctype_digit($cells[2])) {
                continue;
            }

            $before = $numbers[$cells[0]] ?? ['clients' => 0, 'waiting' => 0, 'busy' => 0, 'open' => 0];
            $numbers[$cells[0]] = ['clients' => $before['clients'] + (int) $cells[2], 'waiting' => $before['waiting'] + (int) $cells[3], 'busy' => $before['busy'] + (int) $cells[6], 'open' => $before['open'] + (int) $cells[6] + (int) $cells[9] + (int) $cells[10]];
        }

        return $numbers;
    }

    private function run(SSHConnection $connection, string $script, int $seconds, string ...$arguments): SSHResult
    {
        return $connection->execute($this->script($script, ...$arguments), sudo: true, timeout: $seconds);
    }

    private function script(string $script, string ...$arguments): string
    {
        return 'bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::BEGIN . $script, 'pool', ...$arguments]));
    }

    private function reason(SSHConnection $connection, string $output): string
    {
        $server = $connection->server()->name;
        preg_match('/^' . self::SAYS . ' (\w+) ?(.*)$/m', $output, $said);
        $why = trim($said[2] ?? '') === '' ? '' : ' It said: ' . trim($said[2]);

        return match ($said[1] ?? null) {
            'install' => "The package couldn't be installed on {$server}.{$why}",
            'port' => "Something else on {$server} already uses port " . DatabasePool::PORT . '. Stop it, or move it to another port, then try again.',
            'refused' => "PostgreSQL on {$server} refused the setup.{$why}",
            'down' => "The pool didn't start on {$server}.{$why}",
            default => "Coresmith couldn't set it up on {$server}. Check the server is online, then try again.",
        };
    }
}
