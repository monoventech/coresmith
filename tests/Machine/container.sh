#!/usr/bin/env bash
# Copyright 2026 Monoven Ltd. All rights reserved.
# Licensed under the Elastic License v2 (ELv2).
# See LICENSE file in the project root.

set -Eeuo pipefail

IMAGE="${1:-}"
REPOSITORY="${2:-}"
DATABASE="${3:-sqlite}"
SOURCE="$(cd "$(dirname "$0")/../.." && pwd)"
NAME="coresmith-machine-$(printf '%s' "$IMAGE" | tr -c 'a-zA-Z0-9' '-')"

if [ -z "$IMAGE" ] || [ -z "$REPOSITORY" ]; then
    printf 'Usage: bash tests/Machine/container.sh <image> <bare repository> [sqlite|pgsql|mysql]\n\nInstall Coresmith in a container of that image that runs systemd, as a fresh machine would.\n'
    exit 1
fi

trap 'docker rm --force "$NAME" >/dev/null 2>&1 || true' EXIT

build() {
    docker build --quiet --tag "$NAME" - <<DOCKERFILE
FROM $IMAGE
RUN if command -v apt-get; then \
        apt-get update && apt-get install -y systemd systemd-sysv dbus sudo iproute2 procps curl ca-certificates; \
    else \
        dnf install -y --allowerasing systemd sudo iproute procps-ng hostname findutils curl; \
    fi
STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
DOCKERFILE
}

build || { sleep 20 && build; } || { sleep 20 && build; }

docker rm --force "$NAME" >/dev/null 2>&1 || true
docker run --detach --name "$NAME" --privileged --cgroupns=private --tmpfs /run --tmpfs /tmp:exec \
    --volume "$REPOSITORY:/srv/coresmith-under-test.git:ro" --volume "$SOURCE:/srv/coresmith:ro" "$NAME" >/dev/null

for _ in $(seq 1 30); do
    case "$(docker exec "$NAME" systemctl is-system-running 2>/dev/null || true)" in
    running | degraded) break ;;
    esac

    sleep 2
done

docker exec "$NAME" bash /srv/coresmith/tests/Machine/install.sh /srv/coresmith-under-test.git "$DATABASE"
