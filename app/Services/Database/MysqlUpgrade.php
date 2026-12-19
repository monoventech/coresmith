<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Exceptions\EngineBusy;
use App\Exceptions\EngineUpgradeRefused;
use App\Models\Server;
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

    public const START = <<<'BASH'
        set -u
        cd /
        say() { echo "coresmith-upgrade: $*"; }
        ask() { timeout 30 mysql --protocol=socket -NB -e "$1" 2> /dev/null; }
        up() { for try in $(seq 300); do mysqladmin --protocol=socket ping > /dev/null 2>&1 && return 0; systemctl is-failed --quiet "$unit" && return 1; sleep 1; done; return 1; }
        locks() { mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$2"; { flock -w "$3" 9 && flock -w "$3" 8; } || { say busy; exit 76; }; }
        version() { ask 'SELECT VERSION()' | awk -F . 'NF > 1 { print $1 * 100 + $2 }'; }
        stream() { echo "$(($1 / 100)).$(($1 % 100))"; }
        logged() { stat -c %s "$errors" 2> /dev/null || echo 0; }
        refusal() { tail -c +$(($1 + 1)) "$errors" 2> /dev/null | grep -m 1 '\[ERROR\]' | sed -E 's/^.*\[ERROR\] *(\[[^]]*\] *)*//'; }
        installed() { release | awk -F . '{ print $1 * 100 + $2 }'; }
        data=/var/lib/mysql kept=/var/lib/mysql-upgrade-
        whole() {
            [ ! -L "$data" ] && ! mountpoint -q "$data" || return 1
            [ -z "$(find "$data" -mindepth 1 -maxdepth 2 \( -type l -o -type d -exec mountpoint -q {} \; \) -print -quit)" ] || return 1
            [ "$(ask "SELECT COUNT(*) FROM information_schema.FILES WHERE FILE_NAME LIKE '/%' AND FILE_TYPE <> 'TEMPORARY'")" = 0 ] || return 1
            case "$(ask 'SELECT @@innodb_log_group_home_dir')" in ./* | "$data" | "$data"/*) ;; *) return 1 ;; esac
            case "$(ask "SELECT IFNULL(@@log_bin_basename, '')")" in '' | "$data"/*) ;; *) return 1 ;; esac
        }
        snap() {
            local conf
            [ -n "$confs" ] || return 0
            rm -rf "$1" && mkdir -p "$1" || return 1
            for conf in $confs; do [ ! -e "$conf" ] || { mkdir -p "$1$(dirname "$conf")" && cp -a "$conf" "$1$conf"; } || return 1; done
        }
        lay() {
            local from=$1 conf
            shift
            [ -d "$from" ] || return 0
            for conf in ${*:-$confs}; do [ ! -e "$from$conf" ] || { mkdir -p "$(dirname "$conf")" && cp -a "$from$conf" "$conf"; } || return 1; done
            settle
        }
        log=$(mktemp)
        trap 'rm -f "$log"' EXIT

        BASH;

    public const RED_HAT = <<<'BASH'
        unit=mysqld errors=/var/log/mysql/mysqld.log native=/etc/my.cnf.d/zz-coresmith-native-password.cnf settings='/etc/my.cnf /etc/my.cnf.d' confs= stock=
        release() { rpm -q --qf '%{VERSION}\n' mysql-server 2> /dev/null | grep -m 1 -E '^[0-9]+\.[0-9]+'; }
        offered() { dnf -q module list mysql 2> /dev/null | awk '$1 == "mysql" { print $2 }' | grep -qx "$(stream "$1")"; }
        fetch() { :; }
        forgo() { :; }
        settle() { :; }
        onto() { dnf -y module enable "mysql:$(stream "$1")" && dnf -y distro-sync $packages; }
        own() { dnf -y module reset mysql && dnf -y distro-sync $packages; }
        said() { grep -m 1 -E '^(Error|Problem)' "$log"; }
        held() { case "$1" in *'No packages marked'*) return 0 ;; esac; return 1; }

        BASH;

    public const UBUNTU = <<<'BASH'
        unit=mysql errors=/var/log/mysql/error.log native=/etc/mysql/mysql.conf.d/zz-coresmith-native-password.cnf settings=/etc/mysql
        confs='/etc/mysql/mysql.conf.d/mysqld.cnf /etc/apparmor.d/usr.sbin.mysqld' stock=/etc/mysql/mysql.conf.d/mysqld.cnf
        ubuntu='mysql-server mysql-server-8.0 mysql-server-core-8.0 mysql-client mysql-client-8.0 mysql-client-core-8.0 mysql-common'
        release() { dpkg-query -W -f '${db:Status-Abbrev} ${Version}\n' mysql-community-server-core mysql-server-core-8.0 2> /dev/null | awk 'substr($1, 2, 1) == "i" && $2 ~ /^[0-9]+\.[0-9]+/ { sub(/-.*/, "", $2); print $2; exit }'; }
        offered() {
            local proxy=
            [ "$(dpkg --print-architecture)" = amd64 ] || { say "arch $(uname -m)"; exit 3; }
            . /etc/os-release
            case "${VERSION_CODENAME:-}:$1" in jammy:804 | noble:804) ;; *) return 1 ;; esac
            eval "$(apt-config shell proxy Acquire::http::Proxy 2> /dev/null)"
            eval "$(apt-config shell proxy Acquire::https::Proxy 2> /dev/null)"
            case "$proxy" in DIRECT | false) proxy= ;; esac
            curl -fsS --max-time 60 ${proxy:+--proxy "$proxy"} -o /dev/null "https://repo.mysql.com/apt/ubuntu/dists/$VERSION_CODENAME/InRelease" || { say reach; exit 3; }
        }
        settle() { if aa-enabled --quiet 2> /dev/null && [ -f /etc/apparmor.d/usr.sbin.mysqld ]; then apparmor_parser -r -T -W /etc/apparmor.d/usr.sbin.mysqld 2> /dev/null; fi; return 0; }
        own() {
            local code=0
            forgo
            printf 'Package: %s\nPin: release o=Ubuntu\nPin-Priority: 1001\n' "$ubuntu" > "$pin-back"
            get update > /dev/null 2>&1
            get install -y --no-install-recommends --allow-downgrades -o Dpkg::Options::=--force-confold $ubuntu mysql-community-client-plugins- || code=$?
            rm -f "$pin-back"
            return $code
        }
        said() { grep -m 1 -E '^ +[^ ]+ : (Pre)?(Depends|Conflicts|Breaks): ' "$log" || grep -m 1 '^E:' "$log"; }
        held() { apt-mark showhold 2> /dev/null | grep -qxF -f <(printf '%s\n' $oracle $ubuntu); }

        BASH;

    public const PREPARE = <<<'BASH'
        old=$1; new=$2; spare=$3; share=$4
        [ "$(version)" = "$old" ] && [ "$(installed)" = "$old" ] || { say elsewhere; exit 3; }
        [ "$(ask 'SELECT @@datadir')" = "$data/" ] && whole || { say folders; exit 3; }
        offered "$new" || { say system; exit 3; }
        need=$(du -sb "$data" | cut -f 1)
        room=$(df -P -B1 "$data" | awk -v share="$share" 'NR == 2 { r = int(($3 + $4) * share / 100) - $3; printf "%.0f\n", (r > 0 ? r : 0) }')
        [ "$room" -gt $((need + spare)) ] || { say "room $((need + spare)) $room"; exit 3; }
        setting=$(grep -rhoiE '^[[:space:]]*(default[-_]authentication[-_]plugin|expire[-_]logs[-_]days)[[:space:]]*=' $settings 2> /dev/null | head -n 1 | tr -d ' =')
        [ -z "$setting" ] || { say "setting $setting"; exit 3; }
        BASH;

    public const UPGRADE = <<<'BASH'
        old=$1; new=$2; locks "$3" "$4" "$5"
        [ "$(version)" = "$old" ] || { say elsewhere; exit 3; }
        whole || { say folders; exit 3; }
        users=$(ask "SELECT CONCAT(user, '@', host) FROM mysql.user WHERE plugin = 'mysql_native_password' AND user NOT LIKE 'mysql.%'" | tr '\n' ' ')
        back() {
            local is
            systemctl stop "$unit" 2> /dev/null
            rm -f "$native"
            snap "$kept$new.etc"
            lay "$kept$old.etc"
            if [ -d "$kept$old" ]; then { rm -rf "$kept$new" && mv "$data" "$kept$new" && mv "$kept$old" "$data"; } || { systemctl disable "$unit" 2> /dev/null; say 'stuck data'; say down; return; }; fi
            own > "$log" 2>&1
            is=$(installed)
            if [ "$is" != "$old" ]; then
                if [ "$is" = "$new" ] && [ -d "$kept$new" ] && mv "$data" "$kept$old" && mv "$kept$new" "$data"; then
                    lay "$kept$new.etc" && rm -rf "$kept$new.etc"
                    [ -z "$users" ] || printf '[mysqld]\nmysql_native_password = ON\n' > "$native"
                    say "stuck $new $(said)"
                else
                    systemctl disable "$unit" 2> /dev/null
                    say "stuck 0 $(said)"
                fi
                say down
                return
            fi
            rm -rf "$kept$new" "$kept$new.etc" "$kept$old.etc"
            { systemctl start "$unit" && up; } || say down
        }
        if ! fetch "$new" > "$log" 2>&1; then said=$(said); forgo; say "install $said"; exit 3; fi
        systemctl stop "$unit" || { forgo; say 'refused MySQL would not stop'; exit 3; }
        rm -rf "$kept$old" "$kept$new" "$kept$old.etc" "$kept$new.etc"
        if ! { cp -a "$data" "$kept$old" && snap "$kept$old.etc"; }; then rm -rf "$kept$old" "$kept$old.etc"; forgo; { systemctl start "$unit" && up; } || say down; say 'refused the copy of its data failed'; exit 3; fi
        [ -z "$users" ] || printf '[mysqld]\nmysql_native_password = ON\n' > "$native"
        before=$(logged)
        if ! onto "$new" > "$log" 2>&1; then
            said=$(said); had=$(release); why=$(refusal "$before"); back
            if [ -n "$why" ]; then say "refused $why"; elif held "$said"; then say "stayed $had"; else say "install $said"; fi
            exit 3
        fi
        [ "$(installed)" = "$new" ] || { said=$(release); back; say "stayed $said"; exit 3; }
        lay "$kept$old.etc" "$stock" || { back; say 'refused its settings would not move'; exit 3; }
        systemctl stop "$unit" 2> /dev/null
        before=$(logged)
        if ! { systemctl start "$unit" && up; }; then said=$(refusal "$before"); back; say "refused $said"; exit 3; fi
        [ -z "$users" ] || say "native $users"
        say "done $(ask 'SELECT VERSION()')"
        BASH;

    public const GO_BACK = <<<'BASH'
        now=$1; back=$2; locks "$3" "$4" "$5"
        [ -d "$kept$back" ] || { say gone; exit 3; }
        [ "$(version)" = "$now" ] || { say elsewhere; exit 3; }
        forward() {
            local is
            systemctl stop "$unit" 2> /dev/null
            if [ -d "$kept$now" ]; then { { [ ! -e "$data" ] || mv "$data" "$kept$back"; } && mv "$kept$now" "$data"; } || { systemctl disable "$unit" 2> /dev/null; say 'stuck data'; say down; return; }; fi
            [ ! -f "$native.off" ] || mv "$native.off" "$native"
            { fetch "$now" && onto "$now"; } > "$log" 2>&1
            is=$(installed)
            if [ "$is" != "$now" ]; then
                if [ "$is" = "$back" ] && [ -d "$kept$back" ] && mv "$data" "$kept$now" && mv "$kept$back" "$data"; then
                    lay "$kept$back.etc" && rm -rf "$kept$back.etc"
                    [ ! -f "$native" ] || mv "$native" "$native.off"
                    say "stuck $back $(said)"
                else
                    systemctl disable "$unit" 2> /dev/null
                    say "stuck 0 $(said)"
                fi
                say down
                return
            fi
            lay "$kept$now.etc" && rm -rf "$kept$now.etc"
            systemctl stop "$unit" 2> /dev/null
            { systemctl start "$unit" && up; } || say down
        }
        systemctl stop "$unit" || { say 'refused MySQL would not stop'; exit 3; }
        rm -rf "$kept$now" "$kept$now.etc"
        mv "$data" "$kept$now" && mv "$kept$back" "$data" || { forward; say 'refused its data would not move'; exit 3; }
        { snap "$kept$now.etc" && lay "$kept$back.etc"; } || { forward; say 'refused its settings would not move'; exit 3; }
        [ ! -f "$native" ] || mv "$native" "$native.off"
        before=$(logged)
        if ! own > "$log" 2>&1; then
            said=$(said); had=$(release); why=$(refusal "$before"); forward
            if [ -n "$why" ]; then say "refused $why"; elif held "$said"; then say "stayed $had"; else say "install $said"; fi
            exit 3
        fi
        [ "$(installed)" = "$back" ] || { said=$(release); forward; say "stayed $said"; exit 3; }
        if ! { systemctl start "$unit" && up; }; then said=$(refusal "$before"); forward; say "refused $said"; exit 3; fi
        rm -rf "$native.off" "$kept$back.etc"
        say "done $(ask 'SELECT VERSION()')"
        BASH;

    public const FORGET = <<<'BASH'
        old=$1; locks "$2" "$3" "$4"
        [ -n "$old" ] || exit 0
        rm -rf "${kept:?}$old" "${kept:?}$old.etc"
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

    public static function flavor(Server $server): string
    {
        return MysqlVersions::fromOracle($server) ? self::UBUNTU . MysqlOracle::functions() : self::RED_HAT . 'packages="' . MysqlVersions::PACKAGES . "\"\n";
    }

    private function run(SSHConnection $connection, string $script, int $seconds, int $to, string ...$arguments): SSHResult
    {
        $server = $connection->server();
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::START . self::flavor($server) . $script, 'upgrade', ...$arguments])), sudo: true, timeout: $seconds);

        if ($result->successful()) {
            return $result;
        }

        if (preg_match('/^' . self::SAYS . ' busy$/m', $result->output) === 1) {
            throw new EngineBusy;
        }

        $down = preg_match('/^' . self::SAYS . ' down$/m', $result->output) === 1;

        throw new EngineUpgradeRefused($this->reason($result->output, $server, $to, $down), $down);
    }

    private function reason(string $output, Server $server, int $to, bool $down): string
    {
        $version = MysqlVersions::label($to);
        $name = $server->name;
        $said = preg_match_all('/^' . self::SAYS . ' (elsewhere|folders|system|arch|reach|room|setting|install|stayed|refused|gone) ?(.*)$/m', $output, $lines, PREG_SET_ORDER) > 0 ? end($lines) : [null, '', ''];
        $detail = Str::limit(trim(preg_replace('/^(?:Error|Problem|E):\s*/', '', $said[2]) ?? ''), 200);
        $detail = $detail === '' ? '' : " It said: {$detail}";

        if (preg_match('/^' . self::SAYS . ' stuck (data|\d+) ?(.*)$/m', $output, $stuck) === 1) {
            $why = Str::limit(trim(preg_replace('/^(?:Error|Problem|E):\s*/', '', $stuck[2]) ?? ''), 200);
            $why = $why === '' ? '' : " It said: {$why}";

            return match ($stuck[1]) {
                'data' => "MySQL on {$name} is stopped, because Coresmith couldn't move its data folders back after the change to {$version} failed. Nothing was deleted: the data is in /var/lib/mysql and the mysql-upgrade folders beside it. Move the one for the MySQL that's installed to /var/lib/mysql, then choose Start on the database's page.",
                '0' => "MySQL on {$name} is stopped, because its packages were left half changed after the change to {$version} failed. Its data from before the change is in /var/lib/mysql, and MySQL won't start by itself until its packages are fixed. Fix them on {$name}, then choose Start on the database's page.{$why}",
                default => "MySQL on {$name} is stopped, because its packages didn't change back after the change to {$version} failed, so it keeps MySQL " . MysqlVersions::label((int) $stuck[1]) . " and the data for it. The copy for the other version is kept too. Fix MySQL's packages on {$name}, then choose Start on the database's page.{$why}",
            };
        }

        return match ($down ? 'down' : $said[1]) {
            'down' => "MySQL on {$name} couldn't be changed to {$version} and didn't start again, so its databases are down. Choose Start on the database's page, or read its log on {$name}.{$detail}",
            'folders' => "MySQL on {$name} keeps some of its data outside /var/lib/mysql, or on a disk of its own, so Coresmith can't keep a copy to go back to. Nothing changed.",
            'stayed' => "MySQL's packages on {$name} " . ($said[2] === '' ? "didn't change" : "stayed on {$said[2]}") . ", so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again.",
            'system' => "{$name}'s system doesn't offer MySQL {$version} yet, so nothing changed.",
            'arch' => MysqlVersions::onlyOnX86($name, trim($said[2]), $to) . ' Nothing changed.',
            'reach' => "{$name} couldn't reach repo.mysql.com, where MySQL {$version} for Ubuntu comes from, so nothing changed. Check that {$name} can reach it, then try again.",
            'elsewhere' => "MySQL on {$name} isn't the version Coresmith expected, so it left everything as it was.",
            'room' => $this->room($said[2], $name),
            'setting' => "MySQL {$version} won't start with {$said[2]}, which is set on {$name}. Take it out of MySQL's settings, then try again. Nothing changed.",
            'install' => "Coresmith couldn't install MySQL {$version} on {$name}, so it runs the version it had.{$detail}",
            'gone' => "The copy of the data from before the upgrade is gone, so MySQL on {$name} can't go back. Nothing changed.",
            default => "MySQL couldn't be changed to {$version} on {$name}, so it runs the version it had.{$detail}",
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
