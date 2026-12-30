<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

final class Selinux
{
    public const START_UNCONFINED = '/usr/bin/env';

    public const LET_APPS_LOG = "{ semanage fcontext -a -t var_log_t '/var/coresmith/logs(/.*)?' 2>/dev/null || true; } && restorecon -RF /var/coresmith/logs";

    public const CLEAR_TMP_FILE = '/etc/coresmith/selinux/coresmith_tmp.cil';

    public const CLEAR_TMP_RULES = [
        '(allow init_t tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (dir (getattr open read search write remove_name rmdir)))',
    ];

    public static function letSystemdClearTmp(): string
    {
        $file = escapeshellarg(self::CLEAR_TMP_FILE);
        $rules = implode(' ', array_map(escapeshellarg(...), self::CLEAR_TMP_RULES));
        $orphans = 'for d in /tmp/systemd-private-*-coresmith-build-*.service-* /var/tmp/systemd-private-*-coresmith-build-*.service-*; do [ -d "$d" ] || continue; u=${d##*/}; u=${u#systemd-private-*-}; u=${u%-*}; systemctl is-active --quiet "$u" || rm -rf -- "$d"; done';

        return "{ want=\$(printf '%s\\n' {$rules}); [ \"\$(cat {$file} 2>/dev/null)\" = \"\$want\" ] && semodule -l 2>/dev/null | grep -qx coresmith_tmp || { install -d -m 0755 " . escapeshellarg(dirname(self::CLEAR_TMP_FILE)) . " && printf '%s\\n' \"\$want\" > {$file} && { semodule -i {$file} || { rm -f {$file}; false; }; } && {$orphans}; }; }";
    }

    public static function whereOn(string $command): string
    {
        return 'if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then { command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils; } && ' . $command . '; fi';
    }
}
