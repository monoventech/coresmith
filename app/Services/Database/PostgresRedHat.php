<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class PostgresRedHat
{
    public const DUMP = '/etc/coresmith-postgresql/pg_dump';

    public const RESTORE = '/etc/coresmith-postgresql/pg_restore';

    public const MADE = '/var/lib/pgsql/*/coresmith';

    public const ALIAS = '/etc/systemd/system/postgresql.service';

    public const PLACES = <<<'BASH'
        own() { [ -x "/usr/pgsql-$1/bin/postgres" ]; }
        bins() { if own "$1"; then echo "/usr/pgsql-$1/bin"; else echo /usr/bin; fi; }
        held() { if own "$1"; then echo "/var/lib/pgsql/$1/data"; else echo /var/lib/pgsql/data; fi; }
        unit() { if own "$1"; then echo "postgresql-$1"; else echo postgresql; fi; }
        leads() {
            if own "$1"; then
                ln -sfn "/usr/lib/systemd/system/postgresql-$1.service" /etc/systemd/system/postgresql.service
                install -d -m 755 /etc/coresmith-postgresql && ln -sfn "/usr/pgsql-$1/bin/pg_dump" /etc/coresmith-postgresql/pg_dump && ln -sfn "/usr/pgsql-$1/bin/pg_restore" /etc/coresmith-postgresql/pg_restore
                if [ -L /usr/bin/pg_isready ] || [ ! -e /usr/bin/pg_isready ]; then ln -sfn "/usr/pgsql-$1/bin/pg_isready" /usr/bin/pg_isready; fi
                [ -e /usr/bin/psql ] || ln -sfn "/usr/pgsql-$1/bin/psql" /usr/bin/psql
            else
                rm -f /etc/systemd/system/postgresql.service /etc/coresmith-postgresql/pg_dump /etc/coresmith-postgresql/pg_restore
            fi
            systemctl daemon-reload
        }

        BASH;

    public const START = self::PLACES . <<<'BASH'
        runs() { [ "$(ask -d postgres -c "SELECT current_setting('server_version_num')::int / 10000 || ' ' || current_setting('port') || ' ' || current_setting('data_directory')" 2> /dev/null)" = "$1 5432 $(held "$1")" ]; }
        live() { ask -d postgres -c "SELECT current_setting('server_version_num')::int / 10000 WHERE current_setting('port') = '5432'" 2> /dev/null; }
        ours() { [ -f "/var/lib/pgsql/$1/coresmith" ]; }
        waits() { for try in $(seq 60); do pg_isready -q && return 0; sleep 1; done; return 1; }
        stops() { systemctl stop "$(unit "$1")"; systemctl mask --runtime --quiet "$(unit "$1")"; }
        frees() { systemctl unmask --runtime --quiet "$(unit "$1")"; }
        begins() { frees "$1"; leads "$1"; systemctl reset-failed "$(unit "$1")" 2> /dev/null; systemctl start "$(unit "$1")"; waits && runs "$1"; }
        boots() { systemctl enable --quiet "$(unit "$1")"; rm -f "/etc/systemd/system/multi-user.target.wants/$(unit "$2").service"; systemctl daemon-reload; }
        complains() { journalctl -u "$(unit "$1")" --since "@$2" -o cat 2> /dev/null | grep -m 1 -o 'FATAL:.*'; }

        BASH;

    public const PREPARE = <<<'BASH'
        old=$1; new=$2; spare=$3; share=$4
        runs "$old" || { say elsewhere; exit 3; }
        [ ! -s "/var/lib/pgsql/$new/data/PG_VERSION" ] || ours "$new" || { say taken; exit 3; }
        [ "$(ask -d postgres -c "SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default', 'pg_global')")" = 0 ] || { say folders; exit 3; }
        data=$(held "$old")
        need=$(du -sDb "$data" | cut -f 1)
        room=$(df -P -B1 "$data" | awk -v share="$share" 'NR == 2 { r = int(($3 + $4) * share / 100) - $3; printf "%.0f\n", (r > 0 ? r : 0) }')
        [ "$room" -gt $((need + spare)) ] || { say "room $((need + spare)) $room"; exit 3; }
        repository "$new"
        wanted=
        for base in $(ask -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn"); do wanted="$wanted $(ask -d "$base" -c 'SELECT extname FROM pg_extension')"; done
        packages="postgresql$new-server postgresql$new-contrib"
        case "$wanted" in *vector*) packages="$packages pgvector_$new" ;; esac
        packages $packages || { own "$new" || { rm -f "/etc/yum.repos.d/coresmith-postgresql-${new:?}.repo"; apart; }; exit 3; }
        missing=
        for one in $(printf '%s\n' $wanted | sort -u); do [ -f "/usr/pgsql-$new/share/extension/$one.control" ] || missing="$missing $one"; done
        [ -z "$missing" ] || { say "missing$missing"; exit 3; }
        BASH;

    public const UPGRADE = <<<'BASH'
        old=$1; new=$2; locks "$3" "$4" "$5"
        runs "$old" || { say elsewhere; exit 3; }
        own "$new" || { say elsewhere; exit 3; }
        from=$(held "$old") to=/var/lib/pgsql/$new/data
        if [ -s "$to/PG_VERSION" ]; then ours "$new" || { say taken; exit 3; }; fi
        clean() { rm -rf "/var/lib/pgsql/${new:?}/data"; install -d -o postgres -g postgres -m 700 "$to"; }
        log=$(mktemp)
        trap 'rm -f "${log:?}" "${log:?}.kept"' EXIT
        encoding=$(ask -d postgres -c "SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname = 'template0'")
        checksums=--data-checksums
        [ "$(ask -d postgres -c 'SHOW data_checksums')" = on ] || checksums=$("$(bins "$new")/initdb" --help | grep -q -- --no-data-checksums && echo --no-data-checksums)
        ask -d postgres -c "SELECT format('%s = %L', name, setting) FROM pg_file_settings WHERE applied AND sourcefile NOT LIKE '%/postgresql.auto.conf' AND position(chr(92) IN setting) = 0 AND name NOT IN ('data_directory', 'external_pid_file') AND NOT (name IN ('hba_file', 'ident_file') AND setting LIKE current_setting('data_directory') || '/%') ORDER BY seqno" > "$log.kept"
        rules=$(ask -d postgres -c 'SHOW hba_file') names=$(ask -d postgres -c 'SHOW ident_file')
        beside=$(ask -d postgres -c "SELECT setting FROM pg_settings WHERE name IN ('ssl_cert_file', 'ssl_key_file', 'ssl_ca_file', 'ssl_crl_file', 'ssl_dh_params_file') AND setting <> '' AND setting NOT LIKE '/%'")
        clean
        touch "/var/lib/pgsql/$new/coresmith"
        began=$(date +%s)
        undo() {
            why=$(find "$to/pg_upgrade_output.d" -name '*.log' -exec grep -hiE '(error|fatal):' {} + 2> /dev/null | head -n 1)
            why=${why:-$(grep -m 1 -iE 'fatal|failure|could not|error' "$log" || complains "$new" "$began")}
            clean
            begins "$old" || say down
            say "refused $why"
            exit 3
        }
        sudo -u postgres "$(bins "$new")/initdb" -D "$to" -E "$encoding" $checksums --auth-local=peer --auth-host=scram-sha-256 > "$log" 2>&1 || undo
        stops "$old"
        (cd "/var/lib/pgsql/$new" && sudo -u postgres "$(bins "$new")/pg_upgrade" -b "$(bins "$old")" -B "$(bins "$new")" -d "$from" -D "$to" --jobs 2) > "$log" 2>&1 || { tail -n 40 "$log"; undo; }
        known=$(sudo -u postgres "$(bins "$new")/postgres" --describe-config | cut -f 1)
        keeps() { while IFS= read -r line; do name=${line%% =*}; case "$name" in '#'*) ;; *.*) echo "$line" ;; [a-zA-Z]*) ! grep -qix "$name" <<< "$known" || echo "$line" ;; esac; done; }
        { echo; keeps < "$log.kept"; } >> "$to/postgresql.conf"
        keeps < "$from/postgresql.auto.conf" > "$to/postgresql.auto.conf"
        case "$rules" in "$from"/*) cat "$rules" > "$to/pg_hba.conf" ;; esac
        case "$names" in "$from"/*) cat "$names" > "$to/pg_ident.conf" ;; esac
        for file in $beside; do [ ! -f "$from/$file" ] || [ -e "$to/$file" ] || { mkdir -p "$(dirname "$to/$file")" && cp -p "$from/$file" "$to/$file"; }; done
        : > "$log"
        begins "$new" || { stops "$new"; frees "$new"; undo; }
        boots "$new" "$old"; frees "$old"
        for base in $(ask -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn"); do
            planted=$(ask -d "$base" -c "$6" 2> /dev/null) && [ -z "$planted" ] || continue
            for one in $(ask -d "$base" -c 'SELECT quote_ident(e.extname) FROM pg_extension e JOIN pg_available_extensions a ON a.name = e.extname WHERE e.extversion <> a.default_version'); do ask -d "$base" -c "ALTER EXTENSION $one UPDATE" > /dev/null 2>&1; done
        done
        sudo -u postgres "$(bins "$new")/vacuumdb" --all --analyze-in-stages > /dev/null 2>&1
        say "done $(ask -d postgres -c "SELECT split_part(current_setting('server_version'), ' ', 1)")"
        BASH;

    public const GO_BACK = <<<'BASH'
        now=$1; back=$2; locks "$3" "$4" "$5"
        runs "$now" && [ "$(cat "$(held "$back")/PG_VERSION" 2> /dev/null)" = "$back" ] || { say elsewhere; exit 3; }
        began=$(date +%s)
        stops "$now"
        if begins "$back"; then
            boots "$back" "$now"; frees "$now"
            say "done $(ask -d postgres -c "SELECT split_part(current_setting('server_version'), ' ', 1)")"
            exit 0
        fi
        said=$(complains "$back" "$began")
        stops "$back"; frees "$back"
        begins "$now" || say down
        say "refused $said"
        exit 3
        BASH;

    public const FORGET = <<<'BASH'
        old=$1; locks "$2" "$3" "$4"
        now=$(live)
        case "$now" in "$old") say elsewhere; exit 3 ;; '' | *[!0-9]*) say unread; exit 3 ;; esac
        if [ "$(cat "/var/lib/pgsql/$old/data/PG_VERSION" 2> /dev/null)" = "$old" ] && ours "$old"; then
            dnf remove -y --noautoremove "postgresql$old*" "pgvector_$old*" > /dev/null 2>&1
            rm -rf "/var/lib/pgsql/${old:?}/data" "/var/lib/pgsql/${old:?}/coresmith" "/var/lib/pgsql/${old:?}/initdb.log" "/etc/yum.repos.d/coresmith-postgresql-${old:?}.repo"
            rmdir "/var/lib/pgsql/${old:?}/backups" "/var/lib/pgsql/${old:?}" 2> /dev/null
            apart
        elif [ "$(cat /var/lib/pgsql/data/PG_VERSION 2> /dev/null)" = "$old" ] && own "$now"; then
            rm -f /etc/systemd/system/postgresql.service
            systemctl daemon-reload
            package=$(rpm -qf --qf '%{NAME}' /usr/lib/systemd/system/postgresql.service 2> /dev/null) && dnf remove -y --noautoremove "$package" > /dev/null 2>&1
            rm -rf /var/lib/pgsql/data
            leads "$now"
        fi
        runs "$now" || say down
        BASH;

    private const BEGIN = <<<'BASH'
        home=/var/lib/pgsql/$major
        if [ ! -f "$home/coresmith" ]; then
            [ ! -s "$home/data/PG_VERSION" ] || [ -f "$home/coresmith-began" ] || { say "PostgreSQL $major is already installed here and isn't running"; exit 3; }
            touch "$home/coresmith-began"
            rm -rf "${home:?}/data"
            install -d -o postgres -g postgres -m 700 "$home/data"
            PGSETUP_INITDB_OPTIONS='--auth-local=peer --auth-host=scram-sha-256' "/usr/pgsql-$major/bin/postgresql-$major-setup" initdb >&2 || exit 3
            touch "$home/coresmith"
            rm -f "$home/coresmith-began"
        fi
        leads "$major"
        systemctl enable --now "postgresql-$major" >&2
        BASH;

    public static function begin(int $major): string
    {
        return "major={$major}\n" . self::BEGIN;
    }
}
