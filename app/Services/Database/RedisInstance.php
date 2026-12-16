<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\RedisRole;
use App\Exceptions\RedisSettingsRefused;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Sleep;
use RuntimeException;

final class RedisInstance
{
    public const FIRST_PORT = 6380;

    public const LAST_PORT = 6479;

    public const CONFIG_DIR = '/etc/coresmith-redis';

    public const DATA_DIR = '/var/lib/coresmith-redis';

    private const LABEL = <<<'BASH'
    if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then
      command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils || exit 1
      semanage port -a -t redis_port_t -p tcp {port} 2>/dev/null || semanage port -m -t redis_port_t -p tcp {port} || exit 1
      semanage fcontext -a -t redis_var_lib_t '{data}(/.*)?' 2>/dev/null || true
      restorecon -RF {data}
    fi
    BASH;

    public const ATTEMPTS = 10;

    public const LOAD_ATTEMPTS = 120;

    public const AOF_ATTEMPTS = 30;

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
        $connection->execute(strtr(self::LABEL, ['{port}' => (string) $port, '{data}' => self::DATA_DIR]), sudo: true, timeout: SSHTransport::PACKAGE_SECONDS)->throw();
        $connection->execute('systemctl daemon-reload && { systemctl reset-failed ' . self::unit($port) . ' 2>/dev/null || true; } && systemctl enable ' . self::unit($port) . ' && systemctl restart ' . self::unit($port), sudo: true)->throw();

        $this->assertAnswers($connection, $port, $password);
    }

    public function changePassword(SSHConnection $connection, int $port, #[\SensitiveParameter] string $current, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role): int
    {
        $used = $role === RedisRole::Mixed ? $this->usedMb($connection, $port, $current) : null;
        $memory = $used !== null && $used > $memoryMb ? RedisMemory::roomFor($used) : $memoryMb;
        $switching = $role === RedisRole::Mixed && !$this->hasAppendOnlyFile($connection, $port);

        $connection->uploadContent($this->config($port, $password, $memory, $role, loading: $switching), self::configPath($port));
        $connection->execute('systemctl restart ' . self::unit($port), sudo: true)->throw();

        $this->assertAnswers($connection, $port, $password);

        if ($switching) {
            $this->apply($connection, $port, $password, $memory, $role);
        }

        return $memory;
    }

    public function apply(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, int $memoryMb, RedisRole $role): void
    {
        $sets = array_map(
            fn(string $key, string $value): string => 'reply="$(redis-cli -p ' . $port . ' CONFIG SET ' . $key . ' "' . $value . '" 2>&1)"; [ "$reply" = OK ] || { echo "$reply"; exit 1; }',
            array_keys($settings = ['maxmemory' => "{$memoryMb}mb", ...$role->settings()]),
            array_values($settings),
        );

        $result = $connection->executeWithInput('sh -c ' . escapeshellarg('REDISCLI_AUTH="$(cat)"; export REDISCLI_AUTH; ' . implode('; ', $sets)), $password, sudo: true);

        if ($result->failed()) {
            $reply = trim($result->output);

            throw preg_match('/^(ERR|WRONGPASS|NOAUTH)\b/m', $reply) === 1 ? new RedisSettingsRefused("Redis refused the settings: {$reply}") : new RuntimeException("Redis on port {$port} didn't take the settings: {$reply}");
        }

        if ($role === RedisRole::Mixed) {
            $this->awaitAppendOnlyFile($connection, $port, $password);
        }

        $connection->uploadContent($this->config($port, $password, $memoryMb, $role), self::configPath($port));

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

        $this->assertAnswers($connection, $port, $password, self::LOAD_ATTEMPTS);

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

    private function hasAppendOnlyFile(SSHConnection $connection, int $port): bool
    {
        $data = self::dataPath($port);

        return $connection->execute('[ -e ' . escapeshellarg("{$data}/appendonlydir") . ' ] || [ -e ' . escapeshellarg("{$data}/appendonly.aof") . ' ]', sudo: true)->successful();
    }

    private function awaitAppendOnlyFile(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password): void
    {
        $info = 'sh -c ' . escapeshellarg("REDISCLI_AUTH=\"\$(cat)\" exec redis-cli -p {$port} INFO persistence");

        for ($attempt = 1; $attempt <= self::AOF_ATTEMPTS; $attempt++) {
            $output = $connection->executeWithInput($info, $password, sudo: true)->output;
            $written = preg_match('/^aof_enabled:1\r?$/m', $output) === 1
                && preg_match('/^aof_rewrite_in_progress:0\r?$/m', $output) === 1
                && preg_match('/^aof_rewrite_scheduled:0\r?$/m', $output) === 1;

            if ($written && preg_match('/^aof_last_bgrewrite_status:err\r?$/m', $output) === 1) {
                throw new RedisSettingsRefused("Redis on port {$port} couldn't write its append-only file. Check the server's disk has room, then save again.");
            }

            if ($written) {
                return;
            }

            Sleep::for(1)->second();
        }

        throw new RuntimeException("Redis on port {$port} is still writing its append-only file.");
    }

    private function assertAnswers(SSHConnection $connection, int $port, #[\SensitiveParameter] string $password, int $attempts = self::ATTEMPTS): void
    {
        $ping = 'sh -c ' . escapeshellarg("REDISCLI_AUTH=\"\$(cat)\" exec redis-cli -p {$port} ping");

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if (trim($connection->executeWithInput($ping, $password, sudo: true)->output) === 'PONG') {
                return;
            }

            Sleep::for(1)->second();
        }

        throw new RuntimeException("Redis on port {$port} didn't answer after it started. Its log is in journalctl -u " . self::user($port) . '.');
    }
}
