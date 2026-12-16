<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

final class Selinux
{
    public const LET_WEB_SERVER_PAST = 'semanage permissive -a httpd_t';

    public const LET_REDIS_PAST = 'semanage permissive -a redis_t';

    public const LET_APPS_LOG = "{ semanage fcontext -a -t var_log_t '/var/coresmith/logs(/.*)?' 2>/dev/null || true; } && restorecon -RF /var/coresmith/logs";

    public static function whereOn(string $command): string
    {
        return 'if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then { command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils; } && ' . $command . '; fi';
    }
}
