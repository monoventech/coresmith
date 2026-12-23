#!/usr/bin/env bash
# Copyright 2026 Monoven Ltd. All rights reserved.
# Licensed under the Elastic License v2 (ELv2).
# See LICENSE file in the project root.

set -uo pipefail

cd "$(dirname "$0")/../.." || exit 1

SYSTEMS=(
    "ubuntu 22.04 ubuntu:22.04"
    "ubuntu 24.04 ubuntu:24.04"
    "ubuntu 26.04 ubuntu:26.04"
    "debian 12 debian:12"
    "debian 13 debian:13"
    "rocky 9 rockylinux/rockylinux:9"
    "rocky 10 rockylinux/rockylinux:10"
    "almalinux 9 almalinux:9"
    "almalinux 10 almalinux:10"
    "fedora 44 fedora:44"
    "amzn 2023 amazonlinux:2023"
)

read -r -d '' LOOK <<'LOOK_END' || true
IFS= read -r repositories
missing=""
if command -v apt-get >/dev/null 2>&1; then
    apt-get update -qq >/dev/null 2>&1 </dev/null || { echo "the package lists did not load"; exit 1; }
    while IFS= read -r name; do apt-get install -s --no-install-recommends "$name" >/dev/null 2>&1 </dev/null || missing="$missing $name"; done
else
    bash -c "$repositories" >/dev/null 2>&1 </dev/null || { echo "this failed: $repositories"; exit 1; }
    while IFS= read -r name; do [ -n "$(dnf -q repoquery --whatprovides "$name" 2>/dev/null </dev/null)" ] || missing="$missing $name"; done
fi
if [ -n "$missing" ]; then echo "not there:$missing"; exit 1; fi
LOOK_END

failed=0

for system in "${SYSTEMS[@]}"; do
    read -r os version image <<<"$system"

    docker pull --quiet "$image" >/dev/null || { echo "FAILED  $os $version: $image did not download"; failed=1; continue; }

    if result="$(php tests/Packages/names.php "$os" "$version" | docker run --rm -i "$image" bash -c "$LOOK" 2>&1)"; then
        echo "ok      $os $version"
    else
        echo "FAILED  $os $version: $result"
        failed=1
    fi
done

exit "$failed"
