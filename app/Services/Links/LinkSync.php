<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Links;

use App\Models\Server;
use App\Models\ServerLink;
use App\Services\FrontDoor\WireGuard;
use App\Services\Server\FirewallManagerFactory;
use App\Services\Server\Selinux;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Sleep;

final class LinkSync
{
    public const INTERFACE = 'coresmith-link';

    public const HANDSHAKE_SECONDS = 45;

    private const FRESH_SECONDS = 180;

    private const POLL_SECONDS = 3;

    private const KEY = 'install -d -m 700 /etc/wireguard && (umask 077; [ -s /etc/wireguard/coresmith-link.key ] || wg genkey > /etc/wireguard/coresmith-link.key) && wg pubkey < /etc/wireguard/coresmith-link.key';

    private const PEERS = <<<'BASH'
        set -e
        umask 077
        name=coresmith-link address=$1 port=$2 wanted=" " kept=" "
        shift 2
        file="/etc/wireguard/$name.conf"
        {
          printf '[Interface]\nAddress = %s/32\nListenPort = %s\nPostUp = wg set %%i private-key /etc/wireguard/%s.key\n' "$address" "$port" "$name"
          for peer in "$@"; do read -r key at endpoint <<< "$peer"; printf 'PostUp = ip route replace unreachable %s/32 metric 9000\n' "$at"; done
          for peer in "$@"; do
            read -r key at endpoint <<< "$peer"
            printf '\n[Peer]\nPublicKey = %s\nAllowedIPs = %s/32\nPersistentKeepalive = 25\n' "$key" "$at"
            [ "$endpoint" = - ] || printf 'Endpoint = %s\n' "$endpoint"
          done
        } > "$file.next"
        mv -f "$file.next" "$file"
        systemctl enable --quiet "wg-quick@$name"
        case "$(ip -4 -o addr show dev "$name" 2>/dev/null)" in
          *" $address/32 "*) ;;
          *) ip link delete dev "$name" 2>/dev/null || true; systemctl restart "wg-quick@$name"; exit 0 ;;
        esac
        wg set "$name" private-key "/etc/wireguard/$name.key" listen-port "$port"
        for peer in "$@"; do
          read -r key at endpoint <<< "$peer"
          wanted="$wanted$key "
          wg set "$name" peer "$key" allowed-ips "$at/32" persistent-keepalive 25
          met=$(wg show "$name" latest-handshakes | awk -v key="$key" '$1 == key { print $2 }')
          [ "$endpoint" = - ] || [ "$(( $(date +%s) - ${met:-0} ))" -lt 180 ] || wg set "$name" peer "$key" endpoint "$endpoint"
          ip route replace "$at/32" dev "$name"
          ip route replace unreachable "$at/32" metric 9000
          kept="$kept$at "
        done
        for at in $(ip route show type unreachable metric 9000 | awk '{ print $2 }'); do
          case "$kept" in *" ${at%/32} "*) ;; *) ip route del unreachable "$at" metric 9000 2>/dev/null || true ;; esac
        done
        for key in $(wg show "$name" peers); do
          case "$wanted" in *" $key "*) ;; *) wg set "$name" peer "$key" remove ;; esac
        done
        BASH;

    private const DOORS = <<<'BASH'
        set -e
        name=coresmith-link address=$1 wanted=" ${*:2} " changed=0 units=/etc/systemd/system
        shift
        put() { if cmp -s "$1.next" "$1"; then rm -f "$1.next"; else mv -f "$1.next" "$1"; changed=1; fi; }
        for port in "$@"; do
          printf '[Unit]\nDescription=Port %s for apps on linked servers\nDefaultDependencies=no\nBindsTo=wg-quick@%s.service\nAfter=wg-quick@%s.service\nConflicts=shutdown.target\nBefore=shutdown.target\n\n[Socket]\nListenStream=%s:%s\nBindToDevice=%s\n\n[Install]\nWantedBy=wg-quick@%s.service\n' "$port" "$name" "$name" "$address" "$port" "$name" "$name" > "$units/$name-$port.socket.next"
          printf '[Unit]\nDescription=Port %s for apps on linked servers\nRequires=%s-%s.socket\nAfter=%s-%s.socket\n\n[Service]\nExecStart=/usr/lib/systemd/systemd-socket-proxyd --connections-max=4096 127.0.0.1:%s\nUser=nobody\nLimitNOFILE=16384\n' "$port" "$name" "$port" "$name" "$port" "$port" > "$units/$name-$port.service.next"
          put "$units/$name-$port.socket"
          put "$units/$name-$port.service"
        done
        for old in "$units/$name"-*.socket; do
          [ -e "$old" ] || continue
          port=${old##*-} port=${port%.socket}
          case "$wanted" in *" $port "*) continue ;; esac
          systemctl disable --now "$name-$port.socket" "$name-$port.service" 2>/dev/null || true
          rm -f "$old" "$units/$name-$port.service"
          echo "closed $port"
          changed=1
        done
        [ "$changed" = 0 ] || systemctl daemon-reload
        for port in "$@"; do
          systemctl enable --quiet "$name-$port.socket"
          systemctl is-active --quiet "$name-$port.socket" || systemctl restart "$name-$port.socket"
        done
        BASH;

    private const LET_DOORS_OPEN = '{ ! getsebool systemd_socket_proxyd_bind_any systemd_socket_proxyd_connect_any | grep -q off || setsebool -P systemd_socket_proxyd_bind_any=on systemd_socket_proxyd_connect_any=on; }';

    private const GONE = "systemctl disable --now 'wg-quick@coresmith-link' 2>/dev/null; ip route flush type unreachable metric 9000 2>/dev/null; rm -f /etc/wireguard/coresmith-link.conf /etc/wireguard/coresmith-link.key";

    public function __construct(private readonly WireGuard $wireGuard) {}

    public function prepare(SSHConnection $connection): void
    {
        $server = $connection->server();

        $this->wireGuard->install($connection);
        $server->forceFill(['link_key' => trim($connection->execute(self::KEY, sudo: true)->throw()->output)])->save();
    }

    /**
     * @param  list<Server>  $others
     * @param  list<int>  $ports
     */
    public function apply(SSHConnection $connection, array $others, array $ports): void
    {
        $server = $connection->server();
        $firewall = FirewallManagerFactory::for($server);
        $address = LinkAddresses::of($server);
        $peers = array_map(fn(Server $other): string => implode(' ', [$other->link_key, LinkAddresses::of($other), LinkAddresses::endpoint($other, $server) ?? '-']), $others);

        $connection->execute($firewall->allow(ServerLink::PORT, 'udp'), sudo: true)->throw();
        $connection->execute($this->script(self::PEERS, $address, (string) ServerLink::PORT, ...$peers), sudo: true)->throw();

        if ($ports !== []) {
            $connection->execute(Selinux::whereOn(self::LET_DOORS_OPEN), sudo: true);
        }

        $closed = $connection->execute($this->script(self::DOORS, $address, ...array_map(strval(...), $ports)), sudo: true)->throw()->output;

        foreach ($ports as $port) {
            $connection->execute($firewall->allowOn(self::INTERFACE, $port), sudo: true)->throw();
        }

        $this->shut($connection, $closed);
    }

    public function remove(SSHConnection $connection): void
    {
        $this->shut($connection, $connection->execute($this->script(self::DOORS, '-'), sudo: true)->throw()->output);
        $connection->execute(self::GONE, sudo: true)->throw();
        $connection->execute(FirewallManagerFactory::for($connection->server())->remove(ServerLink::PORT, 'udp'), sudo: true);
    }

    public function met(SSHConnection $connection, Server $other): bool
    {
        for ($attempt = 0; $attempt <= intdiv(self::HANDSHAKE_SECONDS, self::POLL_SECONDS); $attempt++) {
            $said = $connection->execute('ping -c 1 -W 2 ' . escapeshellarg(LinkAddresses::of($other)) . ' >/dev/null 2>&1; wg show ' . self::INTERFACE . ' latest-handshakes', sudo: true)->output;

            if (preg_match('/^' . preg_quote((string) $other->link_key, '/') . '\s+(\d+)$/m', $said, $at) === 1 && now()->getTimestamp() - (int) $at[1] <= self::FRESH_SECONDS) {
                return true;
            }

            Sleep::for(self::POLL_SECONDS)->seconds();
        }

        return false;
    }

    public function opens(SSHConnection $connection, Server $other, int $port): bool
    {
        return $connection->execute('timeout 5 bash -c ' . escapeshellarg('exec 3<>/dev/tcp/' . LinkAddresses::of($other) . "/{$port}"))->successful();
    }

    private function shut(SSHConnection $connection, string $closed): void
    {
        preg_match_all('/^closed (\d+)$/m', $closed, $ports);

        foreach ($ports[1] as $port) {
            $connection->execute(FirewallManagerFactory::for($connection->server())->removeOn(self::INTERFACE, (int) $port), sudo: true);
        }
    }

    private function script(string $script, string ...$arguments): string
    {
        return 'bash -c ' . implode(' ', array_map(escapeshellarg(...), [$script, 'link', ...$arguments]));
    }
}
