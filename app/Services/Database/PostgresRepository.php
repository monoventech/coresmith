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

    public const RED_HAT = <<<'BASH'
        apart() {
            local majors file unit
            majors=$(ls /etc/yum.repos.d/coresmith-postgresql-*.repo 2> /dev/null | sed -E 's/.*-([0-9]+)\.repo$/postgresql\1*/' | paste -sd, -)
            for file in $(grep -lE '^\[(amazonlinux|appstream)\]' /etc/yum.repos.d/*.repo); do
                sed -i -E '/^excludepkgs=postgresql[0-9]+\*(,postgresql[0-9]+\*)*$/d' "$file"
                [ -z "$majors" ] || sed -i -E "/^\[(amazonlinux|appstream)\]/a excludepkgs=$majors" "$file"
            done
            for unit in dnf-automatic dnf-automatic-install; do
                rm -f "/etc/systemd/system/$unit.service.d/coresmith-postgresql.conf"
                [ -n "$majors" ] || continue
                mkdir -p "/etc/systemd/system/$unit.service.d"
                printf '[Service]\nExecStartPost=-/usr/bin/dnf -y upgrade %s\n' "$(sed -E 's/postgresql([0-9]+)\*,?/postgresql\1* pgvector_\1* /g' <<< "$majors")" > "/etc/systemd/system/$unit.service.d/coresmith-postgresql.conf"
            done
            systemctl daemon-reload 2> /dev/null || true
        }
        repository() {
            local arch key=PGDG-RPM-GPG-KEY system
            . /etc/os-release
            arch=$(uname -m); [ "$arch" != aarch64 ] || key=$key-AARCH64
            case "$ID" in amzn) system=amzn/amzn-$VERSION_ID; key=$key-AMAZONLINUX ;; *) system=redhat/rhel-${VERSION_ID%%.*}; key=$key-RHEL ;; esac
            printf '[coresmith-postgresql-%s]\nname=PostgreSQL %s from its own repository\nbaseurl=https://download.postgresql.org/pub/repos/yum/%s/%s-%s\nenabled=1\npriority=1\nskip_if_unavailable=1\nmodule_hotfixes=1\ngpgcheck=1\ngpgkey=https://download.postgresql.org/pub/repos/yum/keys/%s\nincludepkgs=postgresql%s*, pgvector_%s*\n' "$1" "$1" "$1" "$system" "$arch" "$key" "$1" "$1" > "/etc/yum.repos.d/coresmith-postgresql-$1.repo"
            from=coresmith-postgresql-$1
            apart
        }
        packages() {
            local log code=0
            log=$(mktemp)
            dnf install -y --setopt=install_weak_deps=False --setopt="$from.skip_if_unavailable=0" "$@" > "$log" 2>&1 || { code=3; tail -n 25 "$log"; say "install $(grep -m 1 '^Error' "$log")"; }
            rm -f "${log:?}"
            printf '/usr/lib64\n' > /etc/ld.so.conf.d/00-coresmith-libpq.conf
            ldconfig
            return $code
        }

        BASH;
}
