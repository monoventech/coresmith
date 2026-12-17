<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class PostgresAtBoot
{
    public const BOOTS = <<<'BASH'
        boots() {
            local file="/etc/postgresql/$1/main/start.conf"
            cp -p "$file" "$file.coresmith" && { grep -E '^[[:space:]]*(#|$)' "$file"; echo "$2"; } > "$file.coresmith" && sync "$file.coresmith" && mv -f "$file.coresmith" "$file" && systemctl daemon-reload
        }

        BASH;

    public const REPAIR = self::BOOTS . <<<'BASH'
        cd /
        units=
        for file in /etc/postgresql/*/main/start.conf; do
            [ -f "$file" ] && [ "$(grep -cE '^[[:space:]]*auto[[:space:]]*$' "$file")" -gt 1 ] || continue
            version=$(basename "${file%/main/start.conf}")
            boots "$version" auto && units="$units postgresql@$version-main"
        done
        for unit in $units; do
            [ -n "$(systemctl show -p ActiveEnterTimestamp --value "$unit")" ] || systemctl start "$unit"
        done
        exit 0
        BASH;
}
