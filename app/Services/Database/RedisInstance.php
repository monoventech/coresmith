<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\RedisRole;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Sleep;
use RuntimeException;

final class RedisInstance
{
    public const FIRST_PORT = 6380;

    public const LAST_PORT = 6479;

    public const CONFIG_DIR = '/etc/coresmith-redis';

    public const DATA_DIR = '/var/lib/coresmith-redis';

    public const ATTEMPTS = 10;

    public static function user(int $port): string
    {
        return "coresmith-redis-{$port}";
    }

    public static function unit(int $port): string
    {
        return self::user($port) . '.service';
    }

    public static function configPath(int $port): string
    {
        return self::CONFIG_DIR . "/{$port}.conf";
    }

    public static function dataPath(int $port): string
    {
        return self::DATA_DIR . "/{$port}";
    }

    public function create(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role): void
    {
        $user = self::user($port);

        $connection->execute("id -u {$user} >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin --user-group {$user}", sudo: true)->throw();
        $connection->execute('install -d -m 0755 ' . self::CONFIG_DIR . ' ' . self::DATA_DIR . " && install -d -m 0700 -o {$user} -g {$user} " . self::dataPath($port), sudo: true)->throw();
        $connection->execute("install -m 0640 -o root -g {$user} /dev/null " . self::configPath($port), sudo: true)->throw();
        $connection->uploadContent($this->config($port, $password, $memoryMb, $role), self::configPath($port));
        $connection->uploadContent($this->unitFile($port), self::unitPath($port));
        $connection->execute('systemctl daemon-reload && systemctl enable ' . self::unit($port) . ' && systemctl restart ' . self::unit($port), sudo: true)->throw();

        $this->assertAnswers($connection, $port, $password);
    }

    public function changePassword(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role): void
    {
        $connection->uploadContent($this->config($port, $password, $memoryMb, $role), self::configPath($port));
        $connection->execute('systemctl restart ' . self::unit($port), sudo: true)->throw();

        $this->assertAnswers($connection, $port, $password);
    }

    public function apply(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role): void
    {
        $connection->uploadContent($this->config($port, $password, $memoryMb, $role), self::configPath($port));

        $sets = array_map(
            fn(string $key, string $value): string => 'test "$(redis-cli -p ' . $port . ' CONFIG SET ' . $key . ' "' . $value . '")" = OK',
            array_keys($settings = ['maxmemory' => "{$memoryMb}mb", ...$role->settings()]),
            array_values($settings),
        );

        $connection->executeWithInput('sh -c ' . escapeshellarg('REDISCLI_AUTH="$(cat)"; export REDISCLI_AUTH; ' . implode(' && ', $sets)), $password, sudo: true)->throw();

        if ($role === RedisRole::Cache) {
            $data = self::dataPath($port);
            $connection->execute('rm -rf ' . escapeshellarg("{$data}/appendonlydir") . ' ' . escapeshellarg("{$data}/appendonly.aof") . ' ' . escapeshellarg("{$data}/dump.rdb"), sudo: true)->throw();
        }
    }

    public function restore(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, string $dump, int $memoryMb, RedisRole $role): int
    {
        $user = self::user($port);
        $data = self::dataPath($port);

        $connection->uploadContent($this->config($port, $password, $memoryMb, $role, loading: true), self::configPath($port));
        $connection->execute('systemctl stop ' . self::unit($port)
            . ' && rm -rf ' . escapeshellarg("{$data}/appendonlydir") . ' ' . escapeshellarg("{$data}/appendonly.aof")
            . " && install -m 600 -o {$user} -g {$user} " . escapeshellarg($dump) . ' ' . escapeshellarg("{$data}/dump.rdb")
            . ' && systemctl start ' . self::unit($port), sudo: true)->throw();

        $this->assertAnswers($connection, $port, $password);

        $used = $role === RedisRole::Mixed ? $this->usedMb($connection, $port, $password) : null;
        $memory = $used !== null && $used > $memoryMb ? RedisMemory::roomFor($used) : $memoryMb;

        $this->apply($connection, $port, $password, $memory, $role);

        return $memory;
    }

    public function usedMb(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password): ?int
    {
        $info = $connection->executeWithInput('sh -c ' . escapeshellarg("REDISCLI_AUTH=\"\$(cat)\" exec redis-cli -p {$port} INFO memory"), $password, sudo: true);

        return $info->successful() && preg_match('/^used_memory:(\d+)/m', $info->output, $matches) === 1 ? (int) ceil((int) $matches[1] / 1048576) : null;
    }

    public function drop(SSHConnection $connection, int $port): void
    {
        $user = self::user($port);

        $connection->execute('systemctl disable --now ' . self::unit($port) . ' || true', sudo: true);
        $connection->execute('rm -f ' . self::unitPath($port) . ' ' . self::configPath($port) . ' && rm -rf ' . self::dataPath($port) . ' && systemctl daemon-reload', sudo: true)->throw();
        $connection->execute("if id -u {$user} >/dev/null 2>&1; then userdel {$user}; fi", sudo: true)->throw();
    }

    private function config(int $port, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role, bool $loading = false): string
    {
        return implode("\n", [
            'bind 127.0.0.1',
            "port {$port}",
            'protected-mode yes',
            "requirepass {$password}",
            'dir ' . self::dataPath($port),
            'daemonize no',
            'logfile ""',
            "maxmemory {$memoryMb}mb",
            ...array_map(fn(string $line): string => $loading && $line === 'appendonly yes' ? 'appendonly no' : $line, $role->configLines()),
        ]) . "\n";
    }

    private function unitFile(int $port): string
    {
        $user = self::user($port);
        $config = self::configPath($port);
        $data = self::dataPath($port);

        return <<<UNIT
        [Unit]
        Description=Coresmith Redis on port {$port}
        After=network.target

        [Service]
        Type=simple
        User={$user}
        Group={$user}
        ExecStart=/usr/bin/redis-server {$config}
        Restart=always
        RestartSec=2
        LimitNOFILE=10032
        UMask=0077
        NoNewPrivileges=true
        ProtectSystem=strict
        ProtectHome=true
        PrivateTmp=true
        PrivateDevices=true
        ProtectKernelTunables=true
        ProtectKernelModules=true
        ProtectControlGroups=true
        RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
        ReadWritePaths={$data}

        [Install]
        WantedBy=multi-user.target

        UNIT;
    }

    private static function unitPath(int $port): string
    {
        return '/etc/systemd/system/' . self::unit($port);
    }

    private function assertAnswers(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password): void
    {
        $ping = 'sh -c ' . escapeshellarg("REDISCLI_AUTH=\"\$(cat)\" exec redis-cli -p {$port} ping");

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            if (trim($connection->executeWithInput($ping, $password, sudo: true)->output) === 'PONG') {
                return;
            }

            Sleep::for(1)->second();
        }

        throw new RuntimeException("Redis on port {$port} didn't answer after it started. Its log is in journalctl -u " . self::user($port) . '.');
    }
}
