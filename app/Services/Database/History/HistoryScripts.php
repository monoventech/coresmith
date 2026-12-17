<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

final class HistoryScripts
{
    public const DISK_AGAIN = 85;

    public const PIECE_BYTES = 67_108_864;

    public const MOST_PIECES = 1000;

    public const REBUILD_SECONDS = 2340;

    public const SEND = <<<'BASH'
        send() {
            gzip -1 | split -b "$bytes" --numeric-suffixes=1 -a 5 --filter='
                at=$((10#${FILE#piece.}))
                url=$(sed -n "${at}p" "$work/addresses")
                [ -n "$url" ] || { echo "there were more pieces than addresses" > "$work/problems"; exit 1; }
                cat > "$work/$FILE" && printf "url = \"%s\"\n" "$url" | curl --fail --silent --show-error --retry 3 --connect-timeout 20 --speed-limit 1 --speed-time 120 --config - --upload-file "$work/$FILE" 2> "$work/problems"
                code=$?
                [ $code -ne 0 ] || wc -c < "$work/$FILE" >> "$work/sent"
                rm -f "${work:?}/${FILE:?}"
                exit $code' - piece. 2>> "$work/problems"
        }

        BASH;

    public static function pieceBytes(int $bytes): int
    {
        return max(self::PIECE_BYTES, (int) ceil($bytes / self::MOST_PIECES / 1_048_576) * 1_048_576);
    }
}
