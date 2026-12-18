<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Services\Database\PostgresAtBoot;
use App\Services\Database\PostgresRedHat;

final class PostgresReplicaScripts
{
    public const WORK = '/var/coresmith/replica';

    public const UNIT = 'coresmith-replica-copy';

    public const SAYS = 'coresmith-replica:';

    public const ASIDE_DAYS = 7;

    public const STAY_OFF = 77;

    public const START = <<<'BASH'
        set -u
        cd /
        export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l LC_ALL=C
        work=/var/coresmith/replica
        say() { echo "coresmith-replica: $*"; }
        ask() { sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' PGCONNECT_TIMEOUT=10 psql -X -At -q -v ON_ERROR_STOP=1 "$@"; }
        locks() { mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$2"; { flock -w "$3" 9 && flock -w "$3" 8; } || { say busy; exit 76; }; }
        answers() { for try in $(seq "$1"); do ask -d postgres -c 'SELECT 1' > /dev/null 2>&1 && return 0; sleep 0.5; done; return 1; }
        logged() { { journalctl -u "$(unit "$1")" --since "@$2" -o cat; find /var/log/postgresql "$(held "$1")/log" -maxdepth 1 -name '*.log' -newermt "@$2" -exec tail -q -n 60 {} +; } 2> /dev/null | grep -oE '(FATAL|PANIC|ERROR): .*' | grep -v 'administrator command' | tail -n 1; }
        lasting() { sync "$1" && mv -f "$1" "$2" && sync "$2"; }
        bare() { [ "$(ask -p "$1" -d postgres -c "SELECT (SELECT count(*) FROM pg_database WHERE datname NOT IN ('postgres', 'template0', 'template1')) + (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'p', 'm') AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema')" 2> /dev/null)" = 0 ]; }
        proven() { [ "$1" -lt 16 ] || echo ' require_auth=scram-sha-256'; }
        ours() { grep -qsx "$1" "$work/ours"; }
        claims() { mkdir -p "$work"; ours "$1" || echo "$1" >> "$work/ours"; }
        copied() { local version; for version in $(cat "$work/ours" 2> /dev/null); do [ ! -f "$(held "$version")/standby.signal" ] || echo "$version"; done | head -n 1; }
        releases() {
            for try in $(seq 20); do
                ask -d postgres -c "SELECT pg_terminate_backend(active_pid) FROM pg_replication_slots WHERE slot_name = 'coresmith_replica' AND active" -c 'SELECT pg_sleep(0.2)' -c "SELECT pg_drop_replication_slot(slot_name) FROM pg_replication_slots WHERE slot_name = 'coresmith_replica'" > /dev/null 2>&1 && return 0
                sleep 0.5
            done
            return 1
        }
        comes_up() { local began=$SECONDS; until answers 4; do ! systemctl is-failed --quiet "$(unit "$1")" && [ $((SECONDS - began)) -lt "$2" ] || return 1; done; }
        archives() { if [ -s "$work/archive" ]; then cat "$work/archive"; else printf "archive_mode = 'off'\narchive_command = '/bin/true'\n"; fi; }

        BASH;

    public const DEBIAN = PostgresAtBoot::BOOTS . <<<'BASH'
        bins() { echo "/usr/lib/postgresql/$1/bin"; }
        held() { echo "/var/lib/postgresql/$1/main"; }
        unit() { echo "postgresql@$1-main"; }
        here() { command -v pg_lsclusters > /dev/null || return 0; pg_lsclusters -h | awk '{ print $1, $2, $3, $4 }'; }
        there() { [ -d "/etc/postgresql/$1/main" ]; }
        makes() { there "$1" || { pg_createcluster "$1" main > /dev/null 2>&1 && claims "$1"; }; }
        drops() { pg_dropcluster --stop "$1" "$2"; }
        uninstalls() {
            drops "$1" main 2> /dev/null
            apt-get -o DPkg::Lock::Timeout=300 purge -y "postgresql-$1*" > /dev/null 2>&1
            rm -rf "/etc/postgresql/${1:?}" "/var/lib/postgresql/${1:?}"
            [ -n "$(here)" ] || systemctl stop postgresql 2> /dev/null
        }

        BASH;

    public const RED_HAT = PostgresRedHat::PLACES . <<<'BASH'
        boots() { if [ "$2" = auto ]; then leads "$1"; systemctl enable --quiet "$(unit "$1")"; else systemctl disable --quiet "$(unit "$1")"; fi; }
        runs_in() { local pid; pid=$(head -n 1 "$1/postmaster.pid" 2> /dev/null); [ -n "$pid" ] && [ "$(readlink "/proc/$pid/cwd")" = "$1" ]; }
        here() { local dir; for dir in /var/lib/pgsql/data /var/lib/pgsql/[0-9]*/data; do [ ! -s "$dir/PG_VERSION" ] || echo "$(cat "$dir/PG_VERSION") main 5432 $(runs_in "$dir" && echo online || echo down)"; done; }
        there() { [ -x "$(bins "$1")/postgres" ]; }
        makes() { there "$1"; }
        drops() { local data; data=$(held "$1"); systemctl disable --now "$(unit "$1")" 2> /dev/null; rm -rf "${data:?}"; }
        uninstalls() {
            local package
            drops "$1" main
            rm -f /etc/systemd/system/postgresql.service /etc/coresmith-postgresql/pg_dump /etc/coresmith-postgresql/pg_restore
            systemctl daemon-reload
            if own "$1"; then
                dnf remove -y --noautoremove "postgresql$1*" "pgvector_$1*" > /dev/null 2>&1
                rm -rf "/var/lib/pgsql/${1:?}" "/etc/yum.repos.d/coresmith-postgresql-${1:?}.repo"
                for tool in /usr/bin/psql /usr/bin/pg_isready; do [ -e "$tool" ] || rm -f "$tool"; done
                apart
            else
                package=$(rpm -qf --qf '%{NAME}' /usr/lib/systemd/system/postgresql.service 2> /dev/null) && dnf remove -y --noautoremove "$package" > /dev/null 2>&1
                rm -rf /var/lib/pgsql/data.coresmith-* /var/lib/pgsql/data.next
            fi
        }

        BASH;

    public const FACTS = <<<'BASH'
        echo "@@facts $(uname -m) $(getconf GNU_LIBC_VERSION | awk '{ print $2 }')"
        for place in /var/lib/postgresql /var/lib/pgsql /var/lib; do [ ! -d "$place" ] || break; done
        df -P -B1 "$place" | awk 'NR == 2 { printf "@@disk %.0f %.0f\n", $3 + $4, $3 }'
        ask -d postgres -c "SELECT '@@engine ' || current_setting('server_version_num')::int / 10000 || ' ' || pg_is_in_recovery()::int || ' ' || (SELECT sum(pg_database_size(oid)) FROM pg_database)::bigint || ' ' || (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default', 'pg_global')) || ' ' || current_setting('wal_level')" -c "SELECT '@@least ' || name || ' ' || setting FROM pg_settings WHERE name IN ('max_connections', 'max_worker_processes', 'max_wal_senders', 'max_prepared_transactions', 'max_locks_per_transaction')" 2> /dev/null
        live=$(ask -d postgres -c "SELECT current_setting('server_version_num')::int / 10000" 2> /dev/null)
        if [ -n "$live" ]; then
            [ "$(readlink -f "$(ask -d postgres -c 'SHOW data_directory')")" = "$(readlink -f "$(held "$live")")" ] || echo '@@elsewhere'
            ! mountpoint -q "$(held "$live")" || echo '@@mounted'
        fi
        copy=$(copied)
        [ -z "$copy" ] || echo "@@copy $(du -sxB1 "$(held "$copy")" | cut -f 1)"
        for base in $(ask -d postgres -c 'SELECT datname FROM pg_database WHERE datallowconn' 2> /dev/null); do ask -d "$base" -c "SELECT '@@extension ' || extname FROM pg_extension"; done 2> /dev/null | sort -u
        exit 0
        BASH;

    public const ALLOW = <<<'BASH'
        major=$1 keep=$2
        read -r password
        said=$(ask -d postgres 2>&1 << SQL
        SET log_statement = 'none'; SET log_min_duration_statement = -1; SET log_min_error_statement = 'panic';
        DO \$\$ BEGIN
            IF to_regrole('coresmith_replica') IS NULL THEN CREATE ROLE coresmith_replica; COMMENT ON ROLE coresmith_replica IS 'Coresmith replica';
            ELSIF shobj_description(to_regrole('coresmith_replica'), 'pg_authid') IS DISTINCT FROM 'Coresmith replica' THEN RAISE EXCEPTION 'someone else has a role called coresmith_replica'; END IF;
        END \$\$;
        ALTER ROLE coresmith_replica WITH LOGIN REPLICATION NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT CONNECTION LIMIT 8 PASSWORD '$password';
        ALTER SYSTEM SET max_slot_wal_keep_size = '${keep}MB';
        SELECT pg_reload_conf();
        SELECT pg_drop_replication_slot(slot_name) FROM pg_replication_slots WHERE slot_name = 'coresmith_replica' AND wal_status = 'lost' AND NOT active;
        SELECT pg_create_physical_replication_slot('coresmith_replica', true) WHERE NOT EXISTS (SELECT FROM pg_replication_slots WHERE slot_name = 'coresmith_replica');
        SQL
        ) || { say "refused $(printf '%s\n' "$said" | grep -m 1 'ERROR:')"; exit 3; }
        pass=$(echo ~postgres)/coresmith-replica.pass
        install -o postgres -g postgres -m 600 /dev/null "$pass.next" && printf '*:5432:*:coresmith_replica:%s\n' "$password" > "$pass.next" && lasting "$pass.next" "$pass"
        signs() { runuser -u postgres -- env PGPASSFILE="$pass" PGCONNECT_TIMEOUT=10 "$(bins "$major")/psql" -XAtq "host=127.0.0.1 port=5432 user=coresmith_replica sslmode=disable replication=true$(proven "$major")" -c 'IDENTIFY_SYSTEM'; }
        if ! signs > /dev/null 2>&1; then
            hba=$(readlink -f "$(ask -d postgres -c 'SHOW hba_file')")
            cp -p "$hba" "$hba.coresmith" && { printf 'host replication coresmith_replica 127.0.0.1/32 scram-sha-256\n'; sed '/^host replication coresmith_replica /d' "$hba"; } > "$hba.coresmith" && lasting "$hba.coresmith" "$hba"
            ask -d postgres -c 'SELECT pg_reload_conf()' > /dev/null; sleep 1
            said=$(signs 2>&1) || { say "refused $(printf '%s\n' "$said" | tail -n 1)"; exit 3; }
        fi
        sync
        say allowed
        BASH;

    public const CLEAR = <<<'BASH'
        major=$1
        while read -r version name port status; do
            if [ -z "$version" ] || { [ "$name" = main ] && ours "$version"; }; then continue; fi
            [ "$status" = online ] && bare "$port" || { say "taken $version"; exit 3; }
            if [ "$version $name" = "$major main" ]; then claims "$major"; else drops "$version" "$name"; fi
        done <<< "$(here)"
        BASH;

    public const COPY = <<<'BASH'
        umask 077
        major=$1 host=$2 least=$3 aside=$4 tight=$5
        mkdir -p "$work"
        data=$(held "$major") bin=$(bins "$major") pass=$(echo ~postgres)/coresmith-replica.pass keeps=
        next="$data.next"
        failed() {
            rm -rf "${next:?}"
            if [ -n "$keeps" ]; then systemctl start "$(unit "$keeps")"; echo "failed kept $*" > "$work/said"; else echo "failed $*" > "$work/said"; fi
            exit 1
        }
        echo copying > "$work/said"
        makes "$major" || failed "PostgreSQL $major isn't installed"
        earlier=$(copied)
        read -r port status <<< "$(here | awk -v version="$major" '$1 == version && $2 == "main" { print $3, $4 }')"
        if [ "$aside" != 1 ] && [ -s "$data/PG_VERSION" ] && [ ! -f "$data/standby.signal" ]; then
            if [ "$status" = online ]; then bare "$port"; else ours "$major"; fi || failed "PostgreSQL here holds databases by now, so Coresmith left them alone"
        fi
        [ "$aside" = 1 ] || [ "$tight" = 1 ] || keeps=$earlier
        for version in $earlier "$major"; do systemctl stop "$(unit "$version")" 2> /dev/null; done
        if [ "$aside" != 1 ]; then
            claims "$major"
            if [ -z "$keeps" ]; then
                [ -z "$earlier" ] || [ "$earlier" = "$major" ] || drops "$earlier" main
                rm -rf "${data:?}"
            fi
        fi
        rm -rf "${next:?}"
        install -d -o postgres -g postgres -m 700 "$(dirname "$data")" "$next"
        chmod 755 "$(dirname "$data")" 2> /dev/null
        runuser -u postgres -- env PGPASSFILE="$pass" "$bin/pg_basebackup" -d "host=$host port=5432 user=coresmith_replica application_name=coresmith_replica connect_timeout=20 sslmode=disable$(proven "$major")" -D "$next" -X stream -S coresmith_replica -c fast > "$work/log" 2>&1 || failed "$(grep -iE 'error|fatal|could not|denied' "$work/log" | tail -n 1)"
        {
            echo
            cat "$least"
            archives
            printf "hot_standby = 'on'\nhot_standby_feedback = 'on'\n"
            printf "primary_conninfo = 'host=%s port=5432 user=coresmith_replica application_name=coresmith_replica connect_timeout=10 sslmode=disable keepalives_idle=10 keepalives_interval=5 keepalives_count=3 passfile=%s%s'\nprimary_slot_name = 'coresmith_replica'\n" "$host" "$pass" "$(proven "$major")"
        } >> "$next/postgresql.auto.conf"
        install -o postgres -g postgres -m 600 /dev/null "$next/standby.signal"
        chown -R postgres:postgres "$next"
        if [ "$aside" = 1 ] && [ -s "$data/PG_VERSION" ]; then
            touch "$data"
            mv "$data" "$data.coresmith-$(date +%s)" || failed "the data from before the switch couldn't be set aside"
        fi
        rm -rf "${data:?}"
        [ ! -e "$data" ] || failed "$data is a disk of its own"
        mv "$next" "$data" || failed "the copy couldn't take its place"
        claims "$major"
        ! command -v restorecon > /dev/null || restorecon -R "$data"
        ! command -v pg_conftool > /dev/null || pg_conftool "$major" main set port 5432
        [ -z "$keeps" ] || [ "$keeps" = "$major" ] || drops "$keeps" main
        keeps=
        began=$(date +%s)
        boots "$major" auto
        sync
        systemctl reset-failed "$(unit "$major")" 2> /dev/null
        systemctl start "$(unit "$major")"
        comes_up "$major" 21600 || failed "$(logged "$major" "$began")"
        echo "$major" > "$work/ours"
        sync
        echo "done $(date +%s)" > "$work/said"
        BASH;

    public const GUARD = <<<'BASH'
        export LC_ALL=C
        bin=$1 data=$2 other=$3 tries=$4 proven=' require_auth=scram-sha-256'
        [ ! -e "$data/standby.signal" ] || exit 0
        case "$("$bin/psql" --version | grep -oE '[0-9]+' | head -n 1)" in 1[0-5]) proven= ;; esac
        mine=$({ "$bin/pg_controldata" "$data" | awk -F: '/^Latest checkpoint.s TimeLineID/ { print $2 + 0 }'; for file in "$data"/pg_wal/*.history; do [ ! -e "$file" ] || echo $((16#$(basename "$file" .history))); done; } | sort -n | tail -n 1)
        [ "${mine:-0}" -gt 0 ] || exit 0
        for try in $(seq "$tries"); do
            theirs=$(runuser -u postgres -- env PGPASSFILE=~postgres/coresmith-replica.pass PGCONNECT_TIMEOUT=2 "$bin/psql" -XAtq "host=$other port=5432 user=coresmith_replica sslmode=disable replication=true$proven" -c 'IDENTIFY_SYSTEM' 2> /dev/null | cut -d '|' -f 2)
            case "$theirs" in
                '' | *[!0-9]*) [ "$try" = "$tries" ] || sleep 2 ;;
                *) [ "$theirs" -gt "$mine" ] || exit 0; echo 'Another server has taken over these databases, so PostgreSQL stays off here.'; exit 77 ;;
            esac
        done
        exit 0

        BASH;

    public const WATCH = <<<'BASH'
        major=$1 other=$2 guard=/usr/local/bin/coresmith-replica-guard units=/etc/systemd/system
        one=$(unit "$major"); bin=$(bins "$major"); data=$(held "$major")
        cat > "$guard.next" && chmod 755 "$guard.next" && lasting "$guard.next" "$guard" || exit 1
        mkdir -p "$units/$one.service.d"
        printf '[Service]\nExecCondition=+/bin/bash -c "[ ! -s %s ] || /bin/bash %s %s %s %s 8; [ $$? -ne 77 ] || exit 77"\n' "$guard" "$guard" "$bin" "$data" "$other" > "$units/$one.service.d/coresmith-replica.next"
        for drop in "$units"/postgresql*.service.d/coresmith-replica.conf; do [ ! -e "$drop" ] || [ "$drop" = "$units/$one.service.d/coresmith-replica.conf" ] || rm -f "$drop"; done
        lasting "$units/$one.service.d/coresmith-replica.next" "$units/$one.service.d/coresmith-replica.conf"
        printf '[Unit]\nDescription=Keep PostgreSQL off after another server took over\n\n[Service]\nType=oneshot\nExecStart=/bin/bash -c "[ -s %s ] && systemctl is-active --quiet %s || exit 0; /bin/bash %s %s %s %s 1; [ $$? -ne 77 ] || systemctl stop %s"\n' "$guard" "$one" "$guard" "$bin" "$data" "$other" "$one" > "$units/coresmith-replica-guard.service"
        printf '[Unit]\nDescription=Ask the other server every 15 seconds whether it took over\n\n[Timer]\nOnActiveSec=15\nOnUnitActiveSec=15\nAccuracySec=1\n\n[Install]\nWantedBy=timers.target\n' > "$units/coresmith-replica-guard.timer"
        systemctl daemon-reload
        systemctl enable --quiet --now coresmith-replica-guard.timer
        sync
        BASH;

    public const LOOK = <<<'BASH'
        ask -d postgres -c "SELECT '@@live ' || (NOT pg_is_in_recovery())::int || ' ' || (current_setting('server_version_num')::int / 10000)"
        ask -d postgres -c "SELECT '@@follows ' || r.state || ' ' || pg_wal_lsn_diff(pg_current_wal_lsn(), r.replay_lsn)::bigint || ' ' || coalesce(extract(epoch FROM r.replay_lag), 0)::numeric(12, 3) FROM pg_stat_replication r WHERE r.application_name = 'coresmith_replica' AND r.state IN ('streaming', 'catchup') AND NOT pg_is_in_recovery() ORDER BY r.backend_start DESC LIMIT 1"
        ask -d postgres -c "SELECT '@@slot ' || coalesce(wal_status, 'none') FROM pg_replication_slots WHERE slot_name = 'coresmith_replica'"
        ask -d postgres -c "SELECT '@@copied ' || coalesce(backup_streamed, 0) || ' ' || coalesce(backup_total, 0) FROM pg_stat_progress_basebackup LIMIT 1"
        exit 0
        BASH;

    public const LOOK_AT_REPLICA = <<<'BASH'
        major=$1
        if systemctl is-active --quiet coresmith-replica-copy; then echo '@@copying'; elif [ -s "$work/said" ]; then sed 's/^/@@copy /' "$work/said"; fi
        ask -d postgres -c "SELECT '@@replica ' || pg_is_in_recovery()::int || ' ' || coalesce(extract(epoch FROM pg_last_xact_replay_timestamp()), 0)::bigint || ' ' || (SELECT count(*) FROM pg_stat_wal_receiver WHERE status = 'streaming')" 2> /dev/null || echo '@@down'
        said=$(logged "$major" "$(($(date +%s) - 180))")
        [ -z "$said" ] || echo "@@said $said"
        exit 0
        BASH;

    public const STOP = <<<'BASH'
        major=$1; locks "$2" "$3" "$4"
        [ "$(ask -d postgres -c 'SELECT pg_is_in_recovery()')" = f ] || { say elsewhere; exit 3; }
        systemctl stop "$(unit "$major")"
        state=$("$(bins "$major")/pg_controldata" "$(held "$major")")
        case "$state" in
            *'shut down'$'\n'*) say "stopped $(awk '/^Latest checkpoint location/ { print $4 }' <<< "$state")" ;;
            *) systemctl start "$(unit "$major")"; answers 120 || say down; say unclean; exit 3 ;;
        esac
        BASH;

    public const FENCE = <<<'BASH'
        systemctl stop "$(unit "$1")"
        ! systemctl is-active --quiet "$(unit "$1")" && say fenced
        BASH;

    public const PROMOTE = <<<'BASH'
        major=$1 upto=$2 keep=$3
        follows=$(ask -d postgres -c 'SELECT pg_is_in_recovery()')
        [ "$follows" = t ] || { [ "$upto $follows" = '- f' ] && [ "$(ask -d postgres -c "SELECT shobj_description(to_regrole('coresmith_replica'), 'pg_authid')")" = 'Coresmith replica' ]; } || { say elsewhere; exit 3; }
        if [ "$upto" != - ]; then
            for try in $(seq 120); do [ "$(ask -d postgres -c "SELECT pg_last_wal_replay_lsn() > '$upto'::pg_lsn")" = t ] && break; sleep 0.5; done
            [ "$(ask -d postgres -c "SELECT pg_last_wal_replay_lsn() > '$upto'::pg_lsn")" = t ] || { say behind; exit 3; }
        fi
        [ "$follows" = f ] || [ ! -d ~postgres/coresmith-log ] || find ~postgres/coresmith-log -name '*.gz' -delete
        [ "$follows" = f ] || [ "$(ask -d postgres -c 'SELECT pg_promote(true, 60)')" = t ] || { say "refused $(logged "$major" "$(($(date +%s) - 150))")"; exit 3; }
        last=$(ask -d postgres -c 'SELECT coalesce(extract(epoch FROM pg_last_xact_replay_timestamp()), 0)::bigint')
        ask -d postgres -c 'ALTER SYSTEM RESET primary_conninfo' -c 'ALTER SYSTEM RESET primary_slot_name' -c 'ALTER SYSTEM RESET hot_standby_feedback' -c "ALTER SYSTEM SET max_slot_wal_keep_size = '${keep}MB'" -c 'SELECT pg_reload_conf()' -c "SELECT pg_create_physical_replication_slot('coresmith_replica', true) WHERE NOT EXISTS (SELECT FROM pg_replication_slots WHERE slot_name = 'coresmith_replica')" > /dev/null
        rm -f "$work/ours" "$work/said"
        sync
        say "live $last"
        BASH;

    public const AGAIN = <<<'BASH'
        major=$1
        systemctl start "$(unit "$major")"
        answers 240 || { say down; exit 3; }
        BASH;

    public const READY = <<<'BASH'
        data=$(held "$1")
        [ -e "$data/standby.signal" ] || exit 0
        wanted=$(archives)
        [ "$(tail -n "$(wc -l <<< "$wanted")" "$data/postgresql.auto.conf")" = "$wanted" ] || { echo; echo "$wanted"; } >> "$data/postgresql.auto.conf"
        BASH;

    public const FOLLOW = <<<'BASH'
        major=$1 host=$2
        data=$(held "$major") pass=$(echo ~postgres)/coresmith-replica.pass began=$(date +%s)
        mkdir -p "$work" && echo "$major" > "$work/ours"
        {
            echo
            archives
            printf "hot_standby_feedback = 'on'\nprimary_conninfo = 'host=%s port=5432 user=coresmith_replica application_name=coresmith_replica connect_timeout=10 sslmode=disable keepalives_idle=10 keepalives_interval=5 keepalives_count=3 passfile=%s%s'\nprimary_slot_name = 'coresmith_replica'\n" "$host" "$pass" "$(proven "$major")"
        } >> "$data/postgresql.auto.conf"
        install -o postgres -g postgres -m 600 /dev/null "$data/standby.signal"
        systemctl start "$(unit "$major")"
        answers 240 || { say "refused $(logged "$major" "$began")"; exit 3; }
        ask -d postgres -c "SELECT pg_drop_replication_slot(slot_name) FROM pg_replication_slots WHERE slot_name = 'coresmith_replica' AND NOT active" > /dev/null
        sync
        say follows
        BASH;

    public const RELEASE = <<<'BASH'
        releases
        BASH;

    public const FORBID = <<<'BASH'
        major=$1
        systemctl disable --now coresmith-replica-guard.timer 2> /dev/null
        rm -f /etc/systemd/system/postgresql*.service.d/coresmith-replica.conf /etc/systemd/system/coresmith-replica-guard.service /etc/systemd/system/coresmith-replica-guard.timer "$(echo ~postgres)/coresmith-replica.pass"
        systemctl daemon-reload
        rm -f /usr/local/bin/coresmith-replica-guard
        hba=$(ask -d postgres -c 'SHOW hba_file') && sed -i --follow-symlinks '/^host replication coresmith_replica /d' "$hba"
        releases && ask -d postgres -c 'ALTER SYSTEM RESET max_slot_wal_keep_size' -c 'SELECT pg_reload_conf()' -c 'DROP ROLE IF EXISTS coresmith_replica' > /dev/null
        BASH;

    public const FORGET = <<<'BASH'
        major=$1 left=$2
        [ "$left" = 1 ] || [ -s "$work/ours" ] || { say elsewhere; exit 3; }
        systemctl stop coresmith-replica-copy 2> /dev/null
        systemctl disable --now coresmith-replica-guard.timer 2> /dev/null
        versions=$({ cat "$work/ours" 2> /dev/null; echo "$major"; } | sort -u)
        for version in $versions; do uninstalls "$version"; done
        rm -f /etc/systemd/system/postgresql*.service.d/coresmith-replica.conf /etc/systemd/system/coresmith-replica-guard.service /etc/systemd/system/coresmith-replica-guard.timer /usr/local/bin/coresmith-replica-guard
        systemctl daemon-reload
        rm -f "$(echo ~postgres)/coresmith-replica.pass" /var/coresmith/replica/ours /var/coresmith/replica/said /var/coresmith/replica/log /var/coresmith/replica/least /var/coresmith/replica/copy /var/coresmith/replica/archive /usr/local/bin/coresmith-keep-log
        rm -rf /var/coresmith/history
        rmdir /var/coresmith/replica 2> /dev/null
        exit 0
        BASH;

    public const SWEEP = <<<'BASH'
        major=$1 days=$2
        data=$(held "$major")
        find "$(dirname "$data")" -maxdepth 1 -type d -name "$(basename "$data").coresmith-*" -mmin "+$((days * 1440))" -exec rm -rf {} +
        BASH;
}
