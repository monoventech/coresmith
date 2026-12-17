<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

final class MysqlHistoryScripts
{
    public const WORK = '/var/coresmith/history-mysql';

    public const UNIT = 'coresmith-history-mysql';

    public const CUT_BYTES = 67_108_864;

    private const BEGIN = <<<'BASH'
        cd /
        umask 077
        work=/var/coresmith/history-mysql unit=coresmith-history-mysql home=/var/lib/mysql-files
        ask() { timeout 30 mysql --protocol=socket --connect-timeout=5 -NB -e "$1" 2> /dev/null; }
        values=$(ask "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('log_bin', 'binlog_format', 'log_bin_basename', 'datadir', 'plugin_dir', 'version', 'binlog_encryption', 'encrypt_binlog')")
        value() { awk -F '\t' -v name="$1" '$1 == name { print $2 }' <<< "$values"; }
        base=$(value log_bin_basename) folder=$(dirname "$(value log_bin_basename)")
        maria() { case "$(value version)" in *[Mm]aria*) return 0 ;; esac; return 1; }
        ours() { [ "${base##*/}" = coresmith-log ]; }
        born() { od -An -tu4 -j4 -N4 "$folder/$1" 2> /dev/null | tr -d ' '; }
        newest() { ask 'SHOW BINARY LOGS' | tail -n 1 | cut -f 1; }
        weight() { local kb; kb=$(du -sk --exclude="${base##*/}.[0-9]*" --exclude='#innodb_*' --exclude='ibtmp*' --exclude='ib_logfile*' "$(value datadir)" 2> /dev/null | cut -f 1); echo "${kb:-0}"; }
        odd() {
            local kept="'InnoDB'"
            ! maria || kept="'InnoDB', 'Aria', 'MyISAM', 'MRG_MyISAM', 'CSV'"
            ask "SELECT CONCAT(TABLE_SCHEMA, '.', TABLE_NAME, ' ', ENGINE) FROM information_schema.TABLES WHERE TABLE_TYPE = 'BASE TABLE' AND TABLE_SCHEMA NOT IN ('mysql', 'sys', 'performance_schema', 'information_schema') AND ENGINE NOT IN ($kept) LIMIT 1"
        }
        elsewhere() { [ "$(ask "SELECT COUNT(*) FROM information_schema.FILES WHERE FILE_NAME LIKE '/%'")" != 0 ] || [ -n "$(find "$(readlink -f "$(value datadir)")" -mindepth 1 -maxdepth 2 \( -name '*.isl' -o -type l \) -print -quit)" ]; }

        BASH;

    public const STATE = self::BEGIN . <<<'BASH'
        [ -n "$values" ] || exit 1
        echo "@@log $(value log_bin) $(value binlog_format)"
        ! ours || echo '@@ours'
        [ "$(value binlog_encryption)$(value encrypt_binlog)" != ON ] || echo '@@hidden'
        [ -z "$({ ask 'SHOW MASTER STATUS' || ask 'SHOW BINARY LOG STATUS'; } | cut -f 3,4 | tr -d '\t\n')" ] || echo '@@partial'
        if maria; then command -v mariadb-backup > /dev/null || echo '@@install'; else [ -e "$(value plugin_dir)/mysql_clone.so" ] || echo '@@bare'; fi
        ! elsewhere || echo '@@elsewhere'
        odd | sed 's/^/@@table /'
        BASH;

    public const INSTALL = self::BEGIN . <<<'BASH'
        said=$(mktemp)
        if command -v apt-get > /dev/null; then
            export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
            get() { apt-get -o DPkg::Lock::Timeout=300 install -y --no-install-recommends "$1"; }
            same=mariadb-backup=$(dpkg-query -W -f='${Version}' mariadb-server)
            { get "$same" || { apt-get -o DPkg::Lock::Timeout=300 update && { get "$same" || get mariadb-backup; }; }; } > "$said" 2>&1
        else
            server=$(rpm -qf --qf '%{NAME}' "$(command -v mariadbd || echo /usr/libexec/mariadbd)")
            dnf install -y --setopt=install_weak_deps=False "${server%-server*}-backup" > "$said" 2>&1
        fi
        command -v mariadb-backup > /dev/null || { grep -m 1 -E '^(E:|Error)' "$said" | sed 's/^/@@said /'; code=1; }
        rm -f "${said:?}"
        exit "${code:-0}"
        BASH;

    public const START = self::BEGIN . <<<'BASH'
        systemctl stop "$unit" 2> /dev/null
        install -d -m 700 "$work"
        ask 'FLUSH BINARY LOGS' || exit 1
        file=$(newest)
        [ -n "$file" ] || exit 1
        echo "$file 0 $(born "$file") 0" > "$work/at"
        rm -f /var/coresmith/history-mysql/gap /var/coresmith/history-mysql/said
        BASH;

    public const LOOK = self::BEGIN . <<<'BASH'
        most=$1 cut=$2
        [ -s "$work/at" ] || : > "$work/gap"
        now=$(date +%s)
        echo "@@now $now"
        logs=$(ask 'SHOW BINARY LOGS' | cut -f 1,2)
        [ "$(value log_bin)" = ON ] && [ "$(value binlog_format)" = ROW ] && [ "$(value binlog_encryption)$(value encrypt_binlog)" != ON ] && keeps=1 || keeps=0
        [ -z "$values" ] || echo "@@engine $keeps 0 0 $(value version | awk -F . '{ print $1 * 100 + $2 }') $(($(weight) * 1024))"
        disk=$(df -P "$folder" 2> /dev/null | awk 'NR == 2 { sub(/%/, "", $5); print $5 }')
        echo "@@disk ${disk:-0}"
        total=0
        if [ -n "$logs" ] && [ ! -e "$work/gap" ]; then
            read -r file from since piece < "$work/at"
            mapfile -t files < <(awk -F '\t' -v name="$file" '$1 == name { on = 1 } on' <<< "$logs")
            size=${files[0]#*$'\t'}
            waiting=$(($(printf '%s\n' "${files[@]}" | awk -F '\t' '{ sum += $2 } END { printf "%.0f", sum }') - from))
            [ "${disk:-0}" -lt 90 ] && allowed=2147483648 || allowed=268435456
            if [ ${#files[@]} = 0 ] || [ "$size" -lt "$from" ] || [ "$(born "$file")" != "$since" ]; then
                : > "$work/gap"
            elif ours && [ "$waiting" -gt "$allowed" ]; then
                : > "$work/gap"
                ask "PURGE BINARY LOGS TO '${files[-1]%%$'\t'*}'"
            else
                for ((at = 0; at < ${#files[@]}; at++)); do
                    IFS=$'\t' read -r name size <<< "${files[at]}"
                    [ $at = 0 ] || from=0
                    [ $((at + 1)) = ${#files[@]} ] && ends=$now || ends=$(born "${files[at + 1]%%$'\t'*}")
                    while [ "$from" -lt "$size" ]; do
                        to=$((from + cut)) until=0
                        [ "$to" -lt "$size" ] || { to=$size; until=$ends; }
                        total=$((total + 1)) piece=$((piece + 1))
                        [ $total -le "$most" ] || break 2
                        printf '@@piece %010d.%010d.%012d-%012d %d %d\n' "$((10#${name##*.}))" "$piece" "$from" "$to" "$((to - from))" "$until"
                        from=$to
                    done
                done
            fi
        fi
        echo "@@waiting $total"
        [ ! -e "$work/gap" ] || echo '@@gap'
        if systemctl is-active --quiet "$unit"; then echo '@@copying'; elif [ -s "$work/said" ]; then sed 's/^/@@copy /' "$work/said"; fi
        exit 0
        BASH;

    public const SHIP = self::BEGIN . <<<'BASH'
        config=$1
        install -d -m 700 "$work/send"
        find /var/coresmith/history-mysql/send -type f -delete
        for name in $(sed -n 's#^upload-file = ".*/\(.*\)\.gz"$#\1#p' "$config"); do
            IFS=.- read -r file piece from to <<< "$name"
            log=$base.$(printf '%06d' "$((10#$file))") from=$((10#$from)) to=$((10#$to))
            [ "$(stat -c %s "$log" 2> /dev/null || echo 0)" -ge "$to" ] || break
            tail -c "+$((from + 1))" "$log" | head -c "$((to - from))" | gzip -3 > "$work/send/$name.gz" || { echo '@@room'; find /var/coresmith/history-mysql/send "${config:?}" -type f -delete; exit 0; }
        done
        curl --fail-early --config "$config" 2> "$work/send/said" | while read -r tag name code; do
            [ "$tag" = put ] || continue
            case "$code" in
                2??)
                    IFS=.- read -r file piece from to <<< "$name"
                    file=${base##*/}.$(printf '%06d' "$((10#$file))")
                    echo "$file $((10#$to)) $(born "$file") $((10#$piece))" > "$work/at.next" && mv "$work/at.next" "$work/at"
                    echo "@@sent $name" ;;
                *) echo "@@refused $code"; break ;;
            esac
        done
        tail -n 3 "$work/send/said" | sed 's/^/@@said /'
        read -r file _ < "$work/at"
        ! ours || ask "PURGE BINARY LOGS TO '$file'"
        find /var/coresmith/history-mysql/send "${config:?}" -type f -delete
        exit 0
        BASH;

    public const COPY = HistoryScripts::SEND . self::BEGIN . <<<'BASH'
        set -o pipefail
        bytes=$2
        export work LC_ALL=C SHELL=/bin/bash
        tidy() { rm -rf /var/lib/mysql-files/coresmith-copy; find /var/coresmith/history-mysql -maxdepth 1 -type f \( -name 'piece.*' -o -name sent -o -name base -o -name problems \) -delete; }
        finish() { echo "$1" > "$work/said"; tidy; rm -f /var/coresmith/history-mysql/addresses /var/coresmith/history-mysql/copy; exit 0; }
        room() { df -P -k "$1" | awk -v need="$2" 'NR == 2 { exit !($4 > 1.1 * need && ($3 + need) * 100 < 88 * ($3 + $4)) }' || finish 'failed there is not enough free space on the disk'; }
        tidy
        : > "$work/problems"
        : > "$work/base"
        [ -d "$home" ] || install -d -o mysql -g mysql -m 700 "$home"
        table=$(odd)
        [ -z "$table" ] || finish "failed table $table"
        ! elsewhere || finish 'failed elsewhere'
        room "$work" "$((bytes / 512))"
        maria || room "$home" "$(weight)"
        ask 'FLUSH BINARY LOGS'
        from=$(newest)
        [ -n "$from" ] || finish 'failed it did not say which log it writes'
        if maria; then
            mariadb-backup --backup --stream=xbstream --user=root --target-dir="$work/ignored" 2> "$work/base" | send
            code=$? at=$(date +%s)
        else
            had=$(ask "SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'clone' AND PLUGIN_STATUS = 'ACTIVE'")
            [ "$had" = 1 ] || mysql --protocol=socket -e "INSTALL PLUGIN clone SONAME 'mysql_clone.so'" 2> "$work/base"
            mysql --protocol=socket -e "CLONE LOCAL DATA DIRECTORY = '$home/coresmith-copy'" 2>> "$work/base"
            code=$? at=$(date +%s)
            [ "$had" = 1 ] || ask 'UNINSTALL PLUGIN clone'
            [ $code != 0 ] || { tar -C "$home/coresmith-copy" -cf - . 2>> "$work/base" | send; code=$?; }
        fi
        [ $code = 0 ] && [ -s "$work/sent" ] || finish "failed $(cat "$work/base" "$work/problems" | grep -iE 'error|denied|failed|curl|cannot|pieces' | tail -n 1)"
        finish "done $at $(printf '%010d' "$((10#${from##*.}))") $(tr '\n' ',' < "$work/sent")"
        BASH;

    public const REBUILD = self::BEGIN . <<<'BASH'
        set -o pipefail
        echo 1000 > /proc/self/oom_score_adj
        plans=$1 moment=$2 database=$3 out=$4 most=$5 major=$6
        engine=coresmith-$(basename "$plans")
        work=$home/$engine
        server=$(command -v mariadbd || command -v mysqld || ls /usr/libexec/mariadbd /usr/libexec/mysqld 2> /dev/null | head -n 1)
        reader=$(command -v mariadb-binlog || command -v mysqlbinlog)
        as() { runuser -u mysql -- env LC_ALL=C "$@"; }
        there() { as mysql --defaults-file="$work/client" -NB -e "$1" 2> /dev/null; }
        stop() { echo "@@stopped $1"; exit 1; }
        broke() { { grep -hE '^ERROR|\[ERROR\]|FATAL|^mysqlbinlog|^mariadb-binlog' "$work/why" "$work/said.err" || cat "$work/why"; } 2> /dev/null | head -n 1 | sed -E 's/^.*(\[ERROR\]|FATAL ERROR:) *(\[[A-Za-z0-9-]+\] *)*//; s/^/@@said /'; stop "$1"; }
        room() { df -P -B1 "$1" | awk -v most="$most" 'NR == 2 { r = int(($3 + $4) * most / 100) - $3; printf "%.0f", (r > 0 ? r : 0) }'; }
        clear() {
            systemctl kill --signal=KILL "$engine" 2> /dev/null
            systemctl stop "$engine" 2> /dev/null
            rm -rf "/var/lib/mysql-files/coresmith-${plans##*/}"
        }
        [ "$("$server" --version 2> /dev/null | sed -E 's/.*Ver ([0-9]+)\.([0-9]+).*/\1 \2/' | awk '{ print $1 * 100 + $2 }')" = "$major" ] || stop gone
        clear
        trap 'clear; rm -rf "${plans:?}"' EXIT
        [ -d "$home" ] || install -d -o mysql -g mysql -m 700 "$home"
        install -d -o mysql -g mysql -m 700 "$work" "$work/data" "$work/log" "$work/none" "$work/tmp"
        unpack() { if maria; then as mbstream -x -C "$work/data"; else as tar -x -C "$work/data"; fi; }
        while read -r size url; do
            printf 'url = "%s"\n' "$url" | curl --fail --silent --show-error --retry 5 --connect-timeout 20 --speed-limit 1 --speed-time 120 --config - -o "$plans/piece" || exit 1
            [ "$(wc -c < "$plans/piece")" = "$size" ] || exit 1
            cat "$plans/piece"
        done < "$plans/copy" | gunzip | unpack || stop copy
        : > "$plans/piece"
        [ -z "$(find "$work/data" \( -name '*.isl' -o -type l \) -print -quit)" ] || stop elsewhere
        for file in server.cnf client first why said.err; do install -o mysql -g mysql -m 600 /dev/null "$work/$file"; done
        ! maria || as mariadb-backup --prepare --use-memory=128M --target-dir="$work/data" > "$work/said.err" 2>&1 || broke start
        pass=Aa1-$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
        printf "DROP USER IF EXISTS 'coresmith_back'@'localhost';\nCREATE USER 'coresmith_back'@'localhost' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON *.* TO 'coresmith_back'@'localhost' WITH GRANT OPTION;\n" "$pass" > "$work/first"
        printf '[client]\nuser=coresmith_back\npassword="%s"\nsocket=%s\nmax_allowed_packet=1G\n' "$pass" "$work/s" > "$work/client"
        {
            ! maria || echo "!include $work/data/backup-my.cnf"
            echo '[mysqld]'
            ask "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('lower_case_table_names', 'innodb_page_size', 'innodb_data_file_path', 'character_set_server', 'collation_server', 'default_storage_engine', 'explicit_defaults_for_timestamp', 'innodb_default_row_format', 'innodb_strict_mode')" | sed 's/\t/ = /'
            printf '%s\n' "datadir = $work/data" "socket = $work/s" "pid_file = $work/pid" "log_error = $work/said.err" "init_file = $work/first" "secure_file_priv = $work/none" "tmpdir = $work/tmp" \
                skip_networking skip_log_bin loose_skip_slave_start loose_skip_replica_start 'event_scheduler = OFF' 'local_infile = OFF' 'loose_mysqlx = OFF' 'loose_persisted_globals_load = OFF' \
                'performance_schema = OFF' 'max_allowed_packet = 1G' 'max_connections = 10' 'innodb_buffer_pool_size = 128M' 'innodb_flush_log_at_trx_commit = 0' 'innodb_doublewrite = 0'
        } > "$work/server.cnf"
        systemd-run --quiet --collect --unit="$engine" --property=User=mysql --property=ProtectSystem=strict --property="ReadWritePaths=$work" --property=ProtectHome=yes --property=PrivateTmp=yes --property=Nice=10 --property=OOMScoreAdjust=1000 --property=LimitNOFILE=65535 --property=RuntimeMaxSec=2700 "$server" --defaults-file="$work/server.cnf" 2> "$work/why" || broke start
        until there 'SELECT 1' > /dev/null; do
            [ "$(room "$work")" != 0 ] || stop full
            systemctl is-active --quiet "$engine" || broke start
            sleep 0.5
        done
        if maria; then
            read -r file position _ < <(cat "$work"/data/*binlog_info)
        else
            { read -r file; read -r position; } < <(awk 'on { print; exit } /\.[0-9]+$/ { print; on = 1 }' "$work/data/#clone/#status_recovery")
            plain=--skip-gtids
        fi
        case "$position" in '' | *[!0-9]*) broke start ;; esac
        first=$((10#${file##*.}))
        turn() {
            as env TZ=UTC "$reader" --no-defaults --base64-output=DECODE-ROWS --start-position="$2" "$1" 2> /dev/null | awk -v moment="$moment" -v from="$(date -u -d "@$moment" +%y%m%d%H%M%S)" -v upto="$(date -u -d "@$((until + 1))" +%y%m%d%H%M%S)" '
                /^# at [0-9]+$/ { at = $3; next }
                !/^#[0-9]+ .*GTID/ { next }
                match($0, /\timmediate_commit_timestamp=[0-9]+/) { if (substr($0, RSTART + 28, 10) + 0 >= moment + 0) { print at; exit } next }
                /\tGTID [0-9]+-[0-9]+-[0-9]+/ { split($2, t, ":"); when = substr($1, 2) sprintf("%02d", t[1]) t[2] t[3]; if (when + 0 >= from + 0 && when + 0 <= upto + 0) { print at; exit } }'
        }
        play() {
            local log=$work/log/$1 from=4 to=
            [ "$((10#$1))" -ge "$first" ] || { : > "$log"; return 0; }
            [ "$((10#$1))" -ne "$first" ] || from=$position
            if [ "$2" = last ]; then
                to=$(turn "$log" "$((sure > from ? sure : from))") || [ -n "$to" ] || broke log
                [ "$to" != "$from" ] || return 0
            fi
            as "$reader" --no-defaults $plain --start-position="$from" ${to:+--stop-position="$to"} "$log" 2>> "$work/why" | as mysql --defaults-file="$work/client" --binary-mode 2>> "$work/why" || broke log
            : > "$log"
        }
        current= sure=4 until=0
        exec 3< "$plans/log"
        while :; do
            names=() raw=0
            : > "$plans/next"
            while [ ${#names[@]} -lt 32 ] && [ $raw -lt 268435456 ] && read -r name at url <&3; do
                printf 'next\nurl = "%s"\noutput = "%s/piece.%d"\nfail\nsilent\nshow-error\nretry = 5\nconnect-timeout = 20\nspeed-limit = 1\nspeed-time = 120\n' "$url" "$plans" ${#names[@]} >> "$plans/next"
                names+=("$name $at") span=${name##*.} raw=$((raw + 10#${span#*-} - 10#${span%-*}))
            done
            [ ${#names[@]} -gt 0 ] || break
            [ "$(room "$work")" != 0 ] || stop full
            curl --fail-early --config <(tail -n +2 "$plans/next") || stop fetch
            for ((each = 0; each < ${#names[@]}; each++)); do
                read -r name at <<< "${names[each]}"
                file=${name%%.*} span=${name##*.}
                if [ "$file" != "$current" ]; then
                    [ -z "$current" ] || play "$current"
                    current=$file sure=4
                    install -o mysql -g mysql -m 600 /dev/null "$work/log/$file"
                fi
                gunzip -c "$plans/piece.$each" >> "$work/log/$file" || stop fetch
                [ "$(stat -c %s "$work/log/$file")" = "$((10#${span#*-}))" ] || stop fetch
                [ "$at" = 0 ] || [ "$at" -ge "$moment" ] || sure=$((10#${span#*-}))
                until=$at
            done
        done
        [ -n "$current" ] || stop fetch
        play "$current" last
        [ "$(there "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$database'")" = 1 ] || stop missing
        free=$(room "$(dirname "$out")") && free=${free:-9000000000000000}
        [ "$free" != 0 ] || stop full
        as mysqldump --defaults-file="$work/client" --single-transaction --quick --routines --triggers "$database" 2>> "$work/why" | gzip | head -c "$free" > "$out"
        code=$? size=$(wc -c < "$out")
        [ "$size" -lt "$free" ] || { : > "$out"; stop full; }
        [ $code -eq 0 ] || { : > "$out"; stop dump; }
        echo "@@size $size"
        BASH;

    public const OFF = self::BEGIN . <<<'BASH'
        systemctl stop "$unit" 2> /dev/null
        sleep 1
        ! ours || ask "PURGE BINARY LOGS TO '$(newest)'"
        rm -rf /var/coresmith/history-mysql /var/lib/mysql-files/coresmith-copy
        rm -f /etc/mysql/mariadb.conf.d/coresmith-history.cnf /etc/my.cnf.d/coresmith-history.cnf
        BASH;

    public const SWEEP = <<<'BASH'
        cd /
        find /var/lib/mysql-files /var/coresmith/history-mysql -maxdepth 1 \( -name 'coresmith-back-*' -o -name 'back-*' \) -mmin +180 2> /dev/null | while read -r old; do
            systemctl kill --signal=KILL "${old##*/}" 2> /dev/null
            rm -rf "${old:?}"
        done
        BASH;
}
