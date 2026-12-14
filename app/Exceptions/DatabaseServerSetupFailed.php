<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

final class DatabaseServerSetupFailed extends RuntimeException
{
    public static function on(string $engine, string $server, SSHCommandFailedException $failure): self
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $failure->output())), fn(string $line): bool => $line !== ''));
        $reason = $lines === [] ? 'Check the server is online, then try again.' : 'The server said: ' . Str::limit($lines[count($lines) - 1], 300);

        return new self("Coresmith couldn't set up {$engine} on {$server}. {$reason}", previous: $failure);
    }
}
