<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Process;

use App\Models\Application;
use App\Services\SafeName;
use App\Services\Server\Selinux;
use App\Services\SSH\SSHConnection;

final class WakeOnVisit
{
    public const SOCKET = '/run/coresmith-wake.sock';

    public const DIRECTORY = '/var/lib/coresmith-wake';

    public const SCRIPT_PATH = '/usr/local/libexec/coresmith/wake-app';

    public const PHP_SOCKETS = '/var/run/php';

    public const HEADER = 'X-Coresmith-Wake';

    public const WAIT_SECONDS = 25;

    public const SCRIPT = <<<'BASH'
        set -u
        dir=$1 wait=$2 sockets=$3 slug= lines=0
        reply() {
          printf 'HTTP/1.1 %s\r\nContent-Length: 0\r\nConnection: close\r\n\r\n' "$1"
          exit 0
        }
        shopt -s nocasematch
        while IFS= read -r -t 5 line; do
          line=${line%$'\r'}
          [ -n "$line" ] || break
          lines=$((lines + 1))
          [ "$lines" -le 500 ] || reply '431 Request Header Fields Too Large'
          case $line in x-coresmith-wake:*) slug=${line#*:} ;; esac
        done
        shopt -u nocasematch
        slug=${slug#"${slug%%[![:space:]]*}"}
        slug=${slug%"${slug##*[![:space:]]}"}
        [[ $slug =~ ^[a-z0-9][a-z0-9-]{0,62}$ ]] || reply '400 Bad Request'
        file=$dir/$slug
        [ -f "$file" ] || reply '200 OK'
        units=() port= socket=
        while read -r kind value; do
          case $kind in
            unit) if [[ $value =~ ^coresmith-app-${slug}-[a-z0-9]{1,32}$ ]]; then units+=("$value"); fi ;;
            port) if [[ $value =~ ^[0-9]{1,5}$ ]]; then port=$value; fi ;;
            socket) if [ "$value" = "$sockets/coresmith-app-$slug-fpm.sock" ]; then socket=$value; fi ;;
          esac
        done < "$file"
        if [ ${#units[@]} -gt 0 ]; then systemctl start --no-block -- "${units[@]}" > /dev/null 2>&1; fi
        ready() {
          if [ -n "$port" ]; then (exec 3<> "/dev/tcp/127.0.0.1/$port") 2> /dev/null || return 1; fi
          if [ -n "$socket" ]; then [ -S "$socket" ] || return 1; fi
          return 0
        }
        deadline=$((SECONDS + wait))
        until ready; do
          [ "$SECONDS" -lt "$deadline" ] || reply '503 Service Unavailable'
          sleep 0.2
        done
        rm -f -- "$file"
        reply '200 OK'

        BASH;

    public const INSTALL = <<<'BASH'
        set -eu
        [[ $4 =~ ^[a-z0-9][a-z0-9-]{0,62}$ ]] || exit 2
        script=/usr/local/libexec/coresmith/wake-app units=/etc/systemd/system armed=/var/lib/coresmith-wake changed=0
        install -d -m 0755 "${script%/*}" "$armed"
        put() {
          printf '%s' "$2" | base64 -d > "$1.next"
          chmod "$3" "$1.next"
          if cmp -s "$1.next" "$1"; then rm -f "$1.next"; chmod "$3" "$1"; return 1; fi
          mv -f "$1.next" "$1"
          changed=1
        }
        existed=0 listen=0
        [ ! -e "$units/coresmith-wake.socket" ] || existed=1
        put "$script" "$1" 0755 || true
        put "$units/coresmith-wake.socket" "$2" 0644 && listen=$existed || true
        put "$units/coresmith-wake@.service" "$3" 0644 || true
        [ "$changed" = 0 ] || systemctl daemon-reload
        systemctl enable --quiet --now coresmith-wake.socket
        if [ "$listen" = 1 ] || ! systemctl is-active --quiet coresmith-wake.socket; then systemctl reset-failed coresmith-wake.socket; systemctl restart coresmith-wake.socket; fi
        printf '%s' "$5" | base64 -d > "$armed/$4.next"
        chmod 0644 "$armed/$4.next"
        mv -f "$armed/$4.next" "$armed/$4"

        BASH;

    public function socketUnit(): string
    {
        $socket = self::SOCKET;

        return <<<UNIT
            [Unit]
            Description=Wakes sleeping apps on their next visit

            [Socket]
            ListenStream={$socket}
            SocketUser=root
            SocketGroup=caddy
            SocketMode=0660
            Accept=yes
            MaxConnections=64

            [Install]
            WantedBy=sockets.target

            UNIT;
    }

    public function serviceUnit(): string
    {
        $start = Selinux::START_UNCONFINED . ' bash ' . self::SCRIPT_PATH . ' ' . self::DIRECTORY . ' ' . self::WAIT_SECONDS . ' ' . self::PHP_SOCKETS;

        return <<<UNIT
            [Unit]
            Description=Wakes a sleeping app for a visit

            [Service]
            ExecStart={$start}
            StandardInput=socket
            StandardOutput=socket
            StandardError=journal
            LogLevelMax=warning
            RuntimeMaxSec=60
            CollectMode=inactive-or-failed

            UNIT;
    }

    /**
     * @param  list<string>  $units
     */
    public function file(array $units, ?int $port, ?string $socket): string
    {
        $lines = array_map(fn(string $unit): string => "unit {$unit}", $units);

        if ($port !== null) {
            $lines[] = "port {$port}";
        }

        if ($socket !== null) {
            $lines[] = "socket {$socket}";
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param  list<string>  $units
     */
    public function arm(SSHConnection $connection, Application $application, array $units, ?int $port, ?string $socket): void
    {
        $arguments = [
            self::INSTALL,
            'coresmith-wake',
            base64_encode(self::SCRIPT),
            base64_encode($this->socketUnit()),
            base64_encode($this->serviceUnit()),
            SafeName::assertSlug($application->slug),
            base64_encode($this->file($units, $port, $socket)),
        ];

        $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), $arguments)), sudo: true)->throw();
    }

    public function disarm(SSHConnection $connection, Application $application): void
    {
        $connection->execute('rm -f ' . escapeshellarg(self::path($application)), sudo: true);
    }

    public static function path(Application $application): string
    {
        return self::DIRECTORY . '/' . SafeName::assertSlug($application->slug);
    }
}
