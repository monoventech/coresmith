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

final class MysqlUpgrade implements EngineUpgrader
{
    public const CHECK_SECONDS = 300;

    public const UPGRADE_SECONDS = 2400;

    public const SPARE_BYTES = 1073741824;

    private const BUSY_SECONDS = 20;

    private const SAYS = 'coresmith-upgrade:';

    private const START = <<<'BASH'
        set -u
        cd /
        say() { echo "coresmith-upgrade: $*"; }
        ask() { timeout 30 mysql --protocol=socket -NB -e "$1" 2> /dev/null; }
        up() { for try in $(seq 300); do mysqladmin --protocol=socket ping > /dev/null 2>&1 && return 0; systemctl is-failed --quiet mysqld && return 1; sleep 1; done; return 1; }
        locks() { mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$2"; { flock -w "$3" 9 && flock -w "$3" 8; } || { say busy; exit 76; }; }
        version() { ask 'SELECT VERSION()' | awk -F . 'NF > 1 { print $1 * 100 + $2 }'; }
        stream() { echo "$(($1 / 100)).$(($1 % 100))"; }
        errors=/var/log/mysql/mysqld.log
        logged() { stat -c %s "$errors" 2> /dev/null || echo 0; }
        refusal() { tail -c +$(($1 + 1)) "$errors" 2> /dev/null | grep -m 1 '\[ERROR\]' | sed -E 's/^.*\[ERROR\] *(\[[^]]*\] *)*//'; }
        release() { rpm -q --qf '%{VERSION}\n' mysql-server 2> /dev/null | grep -m 1 -E '^[0-9]+\.[0-9]+'; }
        installed() { release | awk -F . '{ print $1 * 100 + $2 }'; }
        data=/var/lib/mysql kept=/var/lib/mysql-upgrade- native=/etc/my.cnf.d/zz-coresmith-native-password.cnf
        whole() {
            [ ! -L "$data" ] && ! mountpoint -q "$data" || return 1
            [ -z "$(find "$data" -mindepth 1 -maxdepth 2 \( -type l -o -type d -exec mountpoint -q {} \; \) -print -quit)" ] || return 1
            [ "$(ask "SELECT COUNT(*) FROM information_schema.FILES WHERE FILE_NAME LIKE '/%' AND FILE_TYPE <> 'TEMPORARY'")" = 0 ] || return 1
            case "$(ask 'SELECT @@innodb_log_group_home_dir')" in ./* | "$data" | "$data"/*) ;; *) return 1 ;; esac
            case "$(ask "SELECT IFNULL(@@log_bin_basename, '')")" in '' | "$data"/*) ;; *) return 1 ;; esac
        }
        log=$(mktemp)
        trap 'rm -f "$log"' EXIT

        BASH . 'packages="' . MysqlVersions::PACKAGES . "\"\n";

    private const PREPARE = <<<'BASH'
        old=$1; new=$2; spare=$3; share=$4
        [ "$(version)" = "$old" ] && [ "$(installed)" = "$old" ] || { say elsewhere; exit 3; }
        [ "$(ask 'SELECT @@datadir')" = "$data/" ] && whole || { say folders; exit 3; }
        dnf -q module list mysql 2> /dev/null | awk '$1 == "mysql" { print $2 }' | grep -qx "$(stream "$new")" || { say system; exit 3; }
        need=$(du -sb "$data" | cut -f 1)
        room=$(df -P -B1 "$data" | awk -v share="$share" 'NR == 2 { r = int(($3 + $4) * share / 100) - $3; printf "%.0f\n", (r > 0 ? r : 0) }')
        [ "$room" -gt $((need + spare)) ] || { say "room $((need + spare)) $room"; exit 3; }
        setting=$(grep -rhoiE '^[[:space:]]*(default[-_]authentication[-_]plugin|expire[-_]logs[-_]days)[[:space:]]*=' /etc/my.cnf /etc/my.cnf.d 2> /dev/null | head -n 1 | tr -d ' =')
        [ -z "$setting" ] || { say "setting $setting"; exit 3; }
        BASH;

    private const UPGRADE = <<<'BASH'
        old=$1; new=$2; locks "$3" "$4" "$5"
        [ "$(version)" = "$old" ] || { say elsewhere; exit 3; }
        whole || { say folders; exit 3; }
        users=$(ask "SELECT CONCAT(user, '@', host) FROM mysql.user WHERE plugin = 'mysql_native_password' AND user NOT LIKE 'mysql.%'" | tr '\n' ' ')
        back() {
            systemctl stop mysqld 2> /dev/null
            rm -f "$native"
            dnf -y -q module reset mysql > /dev/null 2>&1
            dnf -y -q distro-sync $packages > /dev/null 2>&1
            [ ! -d "$kept$old" ] || { rm -rf "$data" && mv "$kept$old" "$data"; }
            { systemctl start mysqld && up; } || say down
        }
        systemctl stop mysqld || { say 'refused MySQL would not stop'; exit 3; }
        rm -rf "$kept$old" "$kept$new"
        if ! cp -a "$data" "$kept$old"; then rm -rf "$kept$old"; { systemctl start mysqld && up; } || say down; say 'refused the copy of its data failed'; exit 3; fi
        [ -z "$users" ] || printf '[mysqld]\nmysql_native_password = ON\n' > "$native"
        if ! { dnf -y module enable "mysql:$(stream "$new")" && dnf -y distro-sync $packages; } > "$log" 2>&1; then
            said=$(grep -m 1 -E '^(Error|Problem)' "$log"); had=$(release); back
            case "$said" in *'No packages marked'*) say "stayed $had" ;; *) say "install $said" ;; esac
            exit 3
        fi
        [ "$(installed)" = "$new" ] || { said=$(release); back; say "stayed $said"; exit 3; }
        before=$(logged)
        if ! { systemctl start mysqld && up; }; then said=$(refusal "$before"); back; say "refused $said"; exit 3; fi
        [ -z "$users" ] || say "native $users"
        say "done $(ask 'SELECT VERSION()')"
        BASH;

    private const GO_BACK = <<<'BASH'
        now=$1; back=$2; locks "$3" "$4" "$5"
        [ -d "$kept$back" ] || { say gone; exit 3; }
        [ "$(version)" = "$now" ] || { say elsewhere; exit 3; }
        forward() {
            systemctl stop mysqld 2> /dev/null
            [ -d "$kept$now" ] && { mv "$data" "$kept$back" && mv "$kept$now" "$data"; }
            [ ! -f "$native.off" ] || mv "$native.off" "$native"
            dnf -y -q module enable "mysql:$(stream "$now")" > /dev/null 2>&1
            dnf -y -q distro-sync $packages > /dev/null 2>&1
            { systemctl start mysqld && up; } || say down
        }
        systemctl stop mysqld || { say 'refused MySQL would not stop'; exit 3; }
        if ! { dnf -y module reset mysql && dnf -y distro-sync $packages; } > "$log" 2>&1; then
            said=$(grep -m 1 -E '^(Error|Problem)' "$log"); had=$(release); forward
            case "$said" in *'No packages marked'*) say "stayed $had" ;; *) say "install $said" ;; esac
            exit 3
        fi
        [ "$(installed)" = "$back" ] || { said=$(release); forward; say "stayed $said"; exit 3; }
        rm -rf "$kept$now"
        mv "$data" "$kept$now" && mv "$kept$back" "$data" || { forward; say 'refused its data would not move'; exit 3; }
        [ ! -f "$native" ] || mv "$native" "$native.off"
        before=$(logged)
        if ! { systemctl start mysqld && up; }; then said=$(refusal "$before"); forward; say "refused $said"; exit 3; fi
        rm -f "$native.off"
        say "done $(ask 'SELECT VERSION()')"
        BASH;

    private const FORGET = <<<'BASH'
        old=$1; locks "$2" "$3" "$4"
        [ -n "$old" ] && [ -d "$kept$old" ] || exit 0
        rm -rf "${kept:?}$old"
        BASH;

    public function prepare(SSHConnection $connection, int $from, int $to): void
    {
        $this->run($connection, self::PREPARE, self::CHECK_SECONDS, $to, (string) $from, (string) $to, (string) self::SPARE_BYTES, (string) DatabaseManager::DISK_LIMIT_PERCENT);
    }

    public function upgrade(SSHConnection $connection, int $from, int $to): string
    {
        return $this->version($this->run($connection, self::UPGRADE, self::UPGRADE_SECONDS, $to, (string) $from, (string) $to, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS), $to);
    }

    public function goBack(SSHConnection $connection, int $now, int $back): string
    {
        return $this->version($this->run($connection, self::GO_BACK, self::UPGRADE_SECONDS, $back, (string) $now, (string) $back, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS), $back);
    }

    public function forget(SSHConnection $connection, int $old): void
    {
        $this->run($connection, self::FORGET, self::CHECK_SECONDS, $old, (string) $old, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS);
    }

    public function label(int $major): string
    {
        return MysqlVersions::label($major);
    }

    private function run(SSHConnection $connection, string $script, int $seconds, int $to, string ...$arguments): SSHResult
    {
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::START . $script, 'upgrade', ...$arguments])), sudo: true, timeout: $seconds);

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
        $version = MysqlVersions::label($to);
        $said = preg_match_all('/^' . self::SAYS . ' (elsewhere|folders|system|room|setting|install|stayed|refused|gone) ?(.*)$/m', $output, $lines, PREG_SET_ORDER) > 0 ? end($lines) : [null, '', ''];
        $detail = Str::limit(trim(preg_replace('/^(?:Error|Problem):\s*/', '', $said[2]) ?? ''), 200);
        $detail = $detail === '' ? '' : " It said: {$detail}";

        return match ($down ? 'down' : $said[1]) {
            'down' => "MySQL on {$server} couldn't be changed to {$version} and didn't start again, so its databases are down. Choose Start on the database's page, or read its log on {$server}.{$detail}",
            'folders' => "MySQL on {$server} keeps some of its data outside /var/lib/mysql, or on a disk of its own, so Coresmith can't keep a copy to go back to. Nothing changed.",
            'stayed' => "MySQL's packages on {$server} " . ($said[2] === '' ? "didn't change" : "stayed on {$said[2]}") . ", so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again.",
            'system' => "{$server}'s system doesn't offer MySQL {$version} yet, so nothing changed.",
            'elsewhere' => "MySQL on {$server} isn't the version Coresmith expected, so it left everything as it was.",
            'room' => $this->room($said[2], $server),
            'setting' => "MySQL {$version} won't start with {$said[2]}, which is set on {$server}. Take it out of MySQL's settings, then try again. Nothing changed.",
            'install' => "Coresmith couldn't install MySQL {$version} on {$server}, so it runs the version it had.{$detail}",
            'gone' => "The copy of the data from before the upgrade is gone, so MySQL on {$server} can't go back. Nothing changed.",
            default => "MySQL couldn't be changed to {$version} on {$server}, so it runs the version it had.{$detail}",
        };
    }

    private function room(string $detail, string $server): string
    {
        [$need, $have] = [...array_map(intval(...), explode(' ', trim($detail))), 0, 0];

        return 'The upgrade needs ' . Formats::bytes($need) . " free on {$server}, for a copy of the data to go back to, and " . Formats::bytes($have) . ' is free below the ' . DatabaseManager::DISK_LIMIT_PERCENT . '% where Coresmith stops. Free some space first.';
    }

    private function version(SSHResult $result, int $major): string
    {
        return preg_match('/^' . self::SAYS . ' done (\S+)$/m', $result->output, $done) === 1 ? $done[1] : MysqlVersions::label($major);
    }
}
