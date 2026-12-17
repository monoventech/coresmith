<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Exceptions\EngineBusy;
use App\Exceptions\EngineUpgradeRefused;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;

final class PostgresUpgrade
{
    public const INSTALL_SECONDS = 900;

    public const UPGRADE_SECONDS = 2400;

    public const SWITCH_SECONDS = 180;

    public const SPARE_BYTES = 1073741824;

    private const BUSY_SECONDS = 20;

    private const SAYS = 'coresmith-upgrade:';

    private const START = <<<'BASH'
        set -u
        cd /
        export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
        say() { echo "coresmith-upgrade: $*"; }
        ask() { sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' psql -X -At -v ON_ERROR_STOP=1 "$@"; }
        locks() { mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$2"; { flock -w "$3" 9 && flock -w "$3" 8; } || { say busy; exit 76; }; }

        BASH;

    private const CLUSTERS = <<<'BASH'
        at() { pg_lsclusters -h | awk -v port="$1" '$3 == port { print $1, $2 }'; }
        has() { pg_lsclusters -h | awk -v one="$1 main" '$1 " " $2 == one' | grep -q .; }
        ours() { [ -f "/etc/postgresql/$1/main/coresmith" ]; }
        drop() { systemctl stop "postgresql@$1-main" 2>/dev/null; pg_dropcluster "$1" main; }
        boots() { sed -i "s/^[a-z]*\$/$2/" "/etc/postgresql/$1/main/start.conf"; }

        BASH;

    private const PREPARE = <<<'BASH'
        old=$1; new=$2; spare=$3; share=$4
        [ "$(at 5432)" = "$old main" ] || { say elsewhere; exit 3; }
        if has "$new" && ! ours "$new"; then say taken; exit 3; fi
        data=$(pg_lsclusters -h "$old" main | awk '{ print $6 }')
        need=$(du -sb "$data" | cut -f 1)
        room=$(df -P -B1 "$data" | awk -v share="$share" 'NR == 2 { r = int(($3 + $4) * share / 100) - $3; printf "%.0f\n", (r > 0 ? r : 0) }')
        [ "$room" -gt $((need + spare)) ] || { say "room $((need + spare)) $room"; exit 3; }
        repository
        wanted=
        for base in $(ask -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn"); do wanted="$wanted $(ask -d "$base" -c 'SELECT extname FROM pg_extension')"; done
        packages="postgresql-$new"
        case "$wanted" in *vector*) packages="$packages postgresql-$new-pgvector" ;; esac
        case "$wanted" in *postgis*) packages="$packages postgresql-$new-postgis-3" ;; esac
        packages $packages || exit 3
        if has "$new"; then touch "/etc/postgresql/$new/main/coresmith"; systemctl stop "postgresql@$new-main"; fi
        missing=
        for one in $(printf '%s\n' $wanted | sort -u); do [ -f "/usr/share/postgresql/$new/extension/$one.control" ] || missing="$missing $one"; done
        [ -z "$missing" ] || { say "missing$missing"; exit 3; }
        BASH;

    private const UPGRADE = <<<'BASH'
        old=$1; new=$2; locks "$3" "$4" "$5"
        [ "$(at 5432)" = "$old main" ] || { say elsewhere; exit 3; }
        if has "$new"; then ours "$new" || { say taken; exit 3; }; drop "$new"; fi
        log=$(mktemp)
        trap 'rm -f "$log"' EXIT
        if ! pg_upgradecluster -m upgrade -v "$new" "$old" main > "$log" 2>&1; then
            tail -n 40 "$log"
            [ "$(at 5432)" = "$old main" ] && boots "$old" auto && systemctl daemon-reload && systemctl start "postgresql@$old-main"
            for try in $(seq 30); do pg_isready -q && break; sleep 1; done
            pg_isready -q || say down
            say "refused $(grep -m 1 -iE '^(fatal|failure|error)' "$log")"
            exit 3
        fi
        touch "/etc/postgresql/$new/main/coresmith"
        for base in $(ask -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn"); do
            planted=$(ask -d "$base" -c "$6" 2> /dev/null) && [ -z "$planted" ] || continue
            for one in $(ask -d "$base" -c 'SELECT quote_ident(e.extname) FROM pg_extension e JOIN pg_available_extensions a ON a.name = e.extname WHERE e.extversion <> a.default_version'); do ask -d "$base" -c "ALTER EXTENSION $one UPDATE" > /dev/null 2>&1; done
        done
        say "done $(ask -d postgres -c "SELECT split_part(current_setting('server_version'), ' ', 1)")"
        BASH;

    private const GO_BACK = <<<'BASH'
        now=$1; back=$2; locks "$3" "$4" "$5"
        [ "$(at 5432)" = "$now main" ] && has "$back" || { say elsewhere; exit 3; }
        free=5433
        while pg_lsclusters -h | awk '{ print $3 }' | grep -qx "$free" || ss -Hltn "sport = :$free" | grep -q .; do free=$((free + 1)); done
        systemctl stop "postgresql@$now-main" && pg_conftool "$now" main set port "$free" && pg_conftool "$back" main set port 5432 && boots "$now" manual && boots "$back" auto && systemctl daemon-reload && systemctl start "postgresql@$back-main"
        for try in $(seq 30); do pg_isready -q && { say "done $(ask -d postgres -c "SELECT split_part(current_setting('server_version'), ' ', 1)")"; exit 0; }; sleep 1; done
        systemctl stop "postgresql@$back-main"
        pg_conftool "$back" main set port "$free" && pg_conftool "$now" main set port 5432 && boots "$back" manual && boots "$now" auto && systemctl daemon-reload && systemctl start "postgresql@$now-main"
        for try in $(seq 30); do pg_isready -q && break; sleep 1; done
        pg_isready -q || say down
        say "refused $(journalctl -u "postgresql@$back-main" -n 20 -o cat 2>/dev/null | grep -m 1 -o 'FATAL:.*')"
        exit 3
        BASH;

    private const FORGET = <<<'BASH'
        old=$1
        [ "$(at 5432)" != "$old main" ] || { say elsewhere; exit 3; }
        ! has "$old" || drop "$old"
        BASH;

    public function prepare(SSHConnection $connection, int $from, int $to): void
    {
        $this->run($connection, PostgresRepository::FUNCTIONS . self::PREPARE, PostgresRepository::RED_HAT . PostgresRedHat::PREPARE, self::INSTALL_SECONDS, $to, (string) $from, (string) $to, (string) self::SPARE_BYTES, (string) DatabaseManager::DISK_LIMIT_PERCENT);
    }

    public function upgrade(SSHConnection $connection, int $from, int $to): string
    {
        return $this->version($this->run($connection, self::UPGRADE, PostgresRedHat::UPGRADE, self::UPGRADE_SECONDS, $to, (string) $from, (string) $to, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS, PostgresExtensions::SHADOWED), $to);
    }

    public function goBack(SSHConnection $connection, int $now, int $back): string
    {
        return $this->version($this->run($connection, self::GO_BACK, PostgresRedHat::GO_BACK, self::SWITCH_SECONDS, $back, (string) $now, (string) $back, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS), $back);
    }

    public function forget(SSHConnection $connection, int $old): void
    {
        $this->run($connection, self::FORGET, PostgresRepository::RED_HAT . PostgresRedHat::FORGET, self::SWITCH_SECONDS, $old, (string) $old, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS);
    }

    private function run(SSHConnection $connection, string $debian, string $redHat, int $seconds, int $to, string ...$arguments): SSHResult
    {
        $script = self::START . (PostgresVersions::redHat($connection->server()) ? PostgresRedHat::START . $redHat : self::CLUSTERS . $debian);
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), [$script, 'upgrade', ...$arguments])), sudo: true, timeout: $seconds);

        if ($result->successful()) {
            return $result;
        }

        if (preg_match('/^' . self::SAYS . ' busy$/m', $result->output) === 1) {
            throw new EngineBusy;
        }

        $down = preg_match('/^' . self::SAYS . ' down$/m', $result->output) === 1;

        throw new EngineUpgradeRefused($this->reason($result->output, $connection->server()->name, $to, $down), $down);
    }

    private function reason(string $output, string $server, int $to, bool $down): string
    {
        $said = preg_match_all('/^' . self::SAYS . ' (elsewhere|taken|room|missing|install|refused|folders|unread) ?(.*)$/m', $output, $lines, PREG_SET_ORDER) > 0 ? end($lines) : [null, '', ''];
        $detail = Str::limit(trim(preg_replace('/^(?:E|Err|FATAL|Error|fatal|error):\s*/', '', $said[2]) ?? ''), 200);

        $detail = $detail === '' ? '' : " It said: {$detail}";

        return match ($down ? 'down' : $said[1]) {
            'down' => "PostgreSQL on {$server} couldn't be changed to {$to} and didn't start again, so its databases are down. Choose Start on the database's page, or read its log on {$server}.{$detail}",
            'folders' => "PostgreSQL on {$server} keeps some of its data in other folders, and Coresmith can't move those to another version yet. Nothing changed.",
            'unread' => "PostgreSQL on {$server} didn't answer, so Coresmith left the other version's data where it is.",
            'elsewhere' => "PostgreSQL on {$server} isn't set up the way Coresmith left it, so Coresmith won't change its version.",
            'taken' => "{$server} already has a PostgreSQL {$to} that Coresmith didn't install, so Coresmith left everything as it was.",
            'room' => $this->room($said[2], $server),
            'missing' => "PostgreSQL {$to} doesn't have " . implode(', ', explode(' ', trim($said[2]))) . ', which databases here use. Nothing changed.',
            'install' => "Coresmith couldn't install PostgreSQL {$to} on {$server}, so nothing changed.{$detail}",
            default => "PostgreSQL couldn't be changed to {$to} on {$server}, so it runs the version it had.{$detail}",
        };
    }

    private function room(string $detail, string $server): string
    {
        [$need, $have] = [...array_map(intval(...), explode(' ', trim($detail))), 0, 0];

        return 'The upgrade needs ' . Formats::bytes($need) . " free on {$server}, for a second copy of the data, and " . Formats::bytes($have) . ' is free below the ' . DatabaseManager::DISK_LIMIT_PERCENT . '% where Coresmith stops. Free some space first.';
    }

    private function version(SSHResult $result, int $major): string
    {
        return preg_match('/^' . self::SAYS . ' done (\d+[\d.]*)$/m', $result->output, $done) === 1 ? $done[1] : (string) $major;
    }
}
