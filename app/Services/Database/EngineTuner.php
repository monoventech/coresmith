<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Models\DatabaseEngine;
use App\Models\Server;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Str;

final class EngineTuner
{
    public const SECONDS = 300;

    private const BUSY_SECONDS = 20;

    private const SAYS = 'coresmith-engine:';

    private const START = <<<'BASH'
        set -u
        cd /
        mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$(dirname "$1")/.load.lock"; { flock -w "$2" 9 && flock -w "$2" 8; } || { echo 'coresmith-engine: busy'; exit 76; }
        down() { systemctl list-units --state=failed,auto-restart --plain --no-legend "${units[@]}" | cut -d ' ' -f 1; }
        failed() { local one; for one in $(down); do case " $before " in *" $one "*) ;; *) return 0 ;; esac; done; return 1; }
        restart() { systemctl reset-failed "${units[@]}" 2>/dev/null; systemctl restart "$1"; }
        back() { for try in $(seq 60); do [ "$(ask "$1" 2>/dev/null)" = "$2" ] && return 0; ! failed || return 1; sleep 1; done; return 1; }
        BASH;

    private const POSTGRES = <<<'BASH'
        now=$3; taken=$4; units=('postgresql*'); shift 4
        psql() { sudo -u postgres psql -XAtq -v ON_ERROR_STOP=1 "$@"; }
        ask() { psql -c "$1"; }
        conf="$(ask 'SHOW data_directory')/postgresql.auto.conf" && cp -p "$conf" "$conf.coresmith" || exit 1
        undo() { cat "$conf.coresmith" > "$conf"; rm -f "$conf.coresmith"; }
        psql "$@" || { undo; exit 1; }
        [ "$now" = 1 ] || { rm -f "$conf.coresmith"; exit 0; }
        began=$(date +%s); before=$(down | tr '\n' ' ')
        restart postgresql
        if back "$taken" t; then rm -f "$conf.coresmith"; exit 0; fi
        echo "coresmith-engine: $(journalctl -u 'postgresql*' --since "@$began" -o cat 2>/dev/null | grep -m 1 -o 'FATAL:.*' || echo refused)"
        undo; restart postgresql; back 'SELECT true' t || echo 'coresmith-engine: down'
        exit 3
        BASH;

    private const MYSQL = <<<'BASH'
        now=$3; taken=$4; file=$5; unit=$6; new=$7; live=$8; units=('mysql*' 'mariadb*')
        ask() { mysql --protocol=socket -NBe "$1"; }
        rm -f "$file.coresmith"; [ ! -f "$file" ] || cp -p "$file" "$file.coresmith" || exit 1
        undo() { if [ -f "$file.coresmith" ]; then cat "$file.coresmith" > "$file"; rm -f "$file.coresmith"; else rm -f "$file"; fi; }
        printf '%s' "$new" > "$file" && chmod 644 "$file" || { undo; exit 1; }
        [ "$now" = 1 ] || { rm -f "$file.coresmith"; exit 0; }
        case "$(ask 'SELECT VERSION()')" in
            *[Mm]aria*) ;;
            '') undo; exit 1 ;;
            *) ask "$live" || { undo; exit 1; }; rm -f "$file.coresmith"; exit 0 ;;
        esac
        began=$(date +%s); before=$(down | tr '\n' ' ')
        restart "$unit"
        if back "$taken" 1; then rm -f "$file.coresmith"; exit 0; fi
        echo "coresmith-engine: $(journalctl -u "$unit" -u mariadb --since "@$began" -o cat 2>/dev/null | grep -m 1 -o '\[ERROR\].*' || echo refused)"
        undo; restart "$unit"; back 'SELECT 1' 1 || echo 'coresmith-engine: down'
        exit 3
        BASH;

    private const BEGIN = <<<'BASH'
        cd /; kind=$1; unit=$2; mkdir -p "$(dirname "$3")"; exec 9>"$3"; flock -w 5 9 || { echo 'coresmith-engine: busy'; exit 76; }
        units=('postgresql*'); [ "$kind" != mysql ] || units=('mysql*' 'mariadb*')
        up() { if [ "$kind" = mysql ]; then mysqladmin --protocol=socket --connect-timeout=3 ping >/dev/null 2>&1; else pg_isready -q -t 3; fi; }
        stuck() { [ -n "$(systemctl list-units --state=failed,auto-restart --plain --no-legend "${units[@]}")" ] || systemctl show -p NRestarts --value "${units[@]}" 2>/dev/null | grep -q '^[1-9]'; }
        began=$(date +%s); since=$(date -u +%FT%T)
        systemctl reset-failed "${units[@]}" 2>/dev/null; [ "$kind" != mysql ] || systemctl enable --quiet "$unit" 2>/dev/null; systemctl start --no-block "$unit"
        left=60
        while [ $left -gt 0 ]; do up && exit 0; if stuck && [ $left -gt 4 ]; then left=4; fi; left=$((left - 1)); sleep 1; done
        stuck || { echo 'coresmith-engine: starting'; exit 4; }
        said=$(journalctl "${units[@]/#/--unit=}" --since "@$began" -o cat 2>/dev/null | grep -m 1 -oE '(FATAL:|\[ERROR\]).*')
        [ -n "$said" ] || [ "$kind" != mysql ] || said=$(tail -q -n 300 /var/log/mysql/error.log /var/log/mysqld.log /var/log/mysql/mysqld.log 2>/dev/null | awk -v since="$since" '$1 >= since' | grep -m 1 -oE '\[ERROR\].*')
        echo "coresmith-engine: ${said:-refused}"
        exit 3
        BASH;

    public function __construct(private readonly PostgresDriver $postgres, private readonly MysqlDriver $mysql) {}

    public function start(SSHConnection $connection, DatabaseType $type): void
    {
        $server = $connection->server();
        $unit = $type === DatabaseType::Postgresql ? 'postgresql' : MysqlDriver::unit($server->os_name);
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::BEGIN, 'engine', $type->value, $unit, DatabaseManager::LOCK])), sudo: true, timeout: self::SECONDS);

        if ($result->successful()) {
            return;
        }

        $engine = DatabaseEngine::nameOn($server, $type);

        if (str_contains($result->output, self::SAYS . ' busy')) {
            throw new EngineSettingsRefused("A backup, a restore or a version change is still running on {$server->name}. Try again in a few minutes.");
        }

        if (str_contains($result->output, self::SAYS . ' starting')) {
            throw new EngineSettingsRefused("{$engine} is still starting on {$server->name}. After a crash, that can take a few minutes for a big database.");
        }

        $said = $this->said($result->output);

        throw new EngineSettingsRefused("{$engine} didn't start on {$server->name}." . ($said === '' ? ' Read its log to see why.' : $said));
    }

    public function apply(SSHConnection $connection, DatabaseType $type, EngineSettings $settings, int $serverMb): void
    {
        $this->write($connection, $type, $settings, $serverMb, true);
    }

    public function prepare(SSHConnection $connection, DatabaseType $type, EngineSettings $settings, int $serverMb): void
    {
        $this->write($connection, $type, $settings, $serverMb, false);
    }

    /**
     * @param  list<string>  $arguments
     */
    public function set(SSHConnection $connection, array $arguments, string $taken, bool $restart): void
    {
        $this->run($connection, DatabaseType::Postgresql, 'while it keeps its log', [
            self::START . "\n" . self::POSTGRES, 'engine', DatabaseManager::LOCK, (string) self::BUSY_SECONDS, $restart ? '1' : '0', $taken,
            ...$arguments,
            ...($restart ? [] : ['-c', 'SELECT pg_reload_conf();']),
        ]);
    }

    public function record(SSHConnection $connection, string $file, string $settings, string $taken, bool $restart): void
    {
        $this->run($connection, DatabaseType::Mysql, 'while it keeps its log', [
            self::START . "\n" . self::MYSQL, 'engine', DatabaseManager::LOCK, (string) self::BUSY_SECONDS, $restart ? '1' : '0', $taken, $file, MysqlDriver::unit($connection->server()->os_name), $settings, '',
        ]);
    }

    private function write(SSHConnection $connection, DatabaseType $type, EngineSettings $settings, int $serverMb, bool $now): void
    {
        $arguments = $type === DatabaseType::Postgresql
            ? [self::START . "\n" . self::POSTGRES, 'engine', DatabaseManager::LOCK, (string) self::BUSY_SECONDS, $now ? '1' : '0', $this->postgres->runsWith($settings), ...$this->postgres->tune($settings->postgres($serverMb), $this->libraries($connection))]
            : [self::START . "\n" . self::MYSQL, 'engine', DatabaseManager::LOCK, (string) self::BUSY_SECONDS, $now ? '1' : '0', $this->mysql->runsWith($settings), ...$this->mysql->tune($settings, $connection->server()->os_name)];

        $this->run($connection, $type, "with {$settings->memoryMb} MB and {$settings->connections} connections", $arguments);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(SSHConnection $connection, DatabaseType $type, string $with, array $arguments): void
    {
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), $arguments)), sudo: true, timeout: self::SECONDS);

        if ($result->successful()) {
            return;
        }

        if (str_contains($result->output, self::SAYS . ' busy')) {
            throw new EngineBusy;
        }

        throw new EngineSettingsRefused($this->reason($result->output, $type, $with, $connection->server()));
    }

    /**
     * @return list<string>
     */
    private function libraries(SSHConnection $connection): array
    {
        $output = $connection->execute($this->postgres->reader() . ' -Atc ' . escapeshellarg("SELECT 'loads ' || (SELECT count(*) FROM pg_available_extensions WHERE name = 'pg_stat_statements') || ' ' || current_setting('shared_preload_libraries')"), sudo: true)->throw()->output;
        $loaded = preg_match('/^loads (\d+) (.*)$/m', $output, $read) === 1 ? $read[2] : throw new EngineSettingsRefused("Coresmith couldn't read what PostgreSQL loads on {$connection->server()->name}, so nothing changed. Try again.");

        return array_values(array_unique(array_filter([
            ...array_map(fn(string $library): string => trim($library, " \r\""), explode(',', $loaded)),
            $read[1] === '1' ? 'pg_stat_statements' : '',
        ])));
    }

    private function said(string $output): string
    {
        return preg_match('/^' . self::SAYS . ' (?:FATAL:|\[ERROR\]) *(?:\[[\w-]+\] +)*(.+)$/m', $output, $match) === 1 ? ' It said: ' . Str::limit(trim($match[1]), 200) : '';
    }

    private function reason(string $output, DatabaseType $type, string $with, Server $on): string
    {
        $server = (string) $on->name;
        $engine = DatabaseEngine::nameOn($on, $type);
        $said = $this->said($output);

        if (str_contains($output, self::SAYS . ' down')) {
            return "{$engine} didn't start again on {$server}, with the new settings or the old ones, so its databases are down. Check its log on {$server}.{$said}";
        }

        return str_contains($output, self::SAYS)
            ? "{$engine} didn't start {$with}, so Coresmith put the old settings back.{$said}"
            : "Coresmith couldn't change {$engine} on {$server}, so nothing changed. " . Str::limit(trim($output), 200);
    }
}
