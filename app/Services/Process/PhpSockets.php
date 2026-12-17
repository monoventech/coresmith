<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Process;

final class PhpSockets
{
    public const FOLDER = '/run/php';

    public const RULE = '/etc/tmpfiles.d/coresmith-php.conf';

    public static function keep(): string
    {
        return "printf 'd " . self::FOLDER . " 0755 root root -\\n' > " . self::RULE . ' && chmod 644 ' . self::RULE . ' && systemd-tmpfiles --create ' . self::RULE;
    }
}
