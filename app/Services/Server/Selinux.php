<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

final class Selinux
{
    public static function whereOn(string $command): string
    {
        return 'if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then { command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils; } && ' . $command . '; fi';
    }
}
