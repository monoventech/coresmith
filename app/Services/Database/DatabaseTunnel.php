<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Server\SecurityHardening;

final class DatabaseTunnel
{
    public const OWN_MACHINE_USER = 'you';

    public function __construct(private readonly SecurityHardening $hardening) {}

    /**
     * @return array{user: string, host: string, port: int, local_port: int, own_machine: bool, signs_in: bool, allowed: bool}|null
     */
    public function for(User $user, ManagedDatabase $database): ?array
    {
        $server = $database->server;

        if (!$server instanceof Server || $database->status !== ManagedDatabase::READY) {
            return null;
        }

        $own = (bool) $server->runs_coresmith;

        return [
            'user' => $own ? self::OWN_MACHINE_USER : (string) $server->ssh_user,
            'host' => $own ? (string) $server->name : (string) $server->ip_address,
            'port' => $own ? 22 : (int) $server->ssh_port,
            'local_port' => self::localPort((int) $database->port),
            'own_machine' => $own,
            'signs_in' => $own || $this->hardening->signsIn($user, $server),
            'allowed' => $server->sshForwards(),
        ];
    }

    public static function localPort(int $port): int
    {
        return $port + 10000 <= 65535 ? $port + 10000 : $port - 10000;
    }
}
