<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Services\SSH\SSHConnection;
use Closure;

final class BuildMemory
{
    public const NEEDED_MB = 2560;

    public const SWAP_MB = 2048;

    public const DISK_LEFT_MB = 2048;

    public const FILE = '/var/coresmith/.build-swap';

    public const SECONDS = 300;

    private const ADDED = 'coresmith-build-swap';

    private const ADD = <<<'BASH'
    file={file}
    if [ -e "$file" ] && ! grep -q "^$file " /proc/swaps; then rm -f "$file"; fi
    if [ -n "$(find "$file" -mmin +60 2>/dev/null)" ]; then swapoff "$file" && rm -f "$file"; fi
    if [ -e "$file" ]; then exit 0; fi
    have=$(awk '/^(MemAvailable|SwapFree):/ { kb += $2 } END { printf "%d", kb / 1024 }' /proc/meminfo)
    room=$(df -Pm "$(dirname "$file")" | awk 'NR == 2 { print $4 }')
    if [ "$have" -ge {needed} ] || [ "$room" -lt {room} ]; then exit 0; fi
    umask 077
    { fallocate -l {swap}M "$file" && mkswap "$file" && swapon "$file"; } >/dev/null 2>&1 \
      || { rm -f "$file"; dd if=/dev/zero of="$file" bs=1M count={swap} && mkswap "$file" && swapon "$file"; } >/dev/null 2>&1 \
      || { rm -f "$file"; exit 0; }
    echo "{added} $have"
    BASH;

    private const EXHAUSTED = '/Killed signal terminated program|compiler error: Killed|Killed \(program|virtual memory exhausted|cannot allocate memory|out of memory allocating/i';

    /**
     * @param  (callable(string): void)|null  $note
     */
    public function during(SSHConnection $connection, Closure $build, ?callable $note = null): void
    {
        $free = $this->add($connection);

        if ($free !== null && $note !== null) {
            $note('memory: this server has ' . round($free / 1024, 1) . ' GB free, so Coresmith adds ' . intdiv(self::SWAP_MB, 1024) . ' GB of swap until this is compiled');
        }

        try {
            $build();
        } finally {
            if ($free !== null) {
                rescue(fn() => $connection->execute('swapoff ' . self::FILE . ' && rm -f ' . self::FILE, sudo: true, timeout: self::SECONDS));
            }
        }
    }

    public static function ranOut(string $output): bool
    {
        return preg_match(self::EXHAUSTED, $output) === 1;
    }

    private function add(SSHConnection $connection): ?int
    {
        $script = strtr(self::ADD, [
            '{file}' => self::FILE,
            '{needed}' => (string) self::NEEDED_MB,
            '{swap}' => (string) self::SWAP_MB,
            '{room}' => (string) (self::SWAP_MB + self::DISK_LEFT_MB),
            '{added}' => self::ADDED,
        ]);

        $result = $connection->execute($script, sudo: true, timeout: self::SECONDS);

        return $result->successful() && preg_match('/^' . self::ADDED . ' (\d+)$/m', $result->output, $match) === 1 ? (int) $match[1] : null;
    }
}
