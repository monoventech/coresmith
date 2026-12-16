<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\SSH;

use App\Services\SSH\Contracts\SSHTransport;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

final class Downloads
{
    public const RETRIES = 2;

    private const ERRORS = [
        'curl: (', 'Curl error (', 'Could not resolve host', 'Failed to download', 'Failed to connect to', 'Connection timed out', 'Connection reset', 'ECONNRESET', 'ETIMEDOUT', 'ENOTFOUND',
        'EAI_AGAIN', 'unable to download', 'SSL_ERROR_SYSCALL', 'Temporary failure resolving', 'Mirror sync in progress', 'Could not connect to', 'Unable to connect to', 'All mirrors were tried', 'Binary for node-build not found',
    ];

    public static function run(SSHConnection $connection, string $command, int $timeout = SSHTransport::COMMAND_SECONDS): void
    {
        for ($attempt = 0; ; $attempt++) {
            $result = $connection->execute($command, sudo: true, timeout: $timeout);

            if ($result->successful()) {
                return;
            }

            if ($attempt >= self::RETRIES || !self::failed($result->output)) {
                $result->throw();
            }

            Sleep::for(10)->seconds();
        }
    }

    public static function failed(string $output): bool
    {
        return Str::contains($output, self::ERRORS);
    }
}
