<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class PostgresRepository
{
    public const FUNCTIONS = <<<'BASH'
        repository() {
            local key=/usr/share/postgresql-common/pgdg/apt.postgresql.org.gpg
            [ -f "$key" ] || key=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc
            if [ ! -f "$key" ]; then
                key=/usr/share/keyrings/coresmith-postgresql.asc
                curl -fsSL --retry 3 --max-time 60 https://www.postgresql.org/media/keys/ACCC4CF8.asc -o "$key" || { say "install Coresmith couldn't download the key of PostgreSQL's own package repository."; exit 3; }
                chmod 644 "$key"
            fi
            . /etc/os-release
            printf 'Types: deb\nURIs: https://apt.postgresql.org/pub/repos/apt\nSuites: %s-pgdg\nComponents: main\nSigned-By: %s\n' "$VERSION_CODENAME" "$key" > /etc/apt/sources.list.d/coresmith-postgresql.sources
            printf 'Package: *\nPin: release o=apt.postgresql.org\nPin-Priority: 100\n\nPackage: pgbouncer libpq5 libpq-dev libpq-oauth postgresql-common postgresql-common-dev postgresql-client-common\nPin: release o=apt.postgresql.org\nPin-Priority: 500\n' > /etc/apt/preferences.d/coresmith-postgresql
            printf 'Unattended-Upgrade::Origins-Pattern { "origin=apt.postgresql.org"; };\n' > /etc/apt/apt.conf.d/52coresmith-postgresql
        }
        packages() {
            local log code=0
            log=$(mktemp)
            { apt-get -o DPkg::Lock::Timeout=300 update && apt-get -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confold install -y --no-install-recommends "$@"; } > "$log" 2>&1 || { code=3; tail -n 25 "$log"; say "install $(grep -m 1 '^E:' "$log" || grep -m 1 '^Err:' "$log")"; }
            rm -f "$log"
            return $code
        }

        BASH;
}
