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

    public const CLEAR_TMP_LOCK = '/run/lock/coresmith-selinux.lock';

    public const CLEAR_TMP_SECONDS = 300;

    public const CLEAR_TMP_RULES = [
        '(allow init_t tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t tmp_t (sock_file (getattr unlink)))',
        '(allow init_t tmp_t (fifo_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (sock_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (fifo_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (dir (getattr open read search write remove_name rmdir)))',
    ];

    private const CLEAR_TMP_SCRIPT = <<<'SH'
        command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ] && command -v semodule >/dev/null 2>&1 || exit 0
        want=$(printf '%s\n' {rules})
        ready() { [ "$(cat {file} 2>/dev/null)" = "$want" ] && semodule -l 2>/dev/null | grep -qx coresmith_tmp; }
        ready && exit 0
        exec 9>{lock} || exit 1
        flock -n 9 || exit 0
        ready && exit 0
        install -d -m 0755 {folder} && work=$(mktemp -d {folder}/.install.XXXXXX) || exit 1
        trap 'rm -rf -- "$work"' EXIT
        printf '%s\n' "$want" > "$work/coresmith_tmp.cil" && semodule -i "$work/coresmith_tmp.cil" || exit 1
        for d in /tmp/systemd-private-*-coresmith-*.service-* /var/tmp/systemd-private-*-coresmith-*.service-*; do
            [ -d "$d" ] && [ ! -L "$d" ] || continue
            u=${d##*/}
            u=${u#systemd-private-*-}
            u=${u%-*}
            case $u in coresmith-*) ;; *) continue ;; esac
            case $(systemctl is-active "$u" 2>/dev/null) in inactive | failed) rm -rf -- "$d" ;; esac
        done
        mv -f "$work/coresmith_tmp.cil" {file}
        SH;

    public static function letSystemdClearTmp(): string
    {
        return 'bash -c ' . escapeshellarg(strtr(self::CLEAR_TMP_SCRIPT, [
            '{rules}' => implode(' ', array_map(escapeshellarg(...), self::CLEAR_TMP_RULES)),
            '{file}' => escapeshellarg(self::CLEAR_TMP_FILE),
            '{folder}' => escapeshellarg(dirname(self::CLEAR_TMP_FILE)),
            '{lock}' => escapeshellarg(self::CLEAR_TMP_LOCK),
        ]));
    }

    public static function whereOn(string $command): string
    {
        return 'if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then { command -v semanage >/dev/null 2>&1 || dnf install -y policycoreutils-python-utils; } && ' . $command . '; fi';
    }
}
