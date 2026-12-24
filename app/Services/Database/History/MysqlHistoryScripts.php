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
        shared() { [ -e /etc/mysql/mariadb.conf.d/zz-coresmith-replica.cnf ] || [ -e /etc/my.cnf.d/zz-coresmith-replica.cnf ]; }
        forgets() {
            local to=$1 name
            if shared; then
                for name in $(ask 'SHOW BINARY LOGS' | cut -f 1); do
                    [ "$name" != "$1" ] && [ $(($(date +%s) - $(stat -c %Y "$folder/$name" 2> /dev/null || date +%s))) -gt 21600 ] || { to=$name; break; }
                done
            fi
            ask "PURGE BINARY LOGS TO '$to'"
        }
        housed() { { [ -d "$home" ] || install -d -o mysql -g mysql -m 700 "$home"; } && { ! selinuxenabled 2> /dev/null || chcon -t mysqld_db_t "$home"; }; }
        hidden() { [ "$(value binlog_encryption)$(value encrypt_binlog)" = ON ]; }
        partial() { [ -n "$({ ask 'SHOW MASTER STATUS' || ask 'SHOW BINARY LOG STATUS'; } | cut -f 3,4 | tr -d '\t\n')" ]; }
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
        ! hidden || echo '@@hidden'
        ! partial || echo '@@partial'
        if maria; then command -v mariadb-backup > /dev/null || echo '@@install'; else [ -e "$(value plugin_dir)/mysql_clone.so" ] || echo '@@bare'; fi
        ! elsewhere || echo '@@elsewhere'
        odd | sed 's/^/@@table /'
        BASH;

    public const INSTALL = self::BEGIN . <<<'BASH'
        ! command -v mariadb-backup > /dev/null || exit 0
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
        exec 9> "$work/lock"
        flock -w 20 9 || exit 1
        if ls /etc/systemd/system/*.service.d/coresmith-history.conf > /dev/null 2>&1; then rm -f /etc/systemd/system/*.service.d/coresmith-history.conf; systemctl daemon-reload; fi
        ! ours || ask 'SET GLOBAL expire_logs_days = 2'
        from=${1:-} file=
        [ -z "$from" ] || ! grep -qxF -- "$from" <<< "$(ask 'SHOW BINARY LOGS' | cut -f 1)" || file=$from
        [ -n "$file" ] || { ask 'FLUSH BINARY LOGS' || exit 1; file=$(newest); }
        [ -n "$file" ] || exit 1
        echo "$file 0 $(born "$file") 0" > "$work/at"
        rm -f /var/coresmith/history-mysql/gap /var/coresmith/history-mysql/said
        BASH;

    public const LOOK = self::BEGIN . <<<'BASH'
        most=$1 cut=$2 gap=
        install -d -m 700 "$work"
        lost() { gap=1; : > "$work/gap"; }
        [ ! -e "$work/gap" ] || gap=1
        [ -s "$work/at" ] || lost
        now=$(date +%s)
        echo "@@now $now"
        logs=$(ask 'SHOW BINARY LOGS' | cut -f 1,2)
        [ "$(value log_bin)" = ON ] && [ "$(value binlog_format)" = ROW ] && [ -n "$logs" ] && ! hidden && ! partial && keeps=1 || keeps=0
        [ -z "$values" ] || echo "@@engine $keeps 0 0 $(value version | awk -F . '{ print $1 * 100 + $2 }') $(($(weight) * 1024))"
        disk=$(df -P "$folder" 2> /dev/null | awk 'NR == 2 { sub(/%/, "", $5); print $5 }')
        echo "@@disk ${disk:-0}"
        total=0 pieces=
        if [ -n "$logs" ] && [ -z "$gap" ]; then
            read -r file from since piece < "$work/at"
            mapfile -t files < <(awk -F '\t' -v name="$file" '$1 == name { on = 1 } on' <<< "$logs")
            size=${files[0]#*$'\t'}
            read -r waiting empty < <(printf '%s\n' "${files[@]}" | awk -F '\t' -v from="$from" '{ sum += $2; if ($2 == 0) empty = 1 } END { printf "%.0f %d\n", sum - from, empty }')
            [ "${disk:-0}" -lt 90 ] && allowed=2147483648 || allowed=268435456
            if [ ${#files[@]} = 0 ] || [ "$empty" = 1 ] || [ "$size" -lt "$from" ] || [ "$(born "$file")" != "$since" ] || { ours && [ "$waiting" -gt "$allowed" ]; }; then
                lost
            else
                for ((at = 0; at < ${#files[@]}; at++)); do
                    IFS=$'\t' read -r name size <<< "${files[at]}"
                    [ $at = 0 ] || from=0
                    ends=$now
                    [ $((at + 1)) = ${#files[@]} ] || ends=$(stat -c %Y "$folder/$name") || { lost; break; }
                    while [ "$from" -lt "$size" ]; do
                        to=$((from + cut)) until=0
                        [ "$to" -lt "$size" ] || { to=$size; until=$ends; }
                        total=$((total + 1)) piece=$((piece + 1))
                        [ $total -le "$most" ] || break 2
                        pieces+=$(printf '@@piece %010d.%010d.%012d-%012d %d %d' "$((10#${name##*.}))" "$piece" "$from" "$to" "$((to - from))" "$until")$'\n'
                        from=$to
                    done
                done
            fi
        fi
        if [ -n "$gap" ]; then
            echo '@@gap'
            ! ours || forgets "$(newest)"
        else
            printf '%s@@waiting %d\n' "$pieces" "$total"
        fi
        if systemctl is-active --quiet "$unit"; then echo '@@copying'; elif [ -s "$work/said" ]; then sed 's/^/@@copy /' "$work/said"; fi
        exit 0
        BASH;

    public const SHIP = self::BEGIN . <<<'BASH'
        config=$1
        tidy() { find "${config:?}" -type f -delete; }
        install -d -m 700 "$work" "$work/send"
        exec 9> "$work/lock"
        flock -w 5 9 || { tidy; echo '@@busy'; exit 0; }
        find /var/coresmith/history-mysql/send -type f -delete
        names=$(sed -n 's#^upload-file = ".*/\(.*\)\.gz"$#\1#p' "$config")
        read -r _ _ _ before < "$work/at"
        IFS=.- read -r _ first _ _ <<< "$names"
        [ ! -e "$work/gap" ] && [ "$((10#$first))" = "$((before + 1))" ] || { tidy; echo '@@busy'; exit 0; }
        for name in $names; do
            IFS=.- read -r file piece from to <<< "$name"
            log=$base.$(printf '%06d' "$((10#$file))") from=$((10#$from)) to=$((10#$to))
            [ "$(stat -c %s "$log" 2> /dev/null || echo 0)" -ge "$to" ] || break
            tail -c "+$((from + 1))" "$log" | head -c "$((to - from))" | gzip -3 > "$work/send/$name.gz" || { echo '@@room'; find /var/coresmith/history-mysql/send -type f -delete; tidy; exit 0; }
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
        ! ours || forgets "$file"
        find /var/coresmith/history-mysql/send -type f -delete
        tidy
        exit 0
        BASH;

    public const COPY = HistoryScripts::SEND . self::BEGIN . <<<'BASH'
        set -o pipefail
        copy=$2 bytes=$3
        export work LC_ALL=C SHELL=/bin/bash
        tidy() { rm -rf /var/lib/mysql-files/coresmith-copy; find /var/coresmith/history-mysql -maxdepth 1 -type f \( -name 'piece.*' -o -name sent -o -name base -o -name problems \) -delete; }
        finish() { echo "$1 $copy $2" > "$work/said"; tidy; rm -f /var/coresmith/history-mysql/addresses /var/coresmith/history-mysql/copy; exit 0; }
        room() { df -P -k "$1" | awk -v need="$2" 'NR == 2 { exit !($4 > 1.1 * need && ($3 + need) * 100 < 88 * ($3 + $4)) }' || finish failed 'there is not enough free space on the disk'; }
        tidy
        : > "$work/problems"
        : > "$work/base"
        housed
        table=$(odd)
        [ -z "$table" ] || finish failed "table $table"
        ! elsewhere || finish failed elsewhere
        room "$work" "$((bytes / 512))"
        room "$home" "$(weight)"
        ask 'FLUSH BINARY LOGS'
        from=$(newest)
        [ -n "$from" ] || finish failed 'it did not say which log it writes'
        if maria; then
            install -d -m 700 "$home/coresmith-copy"
            mariadb-backup --backup --stream=xbstream --user=root --target-dir="$work/ignored" 2> "$work/base" > "$home/coresmith-copy/stream"
            code=$? at=$(date +%s)
            [ $code != 0 ] || { send < "$home/coresmith-copy/stream"; code=$?; }
        else
            had=$(ask "SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'clone' AND PLUGIN_STATUS = 'ACTIVE'")
            [ "$had" = 1 ] || mysql --protocol=socket -e "INSTALL PLUGIN clone SONAME 'mysql_clone.so'" 2> "$work/base"
            mysql --protocol=socket -e "CLONE LOCAL DATA DIRECTORY = '$home/coresmith-copy'" 2>> "$work/base"
            code=$? at=$(date +%s)
            [ "$had" = 1 ] || ask 'UNINSTALL PLUGIN clone'
            [ $code != 0 ] || { tar -C "$home/coresmith-copy" -cf - . 2>> "$work/base" | send; code=$?; }
        fi
        [ $code = 0 ] && [ -s "$work/sent" ] || finish failed "$(cat "$work/base" "$work/problems" | grep -iE 'error|denied|failed|curl|cannot|pieces' | tail -n 1)"
        finish done "$at $(printf '%010d' "$((10#${from##*.}))") $(tr '\n' ',' < "$work/sent")"
        BASH;

    public const TURN = <<<'BASH'
        turn() {
            od -An -v -tu1 -j "$2" "$1" | awk -v start="$2" -v moment="$3" -v upto="$4" '
                function ends() { skip = size - n; start += size; n = 0 }
                {
                    for (i = 1; i <= NF; ) {
                        if (skip > 0) { step = NF - i + 1; if (skip < step) step = skip; skip -= step; i += step; continue }
                        b[n++] = $i; i++
                        if (n == 13) {
                            size = b[9] + b[10] * 256 + b[11] * 65536 + b[12] * 16777216
                            if (size < 19) exit 3
                            when = b[0] + b[1] * 256 + b[2] * 65536 + b[3] * 16777216
                            if (b[4] == 33 || b[4] == 34) continue
                            if ((b[4] == 162 || b[4] == 42) && when >= moment + 0 && when <= upto + 0) { printf "%.0f\n", start; exit }
                            ends()
                        } else if (n == 68) {
                            when = b[67] % 128
                            for (k = 66; k >= 61; k--) when = when * 256 + b[k]
                            if (when / 1000000 >= moment + 0) { printf "%.0f\n", start; exit }
                            ends()
                        }
                    }
                }'
        }

        BASH;

    public const REBUILD = self::BEGIN . self::TURN . <<<'BASH'
        set -o pipefail
        echo 1000 > /proc/self/oom_score_adj
        plans=$1 moment=$2 database=$3 out=$4 most=$5 able=$6
        engine=coresmith-$(basename "$plans")
        work=$home/$engine
        server=$(command -v mariadbd || command -v mysqld || ls /usr/libexec/mariadbd /usr/libexec/mysqld 2> /dev/null | head -n 1)
        if maria; then change='MASTER TO MASTER_HOST' replica=SLAVE; else change='REPLICATION SOURCE TO SOURCE_HOST' replica=REPLICA; fi
        as() { runuser -u mysql -- env LC_ALL=C "$@"; }
        there() { as mysql --defaults-file="$work/client" -NB -e "$1" 2>> "$work/why"; }
        stop() { echo "@@stopped $1"; exit 1; }
        broke() { { grep -hE '^ERROR|\[ERROR\]|FATAL' "$work/why" "$work/said.err" || cat "$work/why"; } 2> /dev/null | head -n 1 | sed -E 's/^.*(\[ERROR\]|FATAL ERROR:) *(\[[A-Za-z0-9-]+\] *)*//; s/^/@@said /'; stop "$1"; }
        room() { df -P -B1 "$1" | awk -v most="$most" 'NR == 2 { r = int(($3 + $4) * most / 100) - $3; printf "%.0f", (r > 0 ? r : 0) }'; }
        clear() {
            systemctl kill --signal=KILL "$engine" 2> /dev/null
            systemctl stop "$engine" 2> /dev/null
            rm -rf "/var/lib/mysql-files/coresmith-${plans##*/}"
        }
        case " $able " in *" $("$server" --version 2> /dev/null | sed -E 's/.*Ver ([0-9]+)\.([0-9]+).*/\1 \2/' | awk '{ print $1 * 100 + $2 }') "*) ;; *) stop gone ;; esac
        clear
        trap 'clear; rm -rf "${plans:?}"' EXIT
        housed
        install -d -o mysql -g mysql -m 700 "$work" "$work/data" "$work/log" "$work/none" "$work/tmp"
        unpack() { if maria; then as mbstream -x -C "$work/data"; else as tar -x -C "$work/data"; fi; }
        while read -r size url; do
            printf 'url = "%s"\n' "$url" | curl --fail --silent --show-error --retry 5 --connect-timeout 20 --speed-limit 1 --speed-time 120 --config - -o "$plans/piece" || exit 1
            [ "$(wc -c < "$plans/piece")" = "$size" ] || exit 1
            cat "$plans/piece"
        done < "$plans/copy" | gunzip | unpack || stop copy
        : > "$plans/piece"
        [ -z "$(find "$work/data" \( -name '*.isl' -o -type l \) -print -quit)" ] || stop elsewhere
        for file in server.cnf client first why said.err log/relay.index; do install -o mysql -g mysql -m 600 /dev/null "$work/$file"; done
        last= sure=4 until=0 seen= number=0 ends=()
        exec 3< "$plans/log"
        while :; do
            names=() raw=0
            : > "$plans/next"
            while [ ${#names[@]} -lt 32 ] && [ $raw -lt 268435456 ] && read -r name at url trim line <&3; do
                printf 'next\nurl = "%s"\noutput = "%s/piece.%d"\nfail\nsilent\nshow-error\nretry = 5\nconnect-timeout = 20\nspeed-limit = 1\nspeed-time = 120\n' "$url" "$plans" ${#names[@]} >> "$plans/next"
                names+=("$name $at ${trim:--} ${line:-0}") span=${name##*.} raw=$((raw + 10#${span#*-} - 10#${span%-*}))
            done
            [ ${#names[@]} -gt 0 ] || break
            [ "$(room "$work")" != 0 ] || stop full
            curl --fail-early --config <(tail -n +2 "$plans/next") || stop fetch
            for ((each = 0; each < ${#names[@]}; each++)); do
                read -r name at trim line <<< "${names[each]}"
                if [ "$line ${name%%.*}" != "$seen" ]; then
                    seen="$line ${name%%.*}"
                    if [ "$line" = 0 ]; then number=$((10#${name%%.*})); else number=$((number + 1)); fi
                fi
                file=relay.$(printf '%06d' "$number") span=${name##*.}
                if [ "$file" != "$last" ]; then
                    [ -z "$last" ] || ends+=("$last")
                    last=$file sure=4
                    install -o mysql -g mysql -m 600 /dev/null "$work/log/$file"
                    echo "$work/log/$file" >> "$work/log/relay.index"
                fi
                gunzip -c "$plans/piece.$each" >> "$work/log/$file" || stop fetch
                [ "$(stat -c %s "$work/log/$file")" = "$((10#${span#*-}))" ] || stop fetch
                [ "$trim" = - ] || truncate -s "$trim" "$work/log/$file" || stop fetch
                [ "$at" = 0 ] || [ "$at" -ge "$moment" ] || sure=$(stat -c %s "$work/log/$file")
                until=$at
            done
        done
        [ -n "$last" ] || stop fetch
        end=$(turn "$work/log/$last" "$sure" "$moment" "$((until + 1))") || [ -n "$end" ] || stop log
        [ -n "$end" ] || end=$(stat -c %s "$work/log/$last")
        ! maria || as mariadb-backup --prepare --use-memory=128M --target-dir="$work/data" > "$work/said.err" 2>&1 || broke start
        pass=Aa1-$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
        printf "DROP USER IF EXISTS 'coresmith_back'@'localhost';\nCREATE USER 'coresmith_back'@'localhost' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON *.* TO 'coresmith_back'@'localhost' WITH GRANT OPTION;\n" "$pass" > "$work/first"
        printf '[client]\nuser=coresmith_back\npassword="%s"\nsocket=%s\nmax_allowed_packet=1G\n' "$pass" "$work/s" > "$work/client"
        {
            ! maria || echo "!include $work/data/backup-my.cnf"
            echo '[mysqld]'
            ask "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('lower_case_table_names', 'innodb_page_size', 'innodb_data_file_path', 'character_set_server', 'collation_server', 'default_storage_engine', 'explicit_defaults_for_timestamp', 'innodb_default_row_format', 'innodb_strict_mode', 'lc_messages_dir')" | sed 's/\t/ = /'
            printf '%s\n' "datadir = $work/data" "socket = $work/s" "pid_file = $work/pid" "log_error = $work/said.err" "init_file = $work/first" "secure_file_priv = $work/none" "tmpdir = $work/tmp" \
                "relay_log = $work/log/relay" "relay_log_index = $work/log/relay.index" 'server_id = 4294967290' 'replicate_same_server_id = ON' 'loose_gtid_mode = OFF_PERMISSIVE' \
                skip_networking skip_log_bin loose_skip_slave_start loose_skip_replica_start 'event_scheduler = OFF' 'local_infile = OFF' 'loose_mysqlx = OFF' 'loose_persisted_globals_load = OFF' \
                'performance_schema = OFF' 'max_allowed_packet = 1G' 'loose_replica_max_allowed_packet = 1G' 'loose_slave_max_allowed_packet = 1G' 'max_connections = 10' 'innodb_buffer_pool_size = 128M' 'innodb_flush_log_at_trx_commit = 0' 'innodb_doublewrite = 0'
            maria || printf '%s\n' 'loose_mysql_native_password = ON' 'loose_restrict_fk_on_non_standard_key = OFF'
        } > "$work/server.cnf"
        systemd-run --quiet --collect --unit="$engine" --property=User=mysql --property=ProtectSystem=strict --property="ReadWritePaths=$work" --property=ProtectHome=yes --property=PrivateTmp=yes --property=PrivateNetwork=yes --property=Nice=10 --property=OOMScoreAdjust=1000 --property=LimitNOFILE=65535 --property=RuntimeMaxSec=2700 "$server" --defaults-file="$work/server.cnf" 2> "$work/why" || broke start
        until as mysql --defaults-file="$work/client" -e 'SELECT 1' > /dev/null 2>&1; do
            [ "$(room "$work")" != 0 ] || stop full
            systemctl is-active --quiet "$engine" || broke start
            sleep 0.5
        done
        if maria; then
            read -r file position _ < <(cat "$work"/data/*binlog_info)
        else
            { read -r file; read -r position; } < <(awk 'on { print; exit } /\.[0-9]+$/ { print; on = 1 }' "$work/data/#clone/#status_recovery")
        fi
        case "$position" in '' | *[!0-9]*) broke start ;; esac
        file=relay.${file##*.}
        state() { awk -v name="$1" '{ key = $1; sub(/^(Slave|Replica)_/, "", key); if (key == name ":") { sub(/^ *[^:]*: ?/, ""); print; exit } }' <<< "$shown"; }
        replay() {
            [ -s "$work/log/$1" ] || stop fetch
            [ "$2" -le "$(stat -c %s "$work/log/$1")" ] || stop log
            there "CHANGE $change = 'none', RELAY_LOG_FILE = '$1', RELAY_LOG_POS = $2; START $replica SQL_THREAD UNTIL RELAY_LOG_FILE = '$3', RELAY_LOG_POS = $4" > /dev/null || broke log
            while :; do
                [ "$(room "$work")" != 0 ] || stop full
                systemctl is-active --quiet "$engine" || broke start
                shown=$(as mysql --defaults-file="$work/client" -e "SHOW $replica STATUS\G" 2>> "$work/why") || broke log
                if [ "$(state SQL_Running)" = No ]; then
                    said=$(state Last_SQL_Error)
                    case "$said" in '') break ;; Coordinator*) broke log ;; *) echo "@@said $said"; stop log ;; esac
                fi
                [ "$(state Relay_Log_File)" != "$3" ] || [ "$(state Relay_Log_Pos)" -lt "$4" ] || break
                sleep 0.5
            done
            there "STOP $replica SQL_THREAD" > /dev/null || broke log
        }
        for edge in "${ends[@]}"; do
            [ "$((10#${edge#relay.}))" -ge "$((10#${file#relay.}))" ] || continue
            replay "$file" "$position" "$edge" "$(stat -c %s "$work/log/$edge")"
            file=relay.$(printf '%06d' "$((10#${edge#relay.} + 1))") position=4
        done
        if [ "$file" != "$last" ] || [ "$position" -lt "$end" ]; then
            replay "$file" "$position" "$last" "$end"
        fi
        [ "$(there "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$database'")" = 1 ] || stop missing
        free=$(room "$(dirname "$out")") && free=${free:-9000000000000000}
        [ "$free" != 0 ] || stop full
        as mysqldump --defaults-file="$work/client" --loose-set-gtid-purged=OFF --single-transaction --quick --routines --triggers "$database" 2>> "$work/why" | gzip | head -c "$free" > "$out"
        code=$? size=$(wc -c < "$out")
        [ "$size" -lt "$free" ] || { : > "$out"; stop full; }
        [ $code -eq 0 ] || { : > "$out"; stop dump; }
        echo "@@size $size"
        BASH;

    public const OFF = self::BEGIN . <<<'BASH'
        systemctl stop "$unit" 2> /dev/null
        sleep 1
        if ours && ! shared; then
            ask 'SET GLOBAL binlog_expire_logs_seconds = 3600'
            ask "PURGE BINARY LOGS TO '$(newest)'"
            running=$(grep -m 1 '^m' <<< "$(systemctl show --property=Id --value mariadb mysql 2> /dev/null)")
            install -d -m 755 "/etc/systemd/system/$running.d"
            printf '[Service]\nExecStopPost=+/bin/sh -c '\''if [ "$$SERVICE_RESULT" = success ] && [ -e /etc/systemd/system/%s.d/coresmith-history.conf ]; then rm -f /etc/mysql/mariadb.conf.d/coresmith-history.cnf /etc/my.cnf.d/coresmith-history.cnf /etc/systemd/system/%s.d/coresmith-history.conf; find "%s" -maxdepth 1 -type f -name "coresmith-log.*" -delete; fi'\''\n' "$running" "$running" "$folder" > "/etc/systemd/system/$running.d/coresmith-history.conf"
            chmod 644 "/etc/systemd/system/$running.d/coresmith-history.conf"
            systemctl daemon-reload
        else
            rm -f /etc/mysql/mariadb.conf.d/coresmith-history.cnf /etc/my.cnf.d/coresmith-history.cnf
        fi
        rm -rf /var/coresmith/history-mysql /var/lib/mysql-files/coresmith-copy
        BASH;

    public const SWEEP = <<<'BASH'
        cd /
        { find /var/lib/mysql-files -maxdepth 1 -name 'coresmith-back-*' -mmin +180; find /var/coresmith/history-mysql -maxdepth 1 -name 'back-*' -mmin +180; } 2> /dev/null | while read -r old; do
            systemctl kill --signal=KILL "${old##*/}" 2> /dev/null
            rm -rf "${old:?}"
        done
        BASH;
}
