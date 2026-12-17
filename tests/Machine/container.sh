#!/usr/bin/env bash
# Copyright 2026 Monoven Ltd. All rights reserved.
# Licensed under the Elastic License v2 (ELv2).
# See LICENSE file in the project root.

set -Eeuo pipefail

IMAGE="${1:-}"
REPOSITORY="${2:-}"
DATABASE="${3:-sqlite}"
THEN="${4:-}"
SOURCE="$(cd "$(dirname "$0")/../.." && pwd)"
NAME="coresmith-machine-$(printf '%s' "$IMAGE" | tr -c 'a-zA-Z0-9' '-')"

if [ -z "$IMAGE" ] || [ -z "$REPOSITORY" ]; then
    printf 'Usage: bash tests/Machine/container.sh <image> <bare repository> [sqlite|pgsql|mysql] [updates]\n\nInstall Coresmith in a container of that image that runs systemd, as a fresh machine would. With updates, then update it, roll it back and remove it.\n'
    exit 1
fi

trap 'docker rm --force "$NAME" >/dev/null 2>&1 || true' EXIT

build() {
    docker build --quiet --tag "$NAME" - <<DOCKERFILE
FROM $IMAGE
RUN if command -v apt-get; then \
        apt-get update && apt-get install -y systemd systemd-sysv dbus sudo iproute2 procps curl ca-certificates; \
        if grep -q '^ID=ubuntu' /etc/os-release; then apt-get install -y ufw; fi; \
    else \
        dnf install -y --allowerasing systemd sudo iproute procps-ng hostname findutils curl; \
        systemctl mask systemd-networkd-wait-online.service; \
    fi
STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
DOCKERFILE
}

build || { sleep 20 && build; } || { sleep 20 && build; }

docker rm --force "$NAME" >/dev/null 2>&1 || true
docker run --detach --name "$NAME" --privileged --cgroupns=private --tmpfs /run --tmpfs /tmp:exec \
    --volume "$REPOSITORY:/srv/coresmith-under-test.git" --volume "$SOURCE:/srv/coresmith:ro" "$NAME" >/dev/null

wait_until_it_boots() {
    for _ in $(seq 1 30); do
        case "$(docker exec "$NAME" systemctl is-system-running 2>/dev/null || true)" in
        running | degraded) break ;;
        esac

        sleep 2
    done
}

wait_until_it_boots
docker exec "$NAME" bash /srv/coresmith/tests/Machine/install.sh /srv/coresmith-under-test.git "$DATABASE"

docker restart "$NAME" >/dev/null
wait_until_it_boots
docker exec "$NAME" bash /srv/coresmith/tests/Machine/install.sh --restarted

if [ "$THEN" = "updates" ]; then
    docker exec "$NAME" apt-get install -y -qq gnupg jq python3 sqlite3 >/dev/null
    docker exec "$NAME" bash /srv/coresmith/tests/Machine/updates.sh /srv/coresmith-under-test.git
fi
