<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Server;
use RuntimeException;

final class RuntimeBuildRanOutOfMemory extends RuntimeException implements ExplainsFailure
{
    public static function compiling(Server $server, string $runtime, SSHCommandFailedException $failure): self
    {
        return new self("{$server->name} ran out of memory while compiling {$runtime}, so nothing changed. Free some memory on it, or use a server with more, then try again.", 0, $failure);
    }
}
