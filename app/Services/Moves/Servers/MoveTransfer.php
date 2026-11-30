<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Models\ApplicationMove;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\File;

final class MoveTransfer
{
    public const ROOT = '/var/tmp/coresmith-moves';

    public static function folder(ApplicationMove $move): string
    {
        return self::ROOT . '/' . $move->getKey();
    }

    public function prepare(SSHConnection $connection, ApplicationMove $move): string
    {
        $folder = self::folder($move);
        $user = escapeshellarg((string) ($connection->server()->ssh_user ?: 'root'));

        $connection->execute('install -d -m 755 ' . self::ROOT . " && install -d -m 700 -o {$user} " . escapeshellarg($folder), sudo: true)->throw();

        return $folder;
    }

    public function own(SSHConnection $connection, string $path): void
    {
        $user = escapeshellarg((string) ($connection->server()->ssh_user ?: 'root'));

        $connection->execute("chown {$user} " . escapeshellarg($path) . ' && chmod 600 ' . escapeshellarg($path), sudo: true)->throw();
    }

    public function send(SSHConnection $from, SSHConnection $to, ApplicationMove $move, string $name): string
    {
        $local = storage_path('app/moves/' . $move->getKey() . '/' . $name);
        $remote = self::folder($move) . '/' . $name;
        File::ensureDirectoryExists(dirname($local), 0700);

        try {
            $from->fetchFile($remote, $local);
            $to->sendFile($local, $remote);
        } finally {
            File::delete($local);
        }

        return $remote;
    }

    public function clean(SSHConnection $connection, ApplicationMove $move): void
    {
        $connection->execute('rm -rf ' . escapeshellarg(self::folder($move)), sudo: true);
    }
}
