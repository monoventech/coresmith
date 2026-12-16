<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Models\Server;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Arr;

final class SshPort
{
    public const META = 'ssh_listens_on';

    public const COMMAND = 'printf %s "$SSH_CONNECTION"';

    public static function read(SSHConnection $connection): int
    {
        $server = $connection->server();
        $port = self::parse($connection->execute(self::COMMAND)->output) ?? self::configured($connection, (int) $server->ssh_port);
        $fresh = $server->fresh() ?? $server;

        if (self::of($fresh) !== $port) {
            $meta = Arr::except((array) $fresh->meta, self::META);
            $fresh->forceFill(['meta' => $port === (int) $fresh->ssh_port ? $meta : [...$meta, self::META => $port]])->save();
            $server->setRawAttributes([...$server->getAttributes(), 'meta' => $fresh->getAttributes()['meta']])->syncOriginalAttribute('meta');
        }

        return $port;
    }

    private static function configured(SSHConnection $connection, int $dialled): int
    {
        preg_match_all('/^port (\d+)$/mi', $connection->execute('sshd -T', sudo: true)->output, $lines);
        $ports = array_map(intval(...), $lines[1]);

        return $ports === [] || in_array($dialled, $ports, true) ? $dialled : $ports[0];
    }

    public static function parse(string $connection): ?int
    {
        $fields = preg_split('/\s+/', trim($connection)) ?: [];
        $port = $fields[3] ?? '';

        return count($fields) === 4 && filter_var($fields[2], FILTER_VALIDATE_IP) !== false && ctype_digit($port) && (int) $port >= 1 && (int) $port <= 65535 ? (int) $port : null;
    }

    public static function of(Server $server): int
    {
        $port = ((array) $server->meta)[self::META] ?? null;

        return is_int($port) ? $port : (int) $server->ssh_port;
    }
}
