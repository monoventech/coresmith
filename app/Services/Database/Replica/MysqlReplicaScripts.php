<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

final class MysqlReplicaScripts
{
    public const WORK = '/var/coresmith/replica-mysql';

    public const UNIT = 'coresmith-replica-mysql';

    public const STREAM_PORT = 3309;

    private const HEARD = <<<'BASH'
        heard() {
            local beat wrote
            beat=$(timeout 10 mysql --protocol=socket --connect-timeout=3 -NB -e 'SELECT FLOOR(UNIX_TIMESTAMP(GREATEST(LAST_HEARTBEAT_TIMESTAMP, LAST_QUEUED_TRANSACTION_END_QUEUE_TIMESTAMP))) FROM performance_schema.replication_connection_status LIMIT 1' 2> /dev/null)
            [ -n "$beat" ] || beat=$(timeout 10 mysql --protocol=socket --connect-timeout=3 -NB -e "SELECT FLOOR(UNIX_TIMESTAMP(VARIABLE_VALUE)) FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME = 'SLAVE_LAST_HEARTBEAT'" 2> /dev/null)
            case "$beat" in '' | *[!0-9]*) beat=0 ;; esac
            wrote=$(stat -c %Y /var/lib/mysql/coresmith-relay.[0-9]* 2> /dev/null | sort -n | tail -n 1)
            echo $((beat > ${wrote:-0} ? beat : ${wrote:-0}))
        }

        BASH;

    public const START = self::HEARD . <<<'BASH'
        set -u
        cd /
        export LC_ALL=C DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
        umask 077
        work=/var/coresmith/replica-mysql data=/var/lib/mysql home=/var/lib/mysql-files unit=$1 conf=$2
        shift 2
        say() { echo "coresmith-replica: $*"; }
        maria() { [ -n "$(command -v mariadbd || ls /usr/libexec/mariadbd 2> /dev/null)" ]; }
        if maria; then word=SLAVE; else word=REPLICA; fi
        ask() { timeout 60 mysql --protocol=socket --connect-timeout=5 "$@"; }
        value() { ask -NB -e "SELECT @@global.$1" 2> /dev/null; }
        since() { if [ "$(field IO_Running)" = Yes ] && [ "$(field SQL_Running)" = Yes ] && [ "$(field Seconds_Behind_Master)" = 0 ]; then heard; else cat "$work/current" 2> /dev/null; fi; }
        reads() { ask -NB -e "SELECT IF(@@global.read_only IN ('0', 'OFF'), 0, 1)" 2> /dev/null; }
        there() { timeout 20 mysql --defaults-extra-file="$work/client" --protocol=tcp --host="$1" --port=3306 --connect-timeout=5 "${@:2}" 2> /dev/null; }
        answers() { for try in $(seq "$1"); do ask -e 'SELECT 1' > /dev/null 2>&1 && return 0; sleep 0.5; done; return 1; }
        comes_up() { local began=$SECONDS; until answers 4; do ! systemctl is-failed --quiet "$unit" && [ $((SECONDS - began)) -lt "$1" ] || return 1; done; }
        locks() { mkdir -p "$(dirname "$1")"; exec 9>"$1" 8>"$2"; { flock -w "$3" 9 && flock -w "$3" 8; } || { say busy; exit 76; }; }
        logged() { { journalctl -u "$unit" --since "@$1" -o cat; find /var/log/mysql /var/log/mariadb "$data" -maxdepth 1 -name '*.log' -newermt "@$1" -exec tail -q -n 60 {} +; find "$data" -maxdepth 1 -name '*.err' -newermt "@$1" -exec tail -q -n 60 {} +; } 2> /dev/null | grep -E '\[ERROR\]' | sed -E 's/^.*\[ERROR\] *(\[[A-Za-z0-9-]+\] *)*//' | grep -v '^Aborting' | tail -n 1; }
        lasting() { sync "$1" && mv -f "$1" "$2" && sync "$2"; }
        field() { awk -v name="$1" '{ key = $1; sub(/:$/, "", key); sub(/^(Slave|Replica)_/, "", key); gsub(/Source/, "Master", key); if (key == name) { sub(/^ *[^:]*: ?/, ""); print; exit } }' <<< "$shown"; }
        shows() { shown=$(ask -e "SHOW $word STATUS\G" 2> /dev/null); [ -n "$shown" ]; }
        position() { { ask -NB -e 'SHOW MASTER STATUS' 2> /dev/null || ask -NB -e 'SHOW BINARY LOG STATUS' 2> /dev/null; } | awk 'NR == 1 { print $1 ":" $2 }'; }
        applied() { echo "$(field Relay_Master_Log_File):$(field Exec_Master_Log_Pos)"; }
        spot() { local file=${1%:*}; echo "$((10#${file##*.})) ${1##*:}"; }
        reached() { case "$1" in *.[0-9]*:[0-9]*) awk '{ exit !($1 > $3 || ($1 == $3 && $2 >= $4)) }' <<< "$(spot "$1") $(spot "$2")" ;; *) return 1 ;; esac; }
        drained() { case "$(field SQL_Running_State)" in *'read all relay log'*) [ "$(ask -NB -e "SELECT COUNT(*) FROM performance_schema.replication_applier_status_by_worker WHERE APPLYING_TRANSACTION <> ''" 2> /dev/null || echo 0)" = 0 ] ;; *) return 1 ;; esac; }
        setting() { awk -F ' = ' -v name="$1" '$1 == name { print $2; exit }' "$conf" 2> /dev/null; }
        follows() { grep -qsx 'read_only = ON' "$conf"; }
        carried() { sed -n "s/^$1 = \"\(.*\)\"\$/\1/p" "$work/settings" 2> /dev/null; }
        bare() { [ "$(ask -NB -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('mysql', 'sys', 'performance_schema', 'information_schema', 'test')" 2> /dev/null)" = 0 ]; }
        writes() {
            {
                printf '[mysqld]\nserver_id = %s\n' "$1"
                ! maria || printf 'log_bin = coresmith-log\nbinlog_format = ROW\nsync_binlog = 1\nmax_binlog_size = 100M\nexpire_logs_days = 2\nloose_slave_connections_needed_for_purge = 0\nlog_bin_trust_function_creators = 1\nlog_slave_updates = ON\n'
                if [ "$2" = replica ]; then
                    printf 'read_only = ON\nevent_scheduler = OFF\nrelay_log = coresmith-relay\nrelay_log_recovery = ON\nloose_slave_net_timeout = 10\nloose_replica_net_timeout = 10\n'
                    if maria; then printf 'sync_master_info = 1\nsync_relay_log = 1\nsync_relay_log_info = 1\n'; else printf 'super_read_only = ON\n'; fi
                fi
                printf '[coresmith-replica]\nplace = 1\n'
            } > "$conf.next" && chmod 644 "$conf.next" && lasting "$conf.next" "$conf"
        }
        overruled() {
            local version trial=
            command -v my_print_defaults > /dev/null || return 0
            version=$(value version | cut -d . -f 1,2)
            [ -e "$conf" ] || { trial=1; printf '[coresmith-replica]\nplace = 1\n' > "$conf"; chmod 644 "$conf"; } 2> /dev/null
            HOME=/nonexistent my_print_defaults mysqld server mariadb mariadbd "mysqld-$version" "mariadb-$version" "mariadbd-$version" coresmith-replica 2> /dev/null | tr - _ | awk -F = '
                /^__place=/ { on = 1; next }
                { sub(/^__(loose_)?/, "", $1) }
                on && $1 ~ /^(server_id|read_only|super_read_only|event_scheduler|log_bin|skip_log_bin)$/ { print $1; exit }
                END { if (!on) print "unread" }'
            [ -z "$trial" ] || rm -f "$conf"
        }
        obeys() { [ "$(value server_id)/$(reads)" = "$1/1" ]; }
        points() {
            local password at=$2
            password=$(awk -F '"' '/^password/ { print $2 }' "$work/client")
            if maria; then
                printf "STOP SLAVE; CHANGE MASTER TO MASTER_HOST = '%s', MASTER_PORT = 3306, MASTER_USER = 'coresmith_replica', MASTER_PASSWORD = '%s', MASTER_LOG_FILE = '%s', MASTER_LOG_POS = %s, MASTER_CONNECT_RETRY = 10, MASTER_HEARTBEAT_PERIOD = 2, MASTER_SSL = 0, MASTER_USE_GTID = no; START SLAVE;\n" "$1" "$password" "${at%:*}" "${at##*:}"
            else
                printf "STOP REPLICA; CHANGE REPLICATION SOURCE TO SOURCE_HOST = '%s', SOURCE_PORT = 3306, SOURCE_USER = 'coresmith_replica', SOURCE_PASSWORD = '%s', SOURCE_LOG_FILE = '%s', SOURCE_LOG_POS = %s, SOURCE_CONNECT_RETRY = 10, SOURCE_RETRY_COUNT = 0, SOURCE_HEARTBEAT_PERIOD = 2, SOURCE_SSL = 1, GET_SOURCE_PUBLIC_KEY = 1; START REPLICA;\n" "$1" "$password" "${at%:*}" "${at##*:}"
            fi | ask > /dev/null 2> "$work/log"
        }

        BASH;

    public const FACTS = <<<'BASH'
        echo "@@facts $(uname -m) $(getconf GNU_LIBC_VERSION | awk '{ print $2 }')"
        place=$data; [ -d "$place" ] || place=/var/lib
        df -P -B1 "$place" | awk 'NR == 2 { printf "@@disk %.0f %.0f\n", $3 + $4, $3 }'
        version=$(value version)
        if [ -n "$version" ]; then
            here=$(readlink -f "$(value datadir)")
            outside=$(ask -NB -e "SELECT COUNT(*) FROM information_schema.FILES WHERE FILE_NAME LIKE '/%'" 2> /dev/null)
            linked=$(find "$here" -mindepth 1 -maxdepth 2 \( -name '*.isl' -o -type l \) | wc -l)
            records=off; [ "$(value log_bin)" != 1 ] || records=$(value binlog_format)
            echo "@@engine $(awk -F . '{ print $1 * 100 + $2 }' <<< "$version") $(reads) $(du -sxB1 --exclude='*log.[0-9]*' --exclude='#innodb_*' --exclude='ibtmp*' --exclude='ib_logfile*' "$here" | cut -f 1) $((${outside:-0} + linked)) $records"
            for name in max_connections server_id; do echo "@@least $name $(value "$name")"; done
            [ "$here" = "$(readlink -f "$data")" ] || echo '@@elsewhere'
            ! mountpoint -q "$data" || echo '@@mounted'
            echo "@@note release $version"
            echo "@@note events $(ask -NB -e "SELECT IF(@@global.event_scheduler IN ('ON', '1'), 'ON', 'OFF')" 2> /dev/null)"
            [ "$(value binlog_encryption 2> /dev/null)$(value encrypt_binlog 2> /dev/null)" != 1 ] || echo '@@note hidden 1'
            [ -z "$({ ask -NB -e 'SHOW MASTER STATUS' 2> /dev/null || ask -NB -e 'SHOW BINARY LOG STATUS' 2> /dev/null; } | cut -f 3,4 | tr -d '\t\n')" ] || echo '@@note partial 1'
            if maria; then command -v mariadb-backup > /dev/null || echo '@@note install 1'; else [ -e "$(value plugin_dir)/mysql_clone.so" ] || echo '@@note bare 1'; fi
            ask -NB -e "SELECT CONCAT('@@note table ', TABLE_SCHEMA, '.', TABLE_NAME, ' ', ENGINE) FROM information_schema.TABLES WHERE TABLE_TYPE = 'BASE TABLE' AND TABLE_SCHEMA NOT IN ('mysql', 'sys', 'performance_schema', 'information_schema') AND ENGINE <> 'InnoDB' LIMIT 1" 2> /dev/null
            late=$(overruled)
            [ -z "$late" ] || echo "@@note late $late"
            echo "@@note settings $(ask -NB -e "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('lower_case_table_names', 'innodb_page_size', 'innodb_data_file_path', 'innodb_default_row_format', 'innodb_strict_mode', 'innodb_lock_wait_timeout', 'innodb_ft_min_token_size', 'innodb_ft_max_token_size', 'ngram_token_size', 'sql_mode', 'time_zone', 'transaction_isolation', 'tx_isolation', 'character_set_server', 'collation_server', 'explicit_defaults_for_timestamp', 'max_allowed_packet', 'group_concat_max_len', 'wait_timeout', 'interactive_timeout', 'local_infile', 'log_bin_trust_function_creators', 'event_scheduler')" | awk -F '\t' '
                $1 == "time_zone" { if ($2 == "SYSTEM") next; $1 = "default_time_zone" }
                $1 == "tx_isolation" { $1 = "transaction_isolation" }
                !seen[$1]++ { gsub(/"/, "", $2); printf "%s = \"%s\"\n", $1, $2 }' | base64 -w 0)"
            [ ! -s /etc/mysql/debian.cnf ] || echo "@@note carry $(base64 -w 0 /etc/mysql/debian.cnf)"
        fi
        ! follows || echo "@@copy $(du -sxB1 "$data" | cut -f 1)"
        exit 0
        BASH;

    public const ALLOW = <<<'BASH'
        install -d -m 700 "$work"
        said=$(ask 2>&1) || { say "refused $(grep -m 1 ERROR <<< "$said")"; exit 3; }
        id=$(value server_id)
        [ "${id:-0}" -gt 0 ] || id=1
        writes "$id" live
        ask -e "SET GLOBAL server_id = $id" 2> /dev/null
        if maria; then
            cat > "$work/stream" << 'STREAM'
        read -r -t 20 word
        work=/var/coresmith/replica-mysql
        [ -s "$work/word" ] && [ "$word" = "$(cat "$work/word")" ] || exit 1
        exec nice -n 10 mariadb-backup --backup --stream=mbstream --user=root --target-dir="$work/ignored" 2> "$work/stream.log"
        STREAM
            printf '[Unit]\nDescription=Copy MariaDB to its replica\n\n[Socket]\nListenStream=127.0.0.1:%s\nAccept=yes\nMaxConnections=1\n' 3309 > /etc/systemd/system/coresmith-replica-stream.socket
            printf '[Unit]\nDescription=Copy MariaDB to its replica\n\n[Service]\nExecStart=/usr/bin/env bash %s/stream\nStandardInput=socket\nStandardOutput=socket\nStandardError=journal\n' "$work" > /etc/systemd/system/coresmith-replica-stream@.service
            systemctl daemon-reload
            systemctl start coresmith-replica-stream.socket
        elif [ "$(ask -NB -e "SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'clone' AND PLUGIN_STATUS = 'ACTIVE'")" != 1 ]; then
            said=$(ask -e "INSTALL PLUGIN clone SONAME 'mysql_clone.so'" 2>&1) || { say "refused $(grep -m 1 ERROR <<< "$said")"; exit 3; }
        fi
        [ "$(there 127.0.0.1 -NB -e 'SELECT @@global.server_id')" = "$id" ] || { say 'refused it could not sign in'; exit 3; }
        sync
        say "allowed $id"
        BASH;

    public const CLEAR = <<<'BASH'
        answers 1 || exit 0
        follows || bare || { say taken; exit 3; }
        BASH;

    public const COPY = <<<'BASH'
        host=$1 aside=$2 tight=$3 id=$4 events=$5 total=$6 settings=$7
        next=$home/coresmith-replica pull=$home/coresmith-puller puller=coresmith-replica-puller kept=
        tidy() { systemctl stop "$puller" 2> /dev/null; rm -rf /var/lib/mysql-files/coresmith-replica /var/lib/mysql-files/coresmith-puller; }
        failed() {
            tidy
            if [ -n "$kept" ]; then systemctl start "$unit"; echo "failed kept $*" > "$work/said"; else echo "failed $*" > "$work/said"; fi
            exit 1
        }
        wrong() { { grep -hE 'ERROR|error|[Ff]ailed|denied' "$work/log" | tail -n 1; grep -hF '[ERROR]' "$pull/log.err" | head -n 1; } 2> /dev/null | head -n 1 | sed -E 's/^.*\[ERROR\] *(\[[A-Za-z0-9-]+\] *)*//; s/^ERROR [0-9]+ \([A-Z0-9]+\)( at line [0-9]+)?: *//'; }
        echo copying > "$work/said"
        echo "$total" > "$work/total"
        : > "$work/log"
        tidy
        if [ "$aside" != 1 ] && ! follows; then bare || failed 'it holds databases by now, so Coresmith left them alone'; fi
        if follows; then
            if [ "$tight" = 1 ]; then systemctl stop "$unit"; rm -rf "${data:?}"; else kept=1; fi
        fi
        [ -d "$home" ] || install -d -o mysql -g mysql -m 700 "$home"
        if maria; then
            install -d -o mysql -g mysql -m 700 "$next"
            exec 3<> "/dev/tcp/$host/3309" || failed 'the other server did not answer'
            cat "$work/word" >&3
            mbstream -x -C "$next" <&3 2> "$work/log" || failed "$(wrong)"
            exec 3>&-
            for info in "$next/mariadb_backup_binlog_info" "$next/xtrabackup_binlog_info" ''; do [ ! -s "$info" ] || break; done
            [ -n "$info" ] || failed 'the copy broke off before it was complete'
            read -r file place _ < "$info"
            mariadb-backup --prepare --use-memory=256M --target-dir="$next" > "$work/log" 2>&1 || failed "$(wrong)"
            rm -f "${next:?}/mariadb_backup_binlog_info" "${next:?}/xtrabackup_binlog_info"
        else
            server=$(command -v mysqld || echo /usr/libexec/mysqld)
            same=(--no-defaults "--innodb-page-size=$(carried innodb_page_size)" "--lower-case-table-names=$(carried lower_case_table_names)" "--log-error=$pull/log.err")
            opens() {
                : > "$pull/log.err"
                chown mysql:mysql "$pull/log.err"
                systemd-run --quiet --collect --unit="$puller" --property=User=mysql --property=Nice=10 --property=LimitNOFILE=65535 --property=TimeoutStopSec=1800 "$server" "${same[@]}" "--socket=$pull/s" "--pid-file=$pull/pid" --skip-networking --skip-log-bin --skip-replica-start --event-scheduler=OFF --mysqlx=OFF --innodb-buffer-pool-size=128M "$@" 2> "$work/log" || return 1
                until grep -qF 'ready for connections' "$pull/log.err"; do systemctl is-active --quiet "$puller" || return 1; sleep 0.5; done
            }
            install -d -o mysql -g mysql -m 700 "$pull"
            runuser -u mysql -- "$server" "${same[@]}" "--datadir=$pull/data" --initialize-insecure > "$work/log" 2>&1 || failed "$(wrong)"
            opens "--datadir=$pull/data" --plugin-load-add=mysql_clone.so "--clone-valid-donor-list=$host:3306" || failed "$(wrong)"
            printf "CLONE INSTANCE FROM 'coresmith_replica'@'%s':3306 IDENTIFIED BY '%s' DATA DIRECTORY = '%s';\n" "$host" "$(awk -F '"' '/^password/ { print $2 }' "$work/client")" "$next" | mysql --no-defaults --socket="$pull/s" --user=root 2> "$work/log" || failed "$(wrong)"
            systemctl stop "$puller"
            opens "--datadir=$next" "--innodb-data-file-path=$(carried innodb_data_file_path)" || failed "$(wrong)"
            systemctl stop "$puller"
            { read -r file; read -r place; } < <(awk 'on { print; exit } /\.[0-9]+$/ { print; on = 1 }' "$next/#clone/#status_recovery")
        fi
        file=${file##*/}
        case "$place" in '' | *[!0-9]*) failed 'it did not say where the copy ends' ;; esac
        systemctl stop "$unit"
        if [ "$aside" = 1 ] && [ -d "$data/mysql" ]; then
            touch "$data"
            mv "$data" "$data.coresmith-$(date +%s)" || failed 'the data from before the switch could not be set aside'
        fi
        rm -rf "${data:?}"
        [ ! -e "$data" ] || failed "$data is a disk of its own"
        mv "$next" "$data" || failed 'the copy could not take its place'
        chown -R mysql:mysql "$data"
        chmod 750 "$data"
        ! command -v restorecon > /dev/null || restorecon -R "$data"
        [ ! -s "$work/carry" ] || install -m 600 "$work/carry" /etc/mysql/debian.cnf
        kept=
        { echo '[mysqld]'; cat "$work/settings"; } > "$settings.next" && chmod 644 "$settings.next" && lasting "$settings.next" "$settings"
        writes "$id" replica
        echo "$events" > "$work/events"
        began=$(date +%s)
        systemctl reset-failed "$unit" 2> /dev/null
        systemctl enable --quiet "$unit"
        systemctl start "$unit"
        comes_up 21600 || failed "$(logged "$began")"
        obeys "$id" || { systemctl stop "$unit"; failed 'its own settings overrule the ones a replica needs'; }
        points "$host" "$file:$place" || failed "$(wrong)"
        sync
        tidy
        echo "done $(date +%s)" > "$work/said"
        BASH;

    public const GUARD = self::HEARD . <<<'BASH'
        export LC_ALL=C
        conf=$1 other=$2 tries=$3 work=/var/coresmith/replica-mysql
        [ -s "$conf" ] || exit 0
        if grep -qx 'read_only = ON' "$conf"; then
            shown=$(timeout 10 mysql --protocol=socket --connect-timeout=3 -e 'SHOW REPLICA STATUS\G' 2> /dev/null || timeout 10 mysql --protocol=socket --connect-timeout=3 -e 'SHOW SLAVE STATUS\G' 2> /dev/null)
            [ "$(grep -cE '^ *(Slave|Replica)_(IO|SQL)_Running: Yes$' <<< "$shown")" != 2 ] || ! grep -qE '^ *Seconds_Behind_(Master|Source): 0$' <<< "$shown" || { heard > "$work/current.next" && mv -f "$work/current.next" "$work/current"; }
            exit 0
        fi
        mine=$(awk -F ' = ' '$1 == "server_id" { print $2; exit }' "$conf")
        for try in $(seq "$tries"); do
            read -r theirs reads <<< "$(timeout 8 mysql --defaults-extra-file="$work/client" --protocol=tcp --host="$other" --port=3306 --connect-timeout=2 -NBe "SELECT @@global.server_id, IF(@@global.read_only IN ('0', 'OFF'), 0, 1)" 2> /dev/null)"
            case "${theirs:-}" in
                '' | *[!0-9]*) [ "$try" = "$tries" ] || sleep 2 ;;
                *) { [ "$reads" = 0 ] && [ "$theirs" -gt "${mine:-0}" ]; } || exit 0; echo 'Another server has taken over these databases, so this one stays off.'; exit 77 ;;
            esac
        done
        exit 0

        BASH;

    public const WATCH = <<<'BASH'
        other=$1 guard=/usr/local/bin/coresmith-replica-mysql-guard units=/etc/systemd/system
        cat > "$guard.next" && chmod 755 "$guard.next" && lasting "$guard.next" "$guard" || exit 1
        install -d -m 700 "$work"
        echo "$other" > "$work/other"
        one=$(systemctl show --property=Id --value "$unit"); [ -n "$one" ] || one=$unit.service
        install -d -m 755 "$units/$one.d"
        printf '[Service]\nExecStartPre=+/bin/bash -c "[ ! -s %s ] || /bin/bash %s %s %s 8; [ $$? -ne 77 ]"\n' "$guard" "$guard" "$conf" "$other" > "$units/$one.d/coresmith-replica.next"
        chmod 644 "$units/$one.d/coresmith-replica.next"
        lasting "$units/$one.d/coresmith-replica.next" "$units/$one.d/coresmith-replica.conf"
        printf '[Unit]\nDescription=Keep the database off after another server took over\n\n[Service]\nType=oneshot\nExecStart=/bin/bash -c "[ -s %s ] && systemctl is-active --quiet %s || exit 0; /bin/bash %s %s %s 1; [ $$? -ne 77 ] || systemctl stop %s"\n' "$guard" "$one" "$guard" "$conf" "$other" "$one" > "$units/coresmith-replica-mysql-guard.service"
        printf '[Unit]\nDescription=Ask the other server every 15 seconds whether it took over\n\n[Timer]\nOnActiveSec=15\nOnUnitActiveSec=15\nAccuracySec=1\n\n[Install]\nWantedBy=timers.target\n' > "$units/coresmith-replica-mysql-guard.timer"
        chmod 644 "$units"/coresmith-replica-mysql-guard.*
        systemctl daemon-reload
        systemctl enable --quiet --now coresmith-replica-mysql-guard.timer
        sync
        BASH;

    public const LOOK = <<<'BASH'
        version=$(value version)
        [ -n "$version" ] || exit 0
        reads=$(reads)
        echo "@@live $((1 - reads)) $(awk -F . '{ print $1 * 100 + $2 }' <<< "$version")"
        [ "$reads" = 0 ] && [ -s "$work/other" ] || exit 0
        shown=$(there "$(cat "$work/other")" -e "SHOW $word STATUS\G")
        [ "$(field Last_IO_Errno)" != 1236 ] || echo '@@slot lost'
        if [ "$(field IO_Running)" = Yes ] && [ "$(field SQL_Running)" = Yes ]; then
            behind=$(ask -NB -e 'SHOW BINARY LOGS' | awk -v file="$(field Relay_Master_Log_File)" -v at="$(field Exec_Master_Log_Pos)" '$1 == file { on = 1; sum = -at } on { sum += $2 } END { printf "%.0f", (sum > 0 ? sum : 0) }')
            late=$(field Seconds_Behind_Master)
            case "$late" in '' | *[!0-9]*) late=0 ;; esac
            echo "@@follows streaming ${behind:-0} $late"
            systemctl disable --now coresmith-replica-stream.socket 2> /dev/null
            rm -f /var/coresmith/replica-mysql/word
        fi
        exit 0
        BASH;

    public const LOOK_AT_REPLICA = <<<'BASH'
        if systemctl is-active --quiet coresmith-replica-mysql; then
            echo '@@copying'
            echo "@@copied $(du -sxB1 "$home/coresmith-replica" 2> /dev/null | cut -f 1) $(cat "$work/total")"
        elif [ -s "$work/said" ]; then
            sed 's/^/@@copy /' "$work/said"
        fi
        reads=$(reads)
        if [ -z "$reads" ]; then echo '@@down'; exit 0; fi
        shows
        last=$(since)
        [ "$(field IO_Running)" = Yes ] && receives=1 || receives=0
        echo "@@replica $reads ${last:-0} $receives"
        wrong=$(field Last_SQL_Error)
        if [ -z "$wrong" ]; then
            case "$(field Last_IO_Errno)" in 2002 | 2003 | 2005 | 2006 | 2013) wrong="it can't reach the server with the live databases" ;; *) wrong=$(field Last_IO_Error) ;; esac
        fi
        [ -z "$wrong" ] || echo "@@said ERROR: $(head -c 400 <<< "$wrong")"
        exit 0
        BASH;

    public const STOP = <<<'BASH'
        locks "$1" "$2" "$3"
        [ "$(reads)" = 0 ] || { say elsewhere; exit 3; }
        back() { maria || ask -e 'SET GLOBAL super_read_only = OFF'; ask -e "SET GLOBAL read_only = OFF; SET GLOBAL event_scheduler = $1"; }
        events=$(ask -NB -e "SELECT IF(@@global.event_scheduler IN ('ON', '1'), 'ON', 'OFF')")
        echo "$events" > "$work/events"
        ask -e 'SET GLOBAL event_scheduler = OFF'
        ask -e 'SET GLOBAL read_only = ON' || { back "$events"; say busy; exit 76; }
        maria || ask -e 'SET GLOBAL super_read_only = ON'
        end=$(position)
        for try in $(seq 60); do
            shown=$(there "$(cat "$work/other")" -e "SHOW $word STATUS\G")
            ! reached "$(applied)" "$end" || break
            sleep 1
        done
        reached "$(applied)" "$end" || { back "$events"; say behind; exit 3; }
        systemctl stop --no-block "$unit"
        for try in $(seq 20); do systemctl is-active --quiet "$unit" || break; sleep 0.1; done
        ! systemctl is-active --quiet "$unit" || { back "$events"; say unclean; exit 3; }
        say "stopped $end"
        BASH;

    public const FENCE = <<<'BASH'
        systemctl stop "$unit"
        ! systemctl is-active --quiet "$unit" && say fenced
        BASH;

    public const PROMOTE = <<<'BASH'
        upto=$1
        if ! follows; then
            [ "$upto" = - ] && [ "$(reads)" = 0 ] && [ -s "$work/took" ] && say "live $(cat "$work/took")" && exit 0
            say elsewhere
            exit 3
        fi
        shows || { say "refused it isn't set up as a replica"; exit 3; }
        last=$(since)
        if [ "$upto" != - ]; then
            for try in $(seq 60); do shows; ! reached "$(applied)" "$upto" || break; sleep 1; done
            reached "$(applied)" "$upto" || { say behind; exit 3; }
        fi
        ask -e "STOP $word IO_THREAD" 2> /dev/null
        for try in $(seq 100); do
            shows
            [ "$(field SQL_Running)" = Yes ] || break
            ! reached "$(applied)" "$(field Master_Log_File):$(field Read_Master_Log_Pos)" || break
            ! drained || break
            sleep 1
        done
        said=$(ask -e "STOP $word; RESET $word ALL" 2>&1) || { say "refused $(grep -m 1 ERROR <<< "$said")"; exit 3; }
        at=$(position)
        writes "$(setting server_id)" live
        maria || ask -e 'SET GLOBAL super_read_only = OFF'
        ask -e 'SET GLOBAL read_only = OFF' || { say 'refused it stays read-only'; exit 3; }
        ask -NB -e "SELECT CONCAT('ALTER DEFINER = ', QUOTE(SUBSTRING_INDEX(DEFINER, '@', 1)), '@', QUOTE(SUBSTRING_INDEX(DEFINER, '@', -1)), ' EVENT \`', REPLACE(EVENT_SCHEMA, '\`', '\`\`'), '\`.\`', REPLACE(EVENT_NAME, '\`', '\`\`'), '\` ENABLE;') FROM information_schema.EVENTS WHERE STATUS LIKE '%SIDE_DISABLED'" | ask 2> /dev/null
        ask -e "SET GLOBAL event_scheduler = $(cat "$work/events" 2> /dev/null || echo ON)" 2> /dev/null
        rm -f /var/coresmith/replica-mysql/said /var/coresmith/replica-mysql/current
        echo "${last:-0} $at" > "$work/took"
        sync
        say "live ${last:-0} $at"
        BASH;

    public const AGAIN = <<<'BASH'
        systemctl start "$unit"
        answers 240 || { say down; exit 3; }
        follows || { maria || ask -e 'SET GLOBAL super_read_only = OFF'; ask -e "SET GLOBAL read_only = OFF; SET GLOBAL event_scheduler = $(cat "$work/events" 2> /dev/null || echo ON)"; }
        BASH;

    public const FOLLOW = <<<'BASH'
        host=$1 at=$2 began=$(date +%s)
        if follows && shows && [ "$(field IO_Running)" = Yes ] && [ "$(field SQL_Running)" = Yes ]; then say follows; exit 0; fi
        case "$at" in *.[0-9]*:[0-9]*) ;; *) say 'refused it needs a fresh copy'; exit 3 ;; esac
        id=$(there "$host" -NB -e 'SELECT @@global.server_id + 1')
        case "$id" in '' | *[!0-9]*) say 'refused the live one did not answer'; exit 3 ;; esac
        writes "$id" replica
        systemctl start "$unit"
        answers 240 || { say "refused $(logged "$began")"; exit 3; }
        obeys "$id" || { systemctl stop "$unit"; say 'refused its own settings overrule the ones a replica needs'; exit 3; }
        points "$host" "$at" || { say "refused $(grep -m 1 ERROR "$work/log")"; exit 3; }
        for try in $(seq 40); do shows; [ "$(field IO_Running)" != Yes ] || break; sleep 0.5; done
        [ "$(field IO_Running)" = Yes ] && [ "$(field SQL_Running)" = Yes ] || { say "refused $(field Last_IO_Error) $(field Last_SQL_Error)"; exit 3; }
        rm -f /var/coresmith/replica-mysql/took
        sync
        say follows
        BASH;

    public const FORBID = <<<'BASH'
        history=$1
        systemctl disable --now coresmith-replica-mysql-guard.timer coresmith-replica-stream.socket 2> /dev/null
        rm -f /etc/systemd/system/*.service.d/coresmith-replica.conf /etc/systemd/system/coresmith-replica-mysql-guard.service /etc/systemd/system/coresmith-replica-mysql-guard.timer /etc/systemd/system/coresmith-replica-stream.socket /etc/systemd/system/coresmith-replica-stream@.service /usr/local/bin/coresmith-replica-mysql-guard
        systemctl daemon-reload
        ask -e "DROP USER IF EXISTS 'coresmith_replica'@'localhost', 'coresmith_replica'@'127.0.0.1'" || exit 1
        if maria && [ -s "$conf" ] && [ ! -e "$history" ]; then mv "$conf" "$history" && say handed; else rm -f "$conf"; fi
        find /var/coresmith/replica-mysql -type f -delete 2> /dev/null
        rmdir /var/coresmith/replica-mysql 2> /dev/null
        exit 0
        BASH;

    public const FORGET = <<<'BASH'
        left=$1; shift
        [ "$left" = 1 ] || follows || [ ! -d "$data/mysql" ] || { say elsewhere; exit 3; }
        systemctl stop coresmith-replica-mysql coresmith-replica-puller 2> /dev/null
        systemctl disable --now coresmith-replica-mysql-guard.timer 2> /dev/null
        systemctl disable --now "$unit" 2> /dev/null
        if command -v apt-get > /dev/null; then
            apt-get -o DPkg::Lock::Timeout=300 purge -y "$@" > /dev/null 2>&1
            apt-get -o DPkg::Lock::Timeout=300 autoremove --purge -y > /dev/null 2>&1
        else
            dnf remove -y --noautoremove "$@" > /dev/null 2>&1
        fi
        rm -rf "${data:?}" "${data:?}".coresmith-* /var/lib/mysql-files
        rm -f "$conf" /etc/mysql/conf.d/coresmith-*.cnf /etc/mysql/mariadb.conf.d/coresmith-*.cnf /etc/my.cnf.d/coresmith-*.cnf
        rm -f /etc/systemd/system/*.service.d/coresmith-replica.conf /etc/systemd/system/coresmith-replica-mysql-guard.service /etc/systemd/system/coresmith-replica-mysql-guard.timer /usr/local/bin/coresmith-replica-mysql-guard
        systemctl daemon-reload
        find /var/coresmith/replica-mysql -type f -delete 2> /dev/null
        rmdir /var/coresmith/replica-mysql 2> /dev/null
        exit 0
        BASH;

    public const SWEEP = <<<'BASH'
        days=$1
        find "$(dirname "$data")" -maxdepth 1 -type d -name "$(basename "$data").coresmith-*" -mmin "+$((days * 1440))" -exec rm -rf {} +
        BASH;
}
