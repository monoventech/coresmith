#!/usr/bin/env bash
# Copyright 2026 Monoven Ltd. All rights reserved.
# Licensed under the Elastic License v2 (ELv2).
# See LICENSE file in the project root.

set -Eeuo pipefail

REPOSITORY="${1:-}"
DATABASE="${2:-sqlite}"
BRANCH="installer-under-test"
APP="/opt/coresmith/app"
SHARED="/opt/coresmith/shared"
DATA="/var/lib/coresmith"
SCENARIO="setting up"
HOST=""

usage() {
    cat <<USAGE
Install Coresmith on this machine from a local repository, check it works, then install it again over itself.

Usage: sudo bash tests/Machine/install.sh <bare repository> [sqlite|pgsql|mysql]
       sudo bash tests/Machine/install.sh --restarted

The repository needs a branch called ${BRANCH}. With --restarted, check that Coresmith came back by itself after the machine restarted.
USAGE

    exit 1
}

ok() { printf 'ok %s\n' "$SCENARIO"; }

fail() {
    printf 'not ok %s: %s\n' "$SCENARIO" "$1" >&2
    exit 1
}

on_exit() {
    local status=$?

    if [ "$status" -ne 0 ]; then
        printf 'not ok %s (exit %s)\n' "$SCENARIO" "$status" >&2
        tail -n 60 /var/log/coresmith-install.log 2>/dev/null >&2 || true
        systemctl list-units --failed --no-legend >&2 2>/dev/null || true
        failed_starts >&2
        journalctl --boot --no-pager --lines=400 2>/dev/null | grep -vE ': [A-Za-z_.]+=[^ ]*$' | tail -n 40 | cut -c1-300 >&2 || true
        tail -n 20 /var/log/caddy/access.log 2>/dev/null | cut -c1-600 >&2 || true
        ss -tulnp 2>/dev/null | grep -E ':(80|443|6379|8484) ' >&2 || true
    fi
}

installer() {
    CORESMITH_REPO="$REPOSITORY" bash "$(dirname "$0")/../../scripts/install.sh" --unattended --db "$DATABASE" --branch "$BRANCH" "$@"
}

answers() {
    curl -sk -o /dev/null -w '%{http_code}' --max-time 20 "https://$HOST$1" || true
}

expect_answer() {
    local answer

    answer="$(answers "$1")"
    [ "$answer" = "$2" ] || fail "${1%%\?*} answered $answer, expected $2"
}

expect_mode() {
    [ "$(stat -c '%a' "$1")" = "$2" ] || fail "$1 has mode $(stat -c '%a' "$1"), expected $2"
}

expect_setting() {
    grep -qE "^$1\$" "$SHARED/.env" || fail "no setting matches $1"
}

keys() {
    grep -E '^(APP_KEY|CORESMITH_VAULT_KEY|REVERB_APP_KEY|REVERB_APP_SECRET|REDIS_PASSWORD|DB_PASSWORD)=' "$SHARED/.env" | sort
}

wait_until_it_answers() {
    for _ in $(seq 1 30); do
        if [ "$(answers /up)" = "200" ]; then
            break
        fi

        sleep 2
    done

    expect_answer /up 200
}

it_runs() {
    local service

    SCENARIO="its services run and it answers $1"
    HOST="$(awk -F/ '/^APP_URL=/ { print $3 }' "$SHARED/.env")"

    for service in caddy coresmith-horizon coresmith-reverb coresmith-scheduler.timer coresmith-update.path; do
        systemctl is-active --quiet "$service" || fail "$service isn't running: $(journalctl -u "$service" -n 20 --no-pager)"
    done

    wait_until_it_answers
    systemctl start coresmith-scheduler.service || fail "the scheduler fails: $(journalctl -u coresmith-scheduler -n 20 --no-pager)"
    (cd "$APP" && sudo -u coresmith php artisan coresmith:health) || fail "Coresmith says it isn't healthy"
    ok
}

the_installer_finishes() {
    SCENARIO="the installer finishes"
    installer --verbose
    ok
}

its_secrets_are_private() {
    SCENARIO="its secrets are private"
    expect_mode "$DATA/setup-token" 600
    expect_mode "$SHARED/.env" 600
    [ "$DATABASE" != "sqlite" ] || expect_mode "$DATA/database.sqlite" 600
    [ "$(wc -c <"$DATA/setup-token")" -gt 32 ] || fail "the setup token is too short"
    ok
}

it_runs_from_a_sealed_release() {
    SCENARIO="it runs from a sealed release"

    case "$(readlink "$APP")" in
    /opt/coresmith/releases/*) ;;
    *) fail "$APP points at $(readlink "$APP")" ;;
    esac

    [ -f "$(readlink "$APP")/.coresmith-release.json" ] || fail "the release isn't sealed"
    expect_setting "DB_CONNECTION=$DATABASE"
    expect_setting 'APP_ENV=production'
    expect_setting 'APP_DEBUG=false'
    expect_setting 'CORESMITH_ALLOW_REGISTRATION=false'
    expect_setting 'CORESMITH_UPDATES_ENABLED=true'
    expect_setting "CORESMITH_SETUP_TOKEN_PATH=$DATA/setup-token"
    expect_setting 'CORESMITH_VAULT_KEY=[A-Za-z0-9+/]{43}='
    ok
}

only_its_owner_gets_past_the_door() {
    SCENARIO="only its owner gets past the door"
    expect_answer /install 403
    expect_answer "/install?token=$(cat "$DATA/setup-token")" 200
    expect_answer /dashboard 503
    ok
}

failed_starts() {
    journalctl --boot --no-pager --output=cat 2>/dev/null | grep -E '^Error: (loading|adapting|reading)' | sort | uniq -c | cut -c1-600 || true
}

it_survives_a_crash_of() {
    local service="" name process

    SCENARIO="it survives a crash of $1"

    shift

    for name in "$@"; do
        if systemctl is-active --quiet "$name"; then
            service="$name"
            break
        fi
    done

    [ -n "$service" ] || fail "none of $* is running"
    process="$(systemctl show --property=MainPID --value "$service")"
    kill -KILL "$process"

    sleep 3
    wait_until_it_answers

    for _ in $(seq 1 20); do
        if systemctl is-active --quiet "$service"; then
            break
        fi

        sleep 1
    done

    systemctl is-active --quiet "$service" || fail "$service stayed down"
    [ "$(systemctl show --property=MainPID --value "$service")" != "$process" ] || fail "$service wasn't killed"
    failed_starts
    ok
}

installing_again_keeps_its_keys() {
    local before

    SCENARIO="installing again keeps its keys"
    before="$(keys)"
    installer
    [ "$before" = "$(keys)" ] || fail "the installer replaced keys that existing data depends on"
    ok
}

main() {
    [ -n "$REPOSITORY" ] || usage
    [ "$(id -u)" -eq 0 ] || fail "run this as root: sudo bash tests/Machine/install.sh $REPOSITORY $DATABASE"
    trap on_exit EXIT

    if [ "$REPOSITORY" = "--restarted" ]; then
        it_runs "after the machine restarts"
        exit 0
    fi

    the_installer_finishes
    it_runs "after the first install"
    its_secrets_are_private
    it_runs_from_a_sealed_release
    only_its_owner_gets_past_the_door
    it_survives_a_crash_of "the web server" caddy
    it_survives_a_crash_of "PHP" php8.5-fpm php-fpm
    it_survives_a_crash_of "Redis" redis-server redis valkey redis6
    installing_again_keeps_its_keys
    it_runs "after the second"
}

main "$@"
