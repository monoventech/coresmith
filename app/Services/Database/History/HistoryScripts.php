<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

final class HistoryScripts
{
    public const TOOL = '/usr/local/bin/coresmith-keep-log';

    public const WORK = '/var/coresmith/history';

    public const UNIT = 'coresmith-history-copy';

    public const MOST_WAITING_KB = 2_097_152;

    public const DISK_AGAIN = 85;

    public const PIECE_BYTES = 67_108_864;

    public const MOST_PIECES = 1000;

    public const PORT = 5499;

    public const REBUILD_SECONDS = 2340;

    public const KEEP = <<<'BASH'
        #!/bin/bash
        set -eu
        umask 077
        spool=~postgres/coresmith-log
        mkdir -p "$spool"
        case "$2" in *.backup) cat "$1" > "$spool/label"; exit 0 ;; esac
        if [ -e "$spool/gap" ] || [ -e "$spool/$2.gz" ]; then exit 0; fi
        waiting=$(du -sk "$spool" | cut -f 1)
        full=$(df -P "$spool" | awk 'NR == 2 { sub(/%/, "", $5); print $5 }')
        if [ "$waiting" -gt "$3" ] || [ "$full" -ge 90 ]; then : > "$spool/gap"; exit 0; fi
        trap 'rm -f "$spool/.$2"' EXIT
        gzip -3 < "$1" > "$spool/.$2"
        touch -r "$1" "$spool/.$2"
        sync "$spool/.$2"
        mv "$spool/.$2" "$spool/$2.gz"

        BASH;

    public const LOOK = <<<'BASH'
        cd /
        spool=~postgres/coresmith-log work=$1
        echo "@@now $(date +%s)"
        runuser -u postgres -- env PGCONNECT_TIMEOUT=5 PGOPTIONS='-c search_path=pg_catalog' psql -XAtq -d postgres -c "SELECT '@@archiver ' || current_setting('archive_mode') || ' ' || failed_count || ' ' || coalesce(extract(epoch FROM last_failed_time)::bigint, 0) || ' ' || coalesce(extract(epoch FROM last_archived_time)::bigint, 0) || ' ' || current_setting('server_version_num') || ' ' || (SELECT sum(pg_database_size(oid)) FROM pg_database) || ' ' || (SELECT count(*) FROM pg_ls_dir('pg_wal/archive_status') AS file WHERE file LIKE '%.ready') FROM pg_stat_archiver" 2>/dev/null
        find "$spool" -maxdepth 1 -type f -name '[0-9A-F]*.gz' -printf '%T@ %f %s\n' 2>/dev/null | sort -n | awk -v most="$2" '
            { total++; if (total <= most) { sub(/\.gz$/, "", $2); printf "@@piece %s %s %d\n", $2, $3, $1 } }
            END { print "@@waiting " total + 0 }'
        [ ! -e "$spool/gap" ] || echo '@@gap'
        df -P "$spool" 2>/dev/null | awk 'NR == 2 { sub(/%/, "", $5); print "@@disk " $5 }'
        if systemctl is-active --quiet "$3"; then echo '@@copying'; elif [ -s "$work/said" ]; then sed 's/^/@@copy /' "$work/said"; fi
        exit 0
        BASH;

    public const SHIP = <<<'BASH'
        cd /
        spool=~postgres/coresmith-log
        curl --fail-early --config "$1" 2> "$1.said" | while read -r tag name code; do
            [ "$tag" = put ] || continue
            case "$code" in 2??) rm -f "$spool/$name.gz"; echo "@@sent $name" ;; *) echo "@@refused $code" ;; esac
        done
        tail -n 3 "$1.said" | sed 's/^/@@said /'
        rm -f "$1" "$1.said"
        BASH;

    public const COPY = <<<'BASH'
        set -o pipefail
        umask 077
        cd /
        work=$1 label=$2 pace=$3 bytes=$4
        export work LC_ALL=C SHELL=/bin/bash
        rm -f "$work"/said "$work"/sent "$work"/base "$work"/piece.*
        : > "$work/problems"
        df -P -k "$work" | awk -v need=$((bytes / 1024)) 'NR == 2 { exit !($4 > 2 * need && ($3 + need) * 100 < 88 * ($3 + $4)) }' || { echo 'failed there is not enough free space on the disk' > "$work/said"; exit 1; }
        bin=$(dirname "$(readlink -f "/proc/$(head -n 1 "$(runuser -u postgres -- psql -XAtq -d postgres -c 'SHOW data_directory')/postmaster.pid")/exe")")
        runuser -u postgres -- "$bin/pg_basebackup" -D - -Ft -X none -c "$pace" -l "$label" --no-manifest 2> "$work/base" | gzip -1 | split -b "$bytes" --numeric-suffixes=1 -a 5 --filter='
            at=$((10#${FILE#piece.}))
            url=$(sed -n "${at}p" "$work/addresses")
            [ -n "$url" ] || { echo "there were more pieces than addresses" > "$work/problems"; exit 1; }
            cat > "$work/$FILE" && printf "url = \"%s\"\n" "$url" | curl --fail --silent --show-error --retry 3 --connect-timeout 20 --speed-limit 1 --speed-time 120 --config - --upload-file "$work/$FILE" 2> "$work/problems"
            code=$?
            [ $code -ne 0 ] || wc -c < "$work/$FILE" >> "$work/sent"
            rm -f "$work/$FILE"
            exit $code' - piece. 2>> "$work/problems"
        code=$?
        at=$(date +%s)
        from=$(awk -v label="LABEL: $label" '/^START WAL LOCATION: / { sub(/.*[(]file /, ""); sub(/[)].*/, ""); file = $0 } $0 == label { ours = 1 } END { if (ours) print file }' ~postgres/coresmith-log/label 2> /dev/null)
        if [ $code -eq 0 ] && [ -n "$from" ]; then
            echo "done $at $from $(tr '\n' ',' < "$work/sent")" > "$work/said"
        else
            echo "failed $(cat "$work/base" "$work/problems" | grep -iE 'error|fatal|denied|failed|curl|cannot|pieces' | tail -n 1)" > "$work/said"
        fi
        rm -f "$work/addresses" "$work/sent" "$work/base" "$work/problems" "$0"
        BASH;

    public const FETCH = <<<'BASH'
        #!/bin/bash
        here=$(dirname "$0") name=$1 to=$2
        if [ ! -s "$here/log/$name.gz" ]; then
            awk -v name="$name" -v to="$here/log" '$1 == name { on = 1 } on && n < 32 { if (n++) print "next"; printf "url = \"%s\"\noutput = \"%s/%s.part\"\nfail\nsilent\nshow-error\nretry = 5\nconnect-timeout = 20\nspeed-limit = 1\nspeed-time = 120\n", $2, to, $1 }' "$here/addresses" > "$here/next"
            [ -s "$here/next" ] || exit 1
            curl --fail-early --config "$here/next" || exit 200
            for part in "$here"/log/*.part; do mv "$part" "${part%.part}.gz"; done
        fi
        gunzip -c "$here/log/$name.gz" > "$to" || exit 200
        rm -f "$here/log/$name.gz"
        echo "$name" > "$here/last"

        BASH;

    public const REBUILD = <<<'BASH'
        set -o pipefail
        umask 077
        cd /
        plans=$1 moment=$2 database=$3 out=$4 most=$5 major=$6 port=$7
        work=~postgres/coresmith-$(basename "$plans")
        bin="/usr/lib/postgresql/$major/bin"
        [ -x "$bin/postgres" ] || bin=$(dirname "$(readlink -f "$(command -v postgres || echo /usr/bin/postgres)")")
        as() { runuser -u postgres -- env LC_ALL=C "$@"; }
        ask() { as "$bin/psql" -XAtq -h "$work" -p "$port" "$@" 2>/dev/null; }
        stop() { echo "@@stopped $1"; exit 1; }
        room() { df -P -B1 "$1" | awk -v most="$most" 'NR == 2 { r = int(($3 + $4) * most / 100) - $3; printf "%.0f", (r > 0 ? r : 0) }'; }
        clear() { [ ! -s "$work/data/postmaster.pid" ] || as "$bin/pg_ctl" -D "$work/data" -m immediate stop > /dev/null 2>&1; rm -rf "$work"; }
        "$bin/postgres" --version 2>/dev/null | grep -q " $major[. ]" || "$bin/postgres" --version 2>/dev/null | grep -q " $major\$" || stop gone
        clear
        trap 'clear; rm -rf "$plans"' EXIT
        install -d -o postgres -g postgres -m 700 "$work" "$work/data" "$work/log"
        while read -r size url; do
            printf 'url = "%s"\n' "$url" | curl --fail --silent --show-error --retry 5 --connect-timeout 20 --speed-limit 1 --speed-time 120 --config - -o "$plans/piece" || exit 1
            [ "$(wc -c < "$plans/piece")" = "$size" ] || exit 1
            cat "$plans/piece"
        done < "$plans/copy" | gunzip | as tar -x -C "$work/data" || stop copy
        rm -f "$plans/piece"
        install -o postgres -g postgres -m 600 "$plans/log" "$work/addresses"
        install -o postgres -g postgres -m 700 "$plans/fetch" "$work/fetch"
        for file in postgresql.conf pg_hba.conf pg_ident.conf recovery.signal; do install -o postgres -g postgres -m 600 /dev/null "$work/data/$file"; done
        rm -f "$work/data/postgresql.auto.conf"
        echo 'local all all trust' > "$work/data/pg_hba.conf"
        cat > "$work/data/postgresql.conf" <<CONF
        restore_command = '$work/fetch "%f" "%p"'
        recovery_target_time = '$moment'
        recovery_target_action = 'promote'
        listen_addresses = ''
        unix_socket_directories = '$work'
        port = $port
        hot_standby = off
        shared_buffers = 64MB
        maintenance_work_mem = 64MB
        fsync = off
        autovacuum = off
        logging_collector = off
        CONF
        up() {
            as "$bin/pg_ctl" -D "$work/data" -W -l "$work/said" start > /dev/null 2>&1
            for try in $(seq 100); do [ ! -s "$work/data/postmaster.pid" ] || break; sleep 0.1; done
            while ! ask -d postgres -c 'SELECT 1' > /dev/null; do
                [ "$(room "$work")" != 0 ] || stop full
                as "$bin/pg_ctl" -D "$work/data" status > /dev/null 2>&1 || return 1
                sleep 1
            done
        }
        broke() { grep -E 'FATAL|PANIC|ERROR' "$work/said" | tail -n 1 | sed 's/^.*\(FATAL\|PANIC\|ERROR\): */@@said /'; stop log; }
        if ! up; then
            [ "$(cat "$work/last" 2>/dev/null)" = "$(tail -n 1 "$plans/log" | cut -d ' ' -f 1)" ] || broke
            sed -i '/^recovery_target/d' "$work/data/postgresql.conf"
            rm -f "$work/said"
            up || broke
        fi
        [ "$(ask -d postgres -c "SELECT count(*) FROM pg_database WHERE datname = '$database'")" = 1 ] || stop missing
        free=$(room "$(dirname "$out")") && free=${free:-9000000000000000}
        [ "$free" != 0 ] || stop full
        as "$bin/pg_dump" -h "$work" -p "$port" --no-owner --no-acl "$database" | gzip | head -c "$free" > "$out"
        code=$? size=$(wc -c < "$out")
        [ "$size" -lt "$free" ] || { rm -f "$out"; stop full; }
        [ $code -eq 0 ] || { rm -f "$out"; stop dump; }
        echo "@@size $size"
        BASH;

    public const OFF = <<<'BASH'
        cd /
        systemctl stop "$2" 2>/dev/null
        sleep 1
        rm -rf ~postgres/coresmith-log "$1" "$3"
        BASH;

    public const SWEEP = <<<'BASH'
        cd /
        { find ~postgres -maxdepth 1 -name 'coresmith-back-*' -mmin +180; find "$1" -maxdepth 1 -name 'back-*' -mmin +180; } 2>/dev/null | while read -r old; do
            pid=$(head -n 1 "$old/data/postmaster.pid" 2>/dev/null)
            [ -z "$pid" ] || [ "$(readlink "/proc/$pid/cwd")" != "$old/data" ] || kill -QUIT "$pid"
            rm -rf "$old"
        done
        BASH;

    public static function pieceBytes(int $bytes): int
    {
        return max(self::PIECE_BYTES, (int) ceil($bytes / self::MOST_PIECES / 1_048_576) * 1_048_576);
    }
}
