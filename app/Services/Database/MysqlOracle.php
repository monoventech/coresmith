<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class MysqlOracle
{
    public const KEY = 'server/mysql-apt.asc';

    public const FUNCTIONS = <<<'BASH'
        list=/etc/apt/sources.list.d/coresmith-mysql.list pin=/etc/apt/preferences.d/coresmith-mysql key=/usr/share/keyrings/coresmith-mysql.asc auto=/etc/apt/apt.conf.d/52coresmith-mysql
        oracle='mysql-server mysql-client mysql-common mysql-community-server mysql-community-server-core mysql-community-client mysql-community-client-core mysql-community-client-plugins'
        get() { DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=300 "$@"; }
        lts() { echo "$(($1 / 100)).$(($1 % 100))"; }
        fetch() {
            . /etc/os-release
            printf '%s\n' "$signed" > "$key" && chmod 644 "$key" || return 1
            printf 'deb [signed-by=%s] https://repo.mysql.com/apt/ubuntu %s mysql-%s-lts\n' "$key" "$VERSION_CODENAME" "$(lts "$1")" > "$list"
            printf 'Package: *\nPin: origin repo.mysql.com\nPin-Priority: -1\n\nPackage: %s\nPin: origin repo.mysql.com\nPin-Priority: 500\n' "$oracle" > "$pin"
            printf 'Unattended-Upgrade::Origins-Pattern { "origin=MySQL"; };\n' > "$auto"
            get update --error-on=any -o Dir::Etc::SourceList="$list" -o Dir::Etc::SourceParts=- -o APT::Get::List-Cleanup=0 || return 1
            to=$(apt-cache policy mysql-community-server | awk '$1 == "Candidate:" { print $2 }')
            case "$to" in "$(lts "$1")".*) ;; *) echo "E: repo.mysql.com has no MySQL $(lts "$1") for Ubuntu ${VERSION_ID:-}"; return 1 ;; esac
        }
        forgo() { rm -f "$list" "$pin" "$key" "$auto" /var/lib/apt/lists/repo.mysql.com_*; }
        onto() {
            local own=/etc/apparmor.d/local/usr.sbin.mysqld bind=/etc/mysql/conf.d/coresmith-bind.cnf
            [ -n "${to:-}" ] || return 1
            [ -e "$bind" ] || { mkdir -p "$(dirname "$bind")" && printf "$loopback" > "$bind"; } || return 1
            if [ -d /etc/apparmor.d/ ] && ! grep -qE '^[[:space:]]*capability[[:space:]]+dac_read_search[[:space:]]*,' "$own" 2> /dev/null; then mkdir -p "$(dirname "$own")" && printf '  capability dac_read_search,\n' >> "$own"; fi
            get install -y --no-install-recommends -o Dpkg::Options::=--force-confnew $(printf "%s=$to " $oracle)
        }
        leave() {
            local left
            left=$(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n' $oracle 2> /dev/null | awk 'substr($1, 2, 1) != "n" && $2 != "mysql-common" { print $2 }')
            [ -z "$left" ] || dpkg --purge $left > /dev/null 2>&1
            if dpkg-query -W -f '${Version}' mysql-common 2> /dev/null | grep -qE -- '-1ubuntu2[0-9][.]04$'; then
                printf 'Package: mysql-common\nPin: release o=Ubuntu\nPin-Priority: 1001\n' > "$pin-back"
                get install -y --allow-downgrades mysql-common > /dev/null 2>&1
                rm -f "$pin-back"
            fi
            forgo
        }
        oracle_runs() { dpkg-query -W -f '${db:Status-Abbrev}' mysql-community-server-core 2> /dev/null | grep -q '^.i'; }

        BASH;

    public static function functions(): string
    {
        return self::FUNCTIONS . 'signed=' . escapeshellarg(self::key()) . "\nloopback=" . escapeshellarg(MysqlDriver::LOOPBACK) . "\n";
    }

    public static function key(): string
    {
        return trim((string) file_get_contents(resource_path(self::KEY)));
    }

    public static function install(int $major): string
    {
        $only = 'E: Oracle makes MySQL ' . MysqlVersions::label($major) . ' for Ubuntu only for x86_64 servers.';

        return 'bash -c ' . escapeshellarg("set -u\n" . self::functions() . '[ "$(dpkg --print-architecture)" = amd64 ] || { echo ' . escapeshellarg($only) . "; exit 1; }\nfetch {$major} && onto {$major} || { code=\$?; forgo; exit \$code; }");
    }

    public static function refreshKey(): string
    {
        return 'bash -c ' . escapeshellarg(self::functions() . '[ ! -e "$list" ] || printf \'%s\n\' "$signed" | cmp -s - "$key" || { printf \'%s\n\' "$signed" > "$key" && chmod 644 "$key"; }');
    }

    public static function clear(): string
    {
        return 'bash -c ' . escapeshellarg(self::FUNCTIONS . 'oracle_runs || forgo');
    }
}
