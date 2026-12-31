#!/usr/bin/env bash
#
# Coresmith Installer
# https://coresmith.io
#
# Copyright 2026 Monoven Ltd. All rights reserved.
# Licensed under the Elastic License v2 (ELv2).
#
# Usage:
#   curl -fsSL https://get.coresmith.io/install | sudo bash
#   sudo ./install.sh [OPTIONS]
#
# Options:
#   --domain <domain>          Domain for Coresmith (default: server IP)
#   --email <email>            Email for Let's Encrypt certificates
#   --db <sqlite|pgsql|mysql>  Database driver (default: sqlite)
#   --db-host <host>           Database host (pgsql/mysql)
#   --db-port <port>           Database port (pgsql/mysql)
#   --db-name <name>           Database name (pgsql/mysql)
#   --db-user <user>           Database user (pgsql/mysql)
#   --db-password <pass>       Database password (pgsql/mysql)
#   --version <x.y.z>          Install this release (default: v$CORESMITH_VERSION, the release this installer belongs to)
#   --branch <branch>          Install a branch instead of a release (development and CI)
#   --unattended               Never prompt; use defaults
#   --verbose                  Show command output
#   --help                     Show this message

set -Eeuo pipefail

export PATH="$PATH:/usr/local/bin"

LAST_STEP=""

readonly CORESMITH_VERSION="0.8.92"
readonly CORESMITH_REPO="${CORESMITH_REPO:-https://github.com/monoventech/coresmith.git}"
readonly CORESMITH_ROOT="/opt/coresmith"
readonly RELEASES_DIR="$CORESMITH_ROOT/releases"
readonly SHARED_DIR="$CORESMITH_ROOT/shared"
readonly INSTALL_DIR="$CORESMITH_ROOT/app"
readonly DATA_DIR="/var/lib/coresmith"
readonly UPDATES_DIR="$DATA_DIR/updates"
readonly ADDRESS_DIR="$DATA_DIR/address"
readonly CADDY_SITE_DIR="/etc/caddy/coresmith"
readonly CADDY_SITE="$CADDY_SITE_DIR/panel.caddy"
readonly LEGACY_CADDY_SITE="/etc/caddy/panel.caddy"
readonly CADDY_ADMIN_DIR="/run/caddy-admin"
readonly CADDY_ADMIN_SOCKET="$CADDY_ADMIN_DIR/admin.sock"
readonly CADDY_ADMIN_TMPFILES="/etc/tmpfiles.d/coresmith-caddy.conf"
readonly PHP_TMPFILES="/etc/tmpfiles.d/coresmith-php.conf"
readonly CADDY_DROP_IN="/etc/systemd/system/caddy.service.d/coresmith.conf"
readonly THIS_MACHINE_HELPER="/usr/local/libexec/coresmith/this-machine"
readonly THIS_MACHINE_DIR="/var/lib/coresmith-this-machine"
readonly UNINSTALL_HELPER="/usr/local/libexec/coresmith/uninstall"
readonly UNINSTALL_DIR="/var/lib/coresmith-uninstall"
readonly UNINSTALL_ANSWERS="/run/coresmith-uninstall"
readonly NEEDRESTART_CONF="/etc/needrestart/conf.d/coresmith.conf"
readonly CADDY_PERSIST="/usr/local/libexec/coresmith/persist-caddy-config"
readonly APPS_SLICE="/etc/systemd/system/coresmith-apps.slice"
readonly SYSTEM_UNITS="/usr/lib/systemd/system"
readonly LOCAL_UNITS="/etc/systemd/system"
readonly UNCONFINED_DROP_IN="coresmith-selinux.conf"
readonly RESTART_DROP_IN="coresmith-restart.conf"
readonly REDIS_CONFIGS="/etc/redis/redis.conf /etc/redis.conf /etc/valkey/valkey.conf /etc/redis6/redis6.conf"
readonly SETUP_TOKEN_FILE="/var/lib/coresmith/setup-token"
readonly LOG_FILE="/var/log/coresmith-install.log"
readonly HORIZON_LOG="/var/log/coresmith-horizon.log"
readonly REVERB_LOG="/var/log/coresmith-reverb.log"
readonly FPM_ERROR_LOG="/var/log/coresmith-fpm-error.log"
readonly PHP_VERSION="8.5"
readonly APT_SOURCES="/etc/apt/sources.list.d"
readonly APT_TRUSTED="/etc/apt/trusted.gpg.d"

if [ -t 1 ]; then
    readonly RED=$'\033[0;31m' GREEN=$'\033[0;32m' YELLOW=$'\033[1;33m'
    readonly BLUE=$'\033[0;34m' CYAN=$'\033[0;36m' NC=$'\033[0m' BOLD=$'\033[1m'
else
    readonly RED='' GREEN='' YELLOW='' BLUE='' CYAN='' NC='' BOLD=''
fi

CORESMITH_BRANCH=""
INSTALL_VERSION=""
RELEASE_DIR=""
RELEASE_VERSION=""
PREVIOUS_RELEASE=""
DOMAIN=""
ACME_EMAIL=""
DB_DRIVER="sqlite"
DB_HOST="127.0.0.1"
DB_PORT=""
DB_NAME="coresmith"
DB_USER="coresmith"
DB_PASSWORD=""
DB_EXPLICITLY_SET=false
UNATTENDED=false
VERBOSE=false

PKG_MANAGER=""
SERVER_IP=""
PUBLIC_IP=""
ON_CLOUD=false
UNCONFINED=""
SSH_PORT="22"
PANEL_HOST=""
PANEL_URL=""
TARGET_DOMAIN=""
ADDRESS_LINES=""
OS_ID=""
OS_NAME=""
OS_VERSION=""

log() { printf '%s[coresmith]%s %s\n' "$CYAN" "$NC" "$1"; }
success() { printf '%s[✓]%s %s\n' "$GREEN" "$NC" "$1"; }
warn() { printf '%s[!]%s %s\n' "$YELLOW" "$NC" "$1"; }
error() { printf '%s[✗]%s %s\n' "$RED" "$NC" "$1" >&2; }
fatal() {
    error "$1"
    exit 1
}

run() {
    LAST_STEP="$*"

    if $VERBOSE; then
        "$@"
    else
        "$@" >>"$LOG_FILE" 2>&1
    fi

    local status=$?
    [ "$status" -eq 0 ] && LAST_STEP=""
    return "$status"
}

as_coresmith() {
    sudo -u coresmith env "PATH=$PATH" "$@"
}

on_failure() {
    local status=$? step="${LAST_STEP:-$BASH_COMMAND}"
    error "The installer stopped (exit ${status}) at: ${step}"
    error "Details are in ${LOG_FILE}. Fix the cause, then run the installer again. It's safe to run more than once."
}

usage() {
    sed -n '3,26p' "$0" | sed 's/^# \{0,1\}//' | sed "s/\\\$CORESMITH_VERSION/${CORESMITH_VERSION}/"
    exit 0
}

# ── Arguments ────────────────────────────────────────────────────────────────

parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
        --domain)
            DOMAIN="${2:-}"
            shift 2
            ;;
        --email)
            ACME_EMAIL="${2:-}"
            shift 2
            ;;
        --db)
            DB_DRIVER="${2:-}"
            DB_EXPLICITLY_SET=true
            shift 2
            ;;
        --db-host)
            DB_HOST="${2:-}"
            shift 2
            ;;
        --db-port)
            DB_PORT="${2:-}"
            shift 2
            ;;
        --db-name)
            DB_NAME="${2:-}"
            shift 2
            ;;
        --db-user)
            DB_USER="${2:-}"
            shift 2
            ;;
        --db-password)
            DB_PASSWORD="${2:-}"
            shift 2
            ;;
        --version)
            INSTALL_VERSION="${2:-}"
            shift 2
            ;;
        --branch)
            CORESMITH_BRANCH="${2:-}"
            shift 2
            ;;
        --unattended)
            UNATTENDED=true
            shift
            ;;
        --verbose)
            VERBOSE=true
            shift
            ;;
        --help | -h) usage ;;
        *)
            fatal "Unknown option: $1. Run with --help to see the supported options."
            ;;
        esac
    done

    if [ -n "$INSTALL_VERSION" ] && [ -n "$CORESMITH_BRANCH" ]; then
        fatal "Pass --version or --branch, not both."
    fi

    if [ -n "$INSTALL_VERSION" ] && ! [[ "$INSTALL_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]; then
        fatal "\"$INSTALL_VERSION\" isn't a version like 1.2.3. Pass --version with a release number in that form."
    fi

    case "$DB_DRIVER" in
    sqlite | pgsql | mysql) ;;
    *) fatal "$DB_DRIVER isn't a database Coresmith runs on. Pass --db sqlite, pgsql or mysql." ;;
    esac

    if [ -n "$DOMAIN" ] && ! [[ "$DOMAIN" =~ ^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$ ]]; then
        fatal "\"$DOMAIN\" isn't a domain name. Pass one like coresmith.example.com."
    fi

    if [ -z "$DB_PORT" ]; then
        case "$DB_DRIVER" in
        pgsql) DB_PORT=5432 ;;
        mysql) DB_PORT=3306 ;;
        esac
    fi
}

# ── Pre-flight ───────────────────────────────────────────────────────────────

choose_package_manager() {
    case "$OS_ID" in
    ubuntu | debian) PKG_MANAGER="apt" ;;
    rocky | almalinux | fedora | amzn) PKG_MANAGER="dnf" ;;
    *) fatal "Coresmith doesn't install on $OS_NAME. It installs on Ubuntu, Debian, Rocky Linux, AlmaLinux, Fedora and Amazon Linux." ;;
    esac

    case "$OS_ID-${OS_VERSION}" in
    ubuntu-22.04 | ubuntu-24.04 | ubuntu-26.04 | debian-12 | debian-13 | fedora-44 | amzn-2023) ;;
    rocky-9.* | rocky-10.* | almalinux-9.* | almalinux-10.*) ;;
    amzn-2) fatal "Coresmith doesn't install on Amazon Linux 2. Use Amazon Linux 2023." ;;
    *) warn "Coresmith hasn't been tested on $OS_NAME $OS_VERSION. Installing anyway." ;;
    esac
}

look_for_selinux() {
    if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != "Disabled" ]; then
        UNCONFINED="/usr/bin/env "
        success "SELinux is on, and stays on"
    fi
}

busy_web_port() {
    ss -Htulnp '( sport = :80 or sport = :443 )' 2>/dev/null | awk '
        {
            port = $5
            sub(/.*:/, "", port)
            name = match($0, /users:\(\("[^"]+"/) ? substr($0, RSTART + 9, RLENGTH - 10) : "-"
        }
        ($1 == "tcp" || port == 443) && name != "caddy" { print $1, port, name; exit }'
}

refuse_busy_ports() {
    local proto port name free

    command -v ss >/dev/null 2>&1 || return 0
    read -r proto port name < <(busy_web_port) || return 0
    free="Stop it or move it to another port, then run the installer again."

    case "$name" in
    nginx | apache2 | httpd | lighttpd | haproxy) free="If this machine can do without ${name}, stop it with: systemctl disable --now ${name}. Anything it serves goes offline. Then run the installer again." ;;
    docker-proxy) name="a Docker container" free="Stop that container or publish it on another port, then run the installer again." ;;
    tailscaled) name="Tailscale Serve" free="Turn it off with: tailscale serve reset. Then run the installer again." ;;
    -) name="" free="A VPN such as WireGuard may be listening there. Move it to another port, then run the installer again." ;;
    esac

    if [ "$proto" = "udp" ]; then
        fatal "UDP port ${port} is in use${name:+ by $name}, and Coresmith needs it for HTTP/3. ${free}"
    fi

    fatal "Port ${port} is in use${name:+ by $name}, and Coresmith needs ports 80 and 443. ${free}"
}

preflight() {
    log "Running pre-flight checks..."

    [ "$(id -u)" -eq 0 ] || fatal "Run the installer as root: sudo bash install.sh"
    [ "$(uname)" = "Linux" ] || fatal "Coresmith runs on Linux, and this machine runs $(uname)."
    command -v systemctl >/dev/null 2>&1 || fatal "Coresmith needs systemd, and this machine doesn't have it."
    [ -f /etc/os-release ] || fatal "/etc/os-release is missing, so the installer can't tell which Linux this is."

    # shellcheck disable=SC1091
    . /etc/os-release
    OS_ID="${ID:-unknown}"
    OS_NAME="${NAME:-$OS_ID}"
    OS_VERSION="${VERSION_ID:-unknown}"

    choose_package_manager
    success "$OS_NAME $OS_VERSION (package manager: $PKG_MANAGER)"
    look_for_selinux
    refuse_busy_ports

    SERVER_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{ for (i = 1; i <= NF; i++) if ($i == "src") { print $(i + 1); exit } }')"
    [ -n "$SERVER_IP" ] || SERVER_IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
    [ -n "$SERVER_IP" ] || fatal "The installer couldn't find this server's IP address. Check it has a network connection, then run the installer again."
    success "Server IP: $SERVER_IP"

    PUBLIC_IP="$(curl -fsS -4 --max-time 5 https://ifconfig.me 2>/dev/null || curl -fsS -4 --max-time 5 https://api.ipify.org 2>/dev/null || true)"
    [[ "$PUBLIC_IP" =~ ^[0-9]+(\.[0-9]+){3}$ ]] || PUBLIC_IP=""

    if [ -n "$PUBLIC_IP" ] && [ "$PUBLIC_IP" != "$SERVER_IP" ]; then
        log "This server reaches the internet as ${PUBLIC_IP}, through NAT."

        if on_cloud; then
            ON_CLOUD=true
        fi
    fi

    if command -v ss >/dev/null 2>&1; then
        local detected
        detected="$(ss -tlnp 2>/dev/null | awk '/sshd/ {print $4}' | sed 's/.*://' | head -1)"
        [ -n "$detected" ] && SSH_PORT="$detected"
    fi
    success "SSH port: $SSH_PORT"

    local ram_mb
    ram_mb="$(free -m | awk '/^Mem:/ {print $2}')"
    if [ "${ram_mb:-0}" -lt 900 ]; then
        warn "This server has ${ram_mb} MB of RAM. Coresmith runs on it, but slowly, and is quicker with 2 GB or more."
    else
        success "RAM: ${ram_mb}MB"
    fi

    local disk_gb
    disk_gb="$(df -P / | awk 'NR==2 {printf "%.0f", $4/1048576}')"
    [ "${disk_gb:-0}" -ge 5 ] || fatal "Only ${disk_gb} GB of disk is free, and Coresmith needs 5 GB. Free some space, then run the installer again."
    if [ "${disk_gb:-0}" -lt 10 ]; then
        warn "Only ${disk_gb} GB of disk is free. Leave 10 GB or more for apps and their backups."
    else
        success "Disk: ${disk_gb}GB free"
    fi
}

# ── Prompts ──────────────────────────────────────────────────────────────────

banner() {
    printf '\n%s%s╔══════════════════════════════════════╗%s\n' "$BOLD" "$BLUE" "$NC"
    printf '%s%s║          Coresmith Installer         ║%s\n' "$BOLD" "$BLUE" "$NC"
    printf '%s%s║                v%-21s║%s\n' "$BOLD" "$BLUE" "$CORESMITH_VERSION" "$NC"
    printf '%s%s╚══════════════════════════════════════╝%s\n\n' "$BOLD" "$BLUE" "$NC"
}

interactive_prompts() {
    $UNATTENDED && return 0
    [ -t 0 ] || return 0

    banner

    if [ -z "$DOMAIN" ]; then
        printf 'Domain for Coresmith, or Enter to use %s%s%s: ' "$BOLD" "$SERVER_IP" "$NC"
        read -r DOMAIN
    fi

    if [ -n "$DOMAIN" ] && [ -z "$ACME_EMAIL" ]; then
        printf "Email for Let's Encrypt certificates: "
        read -r ACME_EMAIL
    fi

    if ! $DB_EXPLICITLY_SET; then
        printf '\n%sChoose a database:%s\n' "$BOLD" "$NC"
        printf '%s⚠  This cannot be changed after installation.%s\n\n' "$YELLOW" "$NC"
        printf '  %s1) SQLite%s (recommended): no daemon, no credentials, one file.\n' "$GREEN" "$NC"
        printf '  2) PostgreSQL: installed and configured for you.\n'
        printf '  3) MySQL: installed and configured for you.\n\n'
        printf '  Select [1/2/3] (default 1): '
        read -r choice
        case "${choice:-1}" in
        1) DB_DRIVER="sqlite" ;;
        2) DB_DRIVER="pgsql" ;;
        3) DB_DRIVER="mysql" ;;
        *)
            DB_DRIVER="sqlite"
            warn "That isn't one of the choices, so Coresmith uses SQLite."
            ;;
        esac
        [ "$DB_DRIVER" = "pgsql" ] && DB_PORT="${DB_PORT:-5432}"
        [ "$DB_DRIVER" = "mysql" ] && DB_PORT="${DB_PORT:-3306}"
    fi
}

choose_address() {
    local existing wanted

    existing="$(env_value APP_URL)"
    existing="${existing#*://}"
    existing="${existing%%/*}"
    wanted="$(printf '%s' "$DOMAIN" | tr '[:upper:]' '[:lower:]')"

    PANEL_HOST="${existing:-$SERVER_IP}"
    PANEL_URL="https://${PANEL_HOST}"
    TARGET_DOMAIN=""

    if [ -n "$wanted" ] && [ "$wanted" != "$PANEL_HOST" ]; then
        TARGET_DOMAIN="$wanted"
    fi
}

refuse_link() {
    local path

    for path in "$@"; do
        if [ -L "$path" ]; then
            fatal "${path} is a symbolic link, so the installer stopped rather than follow it as root. Put the real file or directory back, then run the installer again."
        fi
    done
}

refuse_linked_layout() {
    refuse_link "$RELEASES_DIR" "$SHARED_DIR" "$SHARED_DIR/.env" "$UPDATES_DIR" "$ADDRESS_DIR" "$DATA_DIR/database.sqlite" "$SETUP_TOKEN_FILE"
}

trust_repository() {
    git config --system --add safe.directory "$CORESMITH_REPO" 2>/dev/null || true
    if [ -d "$CORESMITH_REPO/.git" ]; then
        git config --system --add safe.directory "$CORESMITH_REPO/.git" 2>/dev/null || true
    fi
}

require_release_ref() {
    local ref="${CORESMITH_BRANCH:-v${INSTALL_VERSION:-$CORESMITH_VERSION}}" found=0

    trust_repository
    (cd / && sudo -u coresmith env GIT_TERMINAL_PROMPT=0 git ls-remote --exit-code "$CORESMITH_REPO" "refs/heads/${ref}" "refs/tags/${ref}") >/dev/null 2>&1 || found=$?

    case "$found" in
    0) ;;
    2) fatal "${CORESMITH_REPO} has no ${ref}, so nothing was changed. Pass --version <x.y.z> for a release it has, or --branch <name> for a branch." ;;
    *) fatal "Could not reach ${CORESMITH_REPO}, so nothing was changed. Check the repository is reachable, then run the installer again." ;;
    esac
}

valid_release_name() {
    local pattern='^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?-[0-9a-f]{7}$'

    [[ "$1" =~ $pattern ]]
}

name_release() {
    local version commit name

    version="$(sudo -u coresmith cat "$1/VERSION" 2>/dev/null | tr -d '[:space:]' || true)"
    commit="$(sudo -u coresmith git -C "$1" rev-parse HEAD 2>/dev/null || true)"
    commit="${commit:-0000000}"
    name="${version:-0.0.0}-${commit:0:7}"

    valid_release_name "$name" || return 1
    RELEASE_DIR="$RELEASES_DIR/$name"
    RELEASE_VERSION="${version:-0.0.0}"
}

write_release_sentinel() {
    local dir="$1" tag="${2:-}" commit tag_json="null"

    commit="$(sudo -u coresmith git -C "$dir" rev-parse HEAD 2>/dev/null || true)"
    [ -z "$tag" ] || tag_json="\"${tag}\""

    sudo -u coresmith tee "$dir/.coresmith-release.json" >/dev/null <<JSON
{"schema":1,"version":"${RELEASE_VERSION:-0.0.0}","commit":"${commit}","tag":${tag_json},"signature":"unchecked","fingerprint":null,"built_at":"$(date -u +%Y-%m-%dT%H:%M:%SZ)","built_by":"installer"}
JSON
}

switch_release() {
    local tmp="$CORESMITH_ROOT/.app-$$"

    PREVIOUS_RELEASE="$(readlink "$INSTALL_DIR" 2>/dev/null || true)"
    ln -sfn "$RELEASE_DIR" "$tmp"
    mv -Tf "$tmp" "$INSTALL_DIR"
    chown -h coresmith:coresmith "$INSTALL_DIR"
}

seal_and_switch_release() {
    local tag=""

    [ -n "$CORESMITH_BRANCH" ] || tag="v${INSTALL_VERSION:-$CORESMITH_VERSION}"
    write_release_sentinel "$RELEASE_DIR" "$tag"
    switch_release
}

prune_releases() {
    local entry name current="${RELEASE_DIR##*/}" previous="${PREVIOUS_RELEASE##*/}"

    if [ -z "$previous" ] || [ "$previous" = "$current" ]; then
        return 0
    fi

    for entry in "$RELEASES_DIR"/* "$RELEASES_DIR"/.[!.]*; do
        name="${entry##*/}"

        if [ -L "$entry" ] || [ ! -d "$entry" ] || [ "$name" = "$current" ] || [ "$name" = "$previous" ]; then
            continue
        fi

        rm -rf "$entry"
        log "Removed old release ${name}"
    done
}

adopt_legacy_layout() {
    if [ ! -d "$INSTALL_DIR" ] || [ -L "$INSTALL_DIR" ]; then
        return 0
    fi

    local item

    require_release_ref
    name_release "$INSTALL_DIR" ||
        fatal "The install in ${INSTALL_DIR} has a VERSION Coresmith can't name a release after. Put a version like 1.2.3 in ${INSTALL_DIR}/VERSION, then run the installer again."

    refuse_link "$RELEASES_DIR" "$SHARED_DIR"
    mkdir -p "$RELEASES_DIR" "$SHARED_DIR"
    chown coresmith:coresmith "$RELEASES_DIR" "$SHARED_DIR"

    if [ ! -f "$SHARED_DIR/.env" ] && [ -f "$INSTALL_DIR/.env" ]; then
        mv "$INSTALL_DIR/.env" "$SHARED_DIR/.env"
    fi

    if [ ! -d "$SHARED_DIR/storage" ] && [ -d "$INSTALL_DIR/storage" ]; then
        mv "$INSTALL_DIR/storage" "$SHARED_DIR/storage"
    fi

    rm -rf "$RELEASE_DIR"
    mv "$INSTALL_DIR" "$RELEASE_DIR"

    for item in storage .env; do
        if [ -e "$RELEASE_DIR/$item" ] && [ ! -L "$RELEASE_DIR/$item" ]; then
            mv "$RELEASE_DIR/$item" "$RELEASE_DIR/$item.legacy-$$"
        fi
    done

    ln -sfn "$SHARED_DIR/storage" "$RELEASE_DIR/storage"
    ln -sfn "$SHARED_DIR/.env" "$RELEASE_DIR/.env"
    chown -h coresmith:coresmith "$RELEASE_DIR/storage" "$RELEASE_DIR/.env"

    write_release_sentinel "$RELEASE_DIR" ""
    switch_release

    log "Moved the existing install into ${RELEASE_DIR}; its settings and data are kept."
}

adopt_existing_install() {
    [ -f "$SHARED_DIR/.env" ] || return 0

    log "Existing installation found; keeping its settings unless this run overrides them."

    if [ -z "$DOMAIN" ]; then
        local url
        url="$(env_value APP_URL)"
        url="${url#*://}"
        DOMAIN="${url%%/*}"
    fi

    [ -n "$ACME_EMAIL" ] || ACME_EMAIL="$(env_value ACME_EMAIL)"

    if ! $DB_EXPLICITLY_SET; then
        DB_DRIVER="$(env_value DB_CONNECTION)"
        DB_DRIVER="${DB_DRIVER:-sqlite}"
        DB_EXPLICITLY_SET=true

        if [ "$DB_DRIVER" != "sqlite" ]; then
            DB_HOST="$(env_value DB_HOST)"
            DB_PORT="$(env_value DB_PORT)"
            DB_NAME="$(env_value DB_DATABASE)"
            DB_USER="$(env_value DB_USERNAME)"
        fi
    fi

    if [ "$DB_DRIVER" != "sqlite" ] && [ -z "$DB_PASSWORD" ]; then
        DB_PASSWORD="$(env_value DB_PASSWORD)"
    fi
}

ensure_database_password() {
    if [ "$DB_DRIVER" != "sqlite" ] && [ -z "$DB_PASSWORD" ]; then
        DB_PASSWORD="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
        log "Database password generated and written to .env."
    fi
}

# ── Phase 1: packages ────────────────────────────────────────────────────────

retire_php_ppa() {
    local file retired=false

    for file in "$APT_SOURCES"/ondrej-ubuntu-php-*.sources "$APT_SOURCES"/ondrej-ubuntu-php-*.list "$APT_TRUSTED/ondrej-ubuntu-php.gpg"; do
        if [ -f "$file" ]; then
            rm -f "$file"
            retired=true
        fi
    done

    if $retired; then
        log "Moving PHP to packages.sury.org, since Ondřej Surý's PPA for PHP is deprecated."
    fi
}

add_php_repository() {
    local source download list="$APT_SOURCES/sury-php.list"

    for source in "$APT_SOURCES"/*.list "$APT_SOURCES"/*.sources; do
        if [ "$source" != "$list" ] && [ -f "$source" ] && grep -q 'packages\.sury\.org/php' "$source"; then
            log "PHP already comes from packages.sury.org."

            return 0
        fi
    done

    download="$(mktemp -d)"
    run curl -fsSLo "$download/debsuryorg-archive-keyring.deb" --retry 3 --connect-timeout 20 --max-time 120 https://packages.sury.org/debsuryorg-archive-keyring.deb
    run dpkg -i "$download/debsuryorg-archive-keyring.deb"
    rm -rf "$download"
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" >"$list"
}

install_dnf_packages() {
    local php="php" redis="redis" release="${OS_VERSION%%.*}" epel=""

    case "$OS_ID" in
    rocky | almalinux)
        run dnf install -y epel-release
        run dnf install -y "https://rpms.remirepo.net/enterprise/remi-release-${release}.rpm"
        run dnf module reset php -y
        run dnf module enable "php:remi-${PHP_VERSION}" -y
        [ "$release" -lt 10 ] || redis="valkey"
        epel="--enablerepo=epel"
        ;;
    amzn)
        php="php${PHP_VERSION}"
        redis="redis6"
        ;;
    esac

    run dnf install -y ${epel:+"$epel"} \
        "$php-fpm" "$php-cli" "$php-mbstring" "$php-xml" "$php-zip" "$php-bcmath" \
        "$php-gd" "$php-pdo" "$php-pecl-redis6" "$php-intl" "$php-pgsql" "$php-mysqlnd" \
        "$php-process" "$php-sodium"
    run dnf install -y --allowerasing git curl wget unzip zip jq openssl sqlite "$redis" acl fail2ban
    curl -fsSL https://rpm.nodesource.com/setup_24.x | run bash -
    run dnf install -y nodejs
}

name_redis_tools() {
    local tool name

    for tool in server cli; do
        for name in valkey redis6; do
            if [ ! -e "/usr/bin/redis-$tool" ] && [ -e "/usr/bin/$name-$tool" ]; then
                ln -s "$name-$tool" "/usr/bin/redis-$tool"
            fi
        done
    done
}

redis_service() {
    run systemctl "$@" redis-server || run systemctl "$@" redis || run systemctl "$@" valkey || run systemctl "$@" redis6
}

refresh_packages() {
    local try

    for try in 1 2 3; do
        run apt-get update -qq --allow-releaseinfo-change-label && return 0
        [ "$try" -lt 3 ] || return 1
        log "The package lists didn't arrive whole. Trying again in 20 seconds..."
        sleep 20
    done
}

install_system_packages() {
    log "Phase 1/8: installing system packages..."

    case "$PKG_MANAGER" in
    apt)
        export DEBIAN_FRONTEND=noninteractive
        retire_php_ppa
        refresh_packages
        run apt-get install -y -qq ca-certificates curl gnupg lsb-release
        add_php_repository
        refresh_packages
        run apt-get install -y -qq \
            "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mbstring" \
            "php${PHP_VERSION}-xml" "php${PHP_VERSION}-curl" "php${PHP_VERSION}-zip" \
            "php${PHP_VERSION}-bcmath" "php${PHP_VERSION}-gd" "php${PHP_VERSION}-sqlite3" \
            "php${PHP_VERSION}-redis" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-readline" \
            "php${PHP_VERSION}-pgsql" "php${PHP_VERSION}-mysql"

        run apt-get install -y -qq git curl wget unzip zip jq openssl sqlite3 redis-server acl fail2ban
        curl -fsSL https://deb.nodesource.com/setup_24.x | run bash -
        run apt-get install -y -qq nodejs
        ;;
    dnf) install_dnf_packages ;;
    esac

    name_redis_tools

    if ! command -v composer >/dev/null 2>&1; then
        curl -fsS https://getcomposer.org/installer -o /tmp/composer-setup.php
        run php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
        rm -f /tmp/composer-setup.php
    fi

    if ! command -v bun >/dev/null 2>&1; then
        run env BUN_INSTALL=/usr/local/lib/bun bash -c "curl -fsSL https://bun.sh/install | bash"
        ln -sf /usr/local/lib/bun/bin/bun /usr/local/bin/bun
    fi

    install_database_engine

    success "System packages installed"
}

wait_for_systemd() {
    for _ in $(seq 1 40); do
        if systemctl show --property=Version >/dev/null 2>&1; then
            return 0
        fi

        sleep 0.5
    done
}

accept_postgres_passwords() {
    local hba ident='^(host[[:space:]]+all[[:space:]]+all[[:space:]]+(127\.0\.0\.1/32|::1/128)[[:space:]]+)ident[[:space:]]*$'

    hba="$(sudo -u postgres psql -Atc 'SHOW hba_file')"

    if grep -Eq "$ident" "$hba"; then
        sed -E "s#${ident}#\\1scram-sha-256#" "$hba" >"$hba.coresmith"
        cat "$hba.coresmith" >"$hba"
        rm -f "$hba.coresmith"
        run sudo -u postgres psql -c "ALTER SYSTEM SET password_encryption = 'scram-sha-256';" -c 'SELECT pg_reload_conf();'
    fi
}

close_mysql_root() {
    local open="SELECT COUNT(*) FROM mysql.user WHERE user = 'root' AND host = 'localhost' AND authentication_string = '' AND plugin NOT IN ('auth_socket', 'unix_socket')"
    local loaded="SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'auth_socket' AND PLUGIN_STATUS = 'ACTIVE'"

    [ "$(mysql -u root -NBe "$open")" != "0" ] || return 0

    [ "$(mysql -u root -NBe "$loaded")" = "1" ] || mysql -u root -e "INSTALL PLUGIN auth_socket SONAME 'auth_socket.so'"
    mysql -u root -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket"
}

install_database_engine() {
    case "$DB_DRIVER" in
    sqlite) success "SQLite $(sqlite3 --version | awk '{print $1}')" ;;
    pgsql)
        if ! command -v psql >/dev/null 2>&1; then
            log "Installing PostgreSQL..."
            case "$PKG_MANAGER" in
            apt) run apt-get install -y -qq postgresql postgresql-client ;;
            dnf)
                case "$OS_ID" in
                amzn) run dnf install -y postgresql17-server ;;
                *) run dnf install -y postgresql-server postgresql ;;
                esac
                run postgresql-setup --initdb || true
                ;;
            esac
        fi
        wait_for_systemd
        run systemctl enable --now postgresql
        accept_postgres_passwords

        [ -n "$DB_PASSWORD" ] || fatal "The installer has no password for PostgreSQL, so it stopped. Run it again, or pass one with --db-password."
        [ "$(sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'" || true)" = 1 ] ||
            sudo -u postgres psql -c "CREATE ROLE \"${DB_USER}\" WITH LOGIN PASSWORD '${DB_PASSWORD}';"
        [ "$(sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'" || true)" = 1 ] ||
            sudo -u postgres psql -c "CREATE DATABASE \"${DB_NAME}\" OWNER \"${DB_USER}\";"
        success "PostgreSQL database ${DB_NAME} ready"
        ;;
    mysql)
        if ! command -v mysql >/dev/null 2>&1; then
            log "Installing MySQL..."
            case "$OS_ID-${OS_VERSION%%.*}" in
            ubuntu-*) run apt-get install -y -qq mysql-server mysql-client ;;
            debian-*) run apt-get install -y -qq default-mysql-server default-mysql-client ;;
            rocky-10 | almalinux-10) run dnf install -y mysql8.4-server ;;
            amzn-*) run dnf install -y mariadb118-server ;;
            *) run dnf install -y mysql-server ;;
            esac
            if [ -d /etc/my.cnf.d ]; then
                printf '[mysqld]\nbind-address = 127.0.0.1\nloose-mysqlx-bind-address = 127.0.0.1\n' >/etc/my.cnf.d/coresmith-bind.cnf
            fi
        fi
        wait_for_systemd
        run systemctl enable --now mysqld || run systemctl enable --now mysql || run systemctl enable --now mariadb || true
        close_mysql_root

        [ -n "$DB_PASSWORD" ] || fatal "The installer has no password for MySQL, so it stopped. Run it again, or pass one with --db-password."
        mysql -u root -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        mysql -u root -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';"
        mysql -u root -e "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER, LOCK TABLES, EXECUTE, CREATE TEMPORARY TABLES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';"
        mysql -u root -e "FLUSH PRIVILEGES;"
        success "MySQL database ${DB_NAME} ready"
        ;;
    esac
}

# ── Phase 2: Caddy ───────────────────────────────────────────────────────────

caddy_new_enough() {
    local major minor

    read -r major minor <<<"$(caddy version 2>/dev/null | head -1 | sed -E 's/^v?([0-9]+)\.([0-9]+).*/\1 \2/' || true)"
    [[ "$major" =~ ^[0-9]+$ && "$minor" =~ ^[0-9]+$ ]] || return 1
    [ "$major" -gt 2 ] || { [ "$major" -eq 2 ] && [ "$minor" -ge 8 ]; }
}

install_caddy() {
    log "Phase 2/8: installing Caddy..."

    if command -v caddy >/dev/null 2>&1 && caddy_new_enough; then
        success "Caddy already present: $(caddy version | head -1)"
        return 0
    fi

    case "$PKG_MANAGER" in
    apt)
        run apt-get install -y -qq debian-keyring debian-archive-keyring apt-transport-https
        curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' |
            gpg --batch --yes --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
        curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' \
            >/etc/apt/sources.list.d/caddy-stable.list
        printf 'Package: caddy\nPin: origin dl.cloudsmith.io\nPin-Priority: 1001\n' >/etc/apt/preferences.d/caddy
        refresh_packages
        run apt-get install -y -qq caddy
        ;;
    dnf)
        run dnf install -y 'dnf-command(copr)' || true
        if [ "$OS_ID" = "amzn" ]; then
            run dnf copr enable @caddy/caddy "epel-9-$(uname -m)" -y
        else
            run dnf copr enable @caddy/caddy -y
        fi
        run dnf install -y caddy
        ;;
    esac

    command -v caddy >/dev/null 2>&1 || fatal "Caddy didn't install. The reason is in $LOG_FILE."
    caddy_new_enough || fatal "Caddy $(caddy version | head -1) is too old: Coresmith needs 2.8 or newer. $LOG_FILE says where it came from."
    success "Caddy installed: $(caddy version | head -1)"
}

# ── Phase 3: user and directories ────────────────────────────────────────────

create_user_and_dirs() {
    log "Phase 3/8: creating the coresmith user and directories..."

    id coresmith >/dev/null 2>&1 ||
        useradd --system --shell /bin/bash --home-dir /opt/coresmith --create-home coresmith

    refuse_link "$RELEASES_DIR" "$SHARED_DIR" "$UPDATES_DIR" "$ADDRESS_DIR"
    mkdir -p "$DATA_DIR" "$UPDATES_DIR" "$ADDRESS_DIR" "$RELEASES_DIR" "$SHARED_DIR" /etc/caddy /var/log/caddy

    chown -R coresmith:coresmith "$DATA_DIR"
    chown coresmith:coresmith "$CORESMITH_ROOT" "$RELEASES_DIR" "$SHARED_DIR" "$UPDATES_DIR" "$ADDRESS_DIR"
    chmod 700 "$DATA_DIR"
    chmod 700 "$UPDATES_DIR" "$ADDRESS_DIR"

    success "User and directories created"
}

# ── Phase 4: application ─────────────────────────────────────────────────────

install_coresmith_app() {
    log "Phase 4/8: installing the Coresmith application..."

    # Git refuses to clone a directory owned by another user unless it is marked safe.
    trust_repository

    local ref="${CORESMITH_BRANCH:-v${INSTALL_VERSION:-$CORESMITH_VERSION}}" incoming

    incoming="$RELEASES_DIR/.incoming-$$"
    rm -rf "$incoming"
    cd /
    sudo -u coresmith git -c advice.detachedHead=false clone --quiet --depth 1 --branch "$ref" "$CORESMITH_REPO" "$incoming" ||
        fatal "Could not fetch ${ref} from ${CORESMITH_REPO}. Check the repository is reachable and has that release; to install a branch, pass --branch <name>."

    name_release "$incoming" || {
        rm -rf "$incoming"
        fatal "The VERSION file in ${ref} isn't a version like 1.2.3, so Coresmith can't name the release. Install a release with --version <x.y.z>, or fix VERSION on that branch, then run the installer again."
    }

    if [ -f "$RELEASE_DIR/.coresmith-release.json" ]; then
        rm -rf "$incoming"
    else
        rm -rf "$RELEASE_DIR"
        mv "$incoming" "$RELEASE_DIR"
    fi

    if [ ! -d "$SHARED_DIR/storage" ]; then
        mv "$RELEASE_DIR/storage" "$SHARED_DIR/storage"
    else
        rm -rf "$RELEASE_DIR/storage"
    fi

    ln -sfn "$SHARED_DIR/storage" "$RELEASE_DIR/storage"
    ln -sfn "$SHARED_DIR/.env" "$RELEASE_DIR/.env"
    chown -h coresmith:coresmith "$RELEASE_DIR/storage" "$RELEASE_DIR/.env"
    chown -R coresmith:coresmith "$SHARED_DIR/storage"

    cd "$RELEASE_DIR"
    run as_coresmith composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
    run sudo -u coresmith php artisan package:discover --ansi
    run sudo -u coresmith php artisan vendor:publish --tag=laravel-assets --ansi --force
    run as_coresmith bun install --frozen-lockfile

    success "Application installed"
}

# ── Phase 5: environment ─────────────────────────────────────────────────────

env_value() {
    local file="$SHARED_DIR/.env"

    [ -f "$file" ] || return 0

    KEY="$1" awk '
        BEGIN { key = ENVIRON["KEY"] }
        index($0, key "=") == 1 { value = substr($0, length(key) + 2); gsub(/^"|"$/, "", value); print value; exit }
    ' "$file"
}

vault_key_is_valid() {
    local key

    key="$(env_value CORESMITH_VAULT_KEY)"
    [ -n "$key" ] && [ "$(printf '%s' "$key" | base64 -d 2>/dev/null | wc -c | tr -d ' ')" = "32" ]
}

ensure_env_secret() {
    case "$(env_value "$1" | tr '[:upper:]' '[:lower:]')" in
    '' | null | '(null)' | empty | '(empty)') update_env "$1" "$2" ;;
    esac
}

use_daily_logs() {
    case "$(env_value LOG_STACK)" in
    '' | single) update_env LOG_STACK "daily" ;;
    esac
}

update_env() {
    local key="$1" value="$2" file="$SHARED_DIR/.env" tmp

    refuse_link "$file"
    tmp="$(mktemp "$SHARED_DIR/.env.XXXXXX")"

    # Values reach awk through the environment, so none of it is ever read as a pattern.
    KEY="$key" VALUE="$value" awk '
        BEGIN { key = ENVIRON["KEY"]; value = ENVIRON["VALUE"]; replaced = 0 }
        index($0, key "=") == 1 { print key "=" value; replaced = 1; next }
        { print }
        END { if (!replaced) print key "=" value }
    ' "$file" >"$tmp" || {
        rm -f "$tmp"
        return 1
    }

    mv -f "$tmp" "$file"
}

redis_requires() {
    [ "$(REDISCLI_AUTH="$1" redis-cli -p 6379 ping 2>/dev/null)" = "PONG" ] &&
        [ "$(redis-cli -p 6379 ping 2>/dev/null)" != "PONG" ]
}

secure_redis() {
    local config="" candidate password tmp

    password="$(env_value REDIS_PASSWORD)"

    for candidate in $REDIS_CONFIGS; do
        if [ -f "$candidate" ]; then
            config="$candidate"
            break
        fi
    done

    [ -n "$config" ] || fatal "Couldn't find Redis's configuration to give it a password."

    refuse_link "$config"
    tmp="$(mktemp "${config}.XXXXXX")"

    PASSWORD="$password" awk '
        /^[[:space:]]*#?[[:space:]]*requirepass[[:space:]]/ { next }
        { print }
        END { print "requirepass " ENVIRON["PASSWORD"] }
    ' "$config" >"$tmp"

    cat "$tmp" >"$config"
    rm -f "$tmp"

    if redis_requires "$password"; then
        return 0
    fi

    if systemctl is-active --quiet coresmith-horizon; then
        log "Stopping coresmith-horizon while Redis takes its new password. It starts again at the end of the install."
        run systemctl stop coresmith-horizon
    fi

    redis_service restart

    for _ in 1 2 3 4 5 6 7 8 9 10; do
        if redis_requires "$password"; then
            return 0
        fi

        sleep 1
    done

    fatal "Redis didn't accept Coresmith's new password. Its log is in journalctl -u redis-server, -u redis or -u valkey."
}

configure_environment() {
    log "Phase 5/8: configuring the environment..."

    cd "$RELEASE_DIR"
    [ -f "$SHARED_DIR/.env" ] || sudo -u coresmith cp "$RELEASE_DIR/.env.example" "$SHARED_DIR/.env"

    update_env APP_NAME "Coresmith"
    update_env APP_ENV "production"
    update_env APP_DEBUG "false"
    update_env APP_URL "$PANEL_URL"
    update_env CORESMITH_CADDY_SITE "$CADDY_SITE"
    update_env CORESMITH_CADDY_ADMIN_SOCKET "$CADDY_ADMIN_SOCKET"
    update_env APP_TIMEZONE "UTC"
    use_daily_logs

    update_env DB_CONNECTION "$DB_DRIVER"
    case "$DB_DRIVER" in
    sqlite)
        update_env DB_DATABASE "$DATA_DIR/database.sqlite"
        refuse_link "$DATA_DIR/database.sqlite"
        touch "$DATA_DIR/database.sqlite"
        chown coresmith:coresmith "$DATA_DIR/database.sqlite"
        chmod 600 "$DATA_DIR/database.sqlite"
        ;;
    pgsql | mysql)
        update_env DB_HOST "$DB_HOST"
        update_env DB_PORT "$DB_PORT"
        update_env DB_DATABASE "$DB_NAME"
        update_env DB_USERNAME "$DB_USER"
        update_env DB_PASSWORD "$DB_PASSWORD"
        ;;
    esac

    update_env REDIS_HOST "127.0.0.1"
    update_env REDIS_PORT "6379"
    ensure_env_secret REDIS_PASSWORD "$(openssl rand -hex 32)"
    secure_redis
    update_env QUEUE_CONNECTION "redis"
    update_env CACHE_STORE "redis"
    update_env SESSION_DRIVER "redis"
    update_env DB_QUEUE_CONNECTION "$DB_DRIVER"
    update_env DB_CACHE_CONNECTION "$DB_DRIVER"

    vault_key_is_valid || update_env CORESMITH_VAULT_KEY "$(openssl rand -base64 32)"
    update_env CORESMITH_SETUP_TOKEN_PATH "$SETUP_TOKEN_FILE"
    update_env CORESMITH_UPDATES_ENABLED "true"
    update_env CORESMITH_REPOSITORY "$CORESMITH_REPO"

    # A self-hosted panel is not a signup page. The owner account comes from the
    # setup token; everyone else is invited into a team.
    update_env CORESMITH_ALLOW_REGISTRATION "false"

    update_env BROADCAST_CONNECTION "reverb"
    update_env REVERB_APP_ID "coresmith"
    ensure_env_secret REVERB_APP_KEY "$(openssl rand -hex 16)"
    ensure_env_secret REVERB_APP_SECRET "$(openssl rand -hex 32)"
    update_env REVERB_HOST "127.0.0.1"
    update_env REVERB_PORT "6001"
    update_env REVERB_SCHEME "http"
    update_env VITE_REVERB_APP_KEY "$(env_value REVERB_APP_KEY)"
    update_env VITE_REVERB_HOST "$PANEL_HOST"
    update_env VITE_REVERB_PORT "443"
    update_env VITE_REVERB_SCHEME "https"

    [ -n "$ACME_EMAIL" ] && update_env ACME_EMAIL "$ACME_EMAIL"

    refuse_link "$SHARED_DIR/.env"
    chown coresmith:coresmith "$SHARED_DIR/.env"
    chmod 600 "$SHARED_DIR/.env"

    [ -n "$(env_value APP_KEY)" ] || sudo -u coresmith php artisan key:generate --force --no-interaction >/dev/null

    # The frontend bundle carries the Reverb host, so it is built after the env exists.
    run as_coresmith bun run build

    sudo -u coresmith php artisan migrate --force --no-interaction >/dev/null
    run sudo -u coresmith php artisan config:cache
    run sudo -u coresmith php artisan route:cache
    run sudo -u coresmith php artisan view:cache

    rm -rf "$RELEASE_DIR/node_modules"
    seal_and_switch_release

    success "Environment configured"
}

# ── Phase 6: Caddy configuration ─────────────────────────────────────────────

is_ip_address() {
    [[ "$1" =~ ^[0-9]+(\.[0-9]+){3}$ || "$1" == *:* ]]
}

is_private_ip() {
    [[ "$1" =~ ^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]
}

on_cloud() {
    [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 1 http://169.254.169.254/ 2>/dev/null)" != "000" ]
}

cloud_note() {
    if ! $ON_CLOUD || [ -z "$PUBLIC_IP" ] || [ "$PANEL_HOST" != "$SERVER_IP" ] || [ "$PUBLIC_IP" = "$SERVER_IP" ] || ! is_private_ip "$SERVER_IP"; then
        return 0
    fi

    printf '%s' "https://${SERVER_IP} only opens inside your provider's network. To open Coresmith from the internet, point a domain at ${PUBLIC_IP}, allow TCP ports 80 and 443 in your provider's firewall, then run the installer again with --domain and that domain."
}

caddy_signs_itself() {
    is_ip_address "$1" || [[ "$1" == localhost || "$1" =~ \.(localhost|local|internal|home\.arpa)$ ]]
}

render_site() {
    local host="$1" ip_lines='/__IF_IP__/d'

    if is_ip_address "$host"; then
        ip_lines='s/__IF_IP__//'
    fi

    sed -e "s|__ADDRESSES__|${host}|" -e '/^__REDIRECTS__$/d' -e "$ip_lines" "$RELEASE_DIR/resources/caddy/panel.caddy"
}

configure_caddy() {
    log "Phase 6/8: configuring Caddy for Coresmith..."

    local fpm_sock="/run/php/coresmith-panel-fpm.sock"
    printf 'd /run/php 0755 root root -\n' >"$PHP_TMPFILES"
    chmod 0644 "$PHP_TMPFILES"
    run systemd-tmpfiles --create "$PHP_TMPFILES"

    printf 'd %s 0750 caddy coresmith -\n' "$CADDY_ADMIN_DIR" >"$CADDY_ADMIN_TMPFILES"
    chmod 0644 "$CADDY_ADMIN_TMPFILES"
    run systemd-tmpfiles --create "$CADDY_ADMIN_TMPFILES"

    {
        printf '{\n'
        printf '    admin unix/%s|0222\n' "$CADDY_ADMIN_SOCKET"
        [ -n "$ACME_EMAIL" ] && printf '    email %s\n' "$ACME_EMAIL"
        printf '    skip_install_trust\n'
        printf '    on_demand_tls {\n        permission http http://127.0.0.1:8484/api/caddy/ask\n    }\n'
        printf '    log {\n        output file /var/log/caddy/access.log\n        format json\n    }\n'
        printf '}\n\n'
        printf 'import %s\n' "$CADDY_SITE"
    } >/etc/caddy/Caddyfile


    local pool_dir=""
    for dir in "/etc/php/${PHP_VERSION}/fpm/pool.d" /etc/php-fpm.d /etc/php/fpm/pool.d; do
        [ -d "$dir" ] && {
            pool_dir="$dir"
            break
        }
    done
    [ -n "$pool_dir" ] || {
        pool_dir=/etc/php-fpm.d
        mkdir -p "$pool_dir"
    }

    cat >"$pool_dir/coresmith-panel.conf" <<FPMCONF
[coresmith-panel]
user = coresmith
group = coresmith
listen = ${fpm_sock}
listen.owner = caddy
listen.group = caddy
listen.mode = 0660

pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
chdir = ${INSTALL_DIR}/public

php_admin_value[error_log] = ${FPM_ERROR_LOG}
php_admin_flag[log_errors] = on

; The panel drives servers over SSH in pure PHP, so it never needs to spawn processes.
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,dl,putenv
php_admin_value[open_basedir] = ${RELEASES_DIR}:${SHARED_DIR}:${DATA_DIR}:${THIS_MACHINE_DIR}:${UNINSTALL_DIR}:${UNINSTALL_ANSWERS}:/proc/net/if_inet6:/tmp
FPMCONF

    mkdir -p "$CADDY_SITE_DIR"
    chown coresmith:caddy "$CADDY_SITE_DIR"
    chmod 2750 "$CADDY_SITE_DIR"
    render_site "$PANEL_HOST" >"$CADDY_SITE"
    chown coresmith:caddy "$CADDY_SITE"
    chmod 0640 "$CADDY_SITE"
    rm -f "$LEGACY_CADDY_SITE"

    setfacl -P -m u:caddy:x "$CORESMITH_ROOT" "$RELEASES_DIR" "$RELEASE_DIR"
    setfacl -R -P -m u:caddy:rX "$RELEASE_DIR/public"

    mkdir -p /var/log/caddy
    chown -R caddy:caddy /var/log/caddy

    { sudo -u caddy caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile; } >>"$LOG_FILE" 2>&1 ||
        fatal "The generated Caddy configuration is invalid. See ${LOG_FILE} for Caddy's explanation."

    success "Caddy configured for ${PANEL_HOST}"
}

# ── Phase 7: systemd ─────────────────────────────────────────────────────────

defer_library_restarts() {
    [ -d "${NEEDRESTART_CONF%/conf.d/*}" ] || return 0

    mkdir -p "${NEEDRESTART_CONF%/*}"
    cat >"$NEEDRESTART_CONF" <<'NEEDRESTART'
$nrconf{override_rc}{qr(^coresmith-(?:horizon|reverb)\.service$)} = 0;
$nrconf{override_rc}{qr(^redis-server\.service$)} = 0;
NEEDRESTART
}

create_systemd_services() {
    log "Phase 7/8: creating systemd services..."

    remove_legacy_caddy_drop_in
    install_this_machine_helper
    install_uninstall_helper
    create_apps_slice
    start_unconfined caddy php-fpm
    restart_after_crash caddy "php${PHP_VERSION}-fpm" php-fpm redis-server redis valkey redis6

    cat >/etc/systemd/system/coresmith-horizon.service <<UNIT
[Unit]
Description=Coresmith Horizon Queue Worker
After=network.target redis.service

[Service]
Type=simple
User=coresmith
Group=coresmith
WorkingDirectory=${INSTALL_DIR}
ExecStart=${UNCONFINED}/usr/bin/php artisan horizon
Restart=always
RestartSec=5
StandardOutput=append:${HORIZON_LOG}
StandardError=append:${HORIZON_LOG}

NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=${SHARED_DIR}/storage ${DATA_DIR} -${THIS_MACHINE_DIR}
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true

[Install]
WantedBy=multi-user.target
UNIT

    cat >/etc/systemd/system/coresmith-reverb.service <<UNIT
[Unit]
Description=Coresmith Reverb WebSocket Server
After=network.target

[Service]
Type=simple
User=coresmith
Group=coresmith
WorkingDirectory=${INSTALL_DIR}
ExecStart=${UNCONFINED}/usr/bin/php artisan reverb:start --host=127.0.0.1 --port=6001
Restart=always
RestartSec=5
StandardOutput=append:${REVERB_LOG}
StandardError=append:${REVERB_LOG}

NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=${SHARED_DIR}/storage ${DATA_DIR}
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true

[Install]
WantedBy=multi-user.target
UNIT

    cat >/etc/systemd/system/coresmith-scheduler.service <<UNIT
[Unit]
Description=Coresmith Scheduler

[Service]
Type=oneshot
User=coresmith
Group=coresmith
WorkingDirectory=${INSTALL_DIR}
ExecStart=${UNCONFINED}/usr/bin/php artisan schedule:run --no-interaction
UNIT

    cat >/etc/systemd/system/coresmith-scheduler.timer <<'UNIT'
[Unit]
Description=Run the Coresmith scheduler every minute

[Timer]
OnCalendar=*:0/1
Persistent=true

[Install]
WantedBy=timers.target
UNIT

    cat >/etc/systemd/system/coresmith-update.service <<UNIT
[Unit]
Description=Coresmith update, started from Settings
After=network-online.target redis-server.service
Wants=network-online.target

[Service]
Type=oneshot
User=coresmith
Group=coresmith
WorkingDirectory=${INSTALL_DIR}
ExecStartPre=-/bin/mv -f ${UPDATES_DIR}/request.json ${UPDATES_DIR}/request.taken.json
ExecStart=${UNCONFINED}/usr/bin/php artisan coresmith:update --requested --no-interaction
TimeoutStartSec=2h
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
UNIT

    cat >/etc/systemd/system/coresmith-update.path <<UNIT
[Unit]
Description=Start a Coresmith update when one is requested

[Path]
PathExists=${UPDATES_DIR}/request.json
Unit=coresmith-update.service

[Install]
WantedBy=multi-user.target
UNIT

    cat >/etc/systemd/system/coresmith-address.service <<UNIT
[Unit]
Description=Coresmith address change, started from Settings or the installer
After=network-online.target redis-server.service caddy.service
Wants=network-online.target

[Service]
Type=oneshot
User=coresmith
Group=coresmith
WorkingDirectory=${INSTALL_DIR}
ExecStartPre=-/bin/mv -f ${ADDRESS_DIR}/request.json ${ADDRESS_DIR}/request.taken.json
ExecStart=${UNCONFINED}/usr/bin/php artisan coresmith:address --no-interaction
ExecStartPost=+${CADDY_PERSIST}
TimeoutStartSec=10min
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ReadWritePaths=${CADDY_SITE_DIR}
UNIT

    cat >/etc/systemd/system/coresmith-address.path <<UNIT
[Unit]
Description=Change Coresmith's address when one is requested

[Path]
PathExists=${ADDRESS_DIR}/request.json
Unit=coresmith-address.service

[Install]
WantedBy=multi-user.target
UNIT

    cat >/etc/systemd/system/coresmith-this-machine.service <<UNIT
[Unit]
Description=Coresmith access to this machine, started from Add server

[Service]
Type=oneshot
ExecStart=${THIS_MACHINE_HELPER}
TimeoutStartSec=2min
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=/root/.ssh /etc/ssh ${THIS_MACHINE_DIR}
RuntimeDirectory=sshd
RuntimeDirectoryPreserve=yes
UNIT

    cat >/etc/systemd/system/coresmith-this-machine.path <<UNIT
[Unit]
Description=Answer Coresmith when it asks to manage this machine

[Path]
PathExists=${THIS_MACHINE_DIR}/request
Unit=coresmith-this-machine.service

[Install]
WantedBy=multi-user.target
UNIT

    cat >/etc/systemd/system/coresmith-uninstall.service <<UNIT
[Unit]
Description=Remove Coresmith, started from Settings

[Service]
Type=oneshot
ExecStart=${UNINSTALL_HELPER} --request ${UNINSTALL_DIR}
TimeoutStartSec=30min
UNIT

    cat >/etc/systemd/system/coresmith-uninstall.path <<UNIT
[Unit]
Description=Remove Coresmith when an owner asks from Settings

[Path]
PathExists=${UNINSTALL_DIR}/request
Unit=coresmith-uninstall.service

[Install]
WantedBy=multi-user.target
UNIT

    defer_library_restarts
    secure_logs
    systemctl daemon-reload
    success "Systemd services created"
}

start_unconfined() {
    local service folder

    [ -n "$UNCONFINED" ] || return 0

    for service in "$@"; do
        [ -f "$SYSTEM_UNITS/${service}.service" ] || continue

        folder="$LOCAL_UNITS/${service}.service.d"
        mkdir -p "$folder"
        {
            printf '[Service]\n'
            sed -nE "s#^(ExecStart|ExecReload)=(/.*)#\\1=\\n\\1=${UNCONFINED}\\2#p" "$SYSTEM_UNITS/${service}.service"
        } >"$folder/$UNCONFINED_DROP_IN"
    done
}

restart_after_crash() {
    local service folder

    for service in "$@"; do
        if [ "$(systemctl show --property=LoadState --value "${service}.service")" != "loaded" ] || [ "$(systemctl show --property=Restart --value "${service}.service")" = "always" ]; then
            continue
        fi

        folder="$LOCAL_UNITS/${service}.service.d"
        mkdir -p "$folder"
        printf '[Unit]\nStartLimitIntervalSec=0\n\n[Service]\nRestart=always\nRestartSec=2\n' >"$folder/$RESTART_DROP_IN"
    done
}

remove_legacy_caddy_drop_in() {
    if [ -f "$CADDY_DROP_IN" ] && grep -qF "ExecStartPost=/bin/bash -c 'sleep 2 && grep -qs" "$CADDY_DROP_IN"; then
        rm -f "$CADDY_DROP_IN"
        rmdir "${CADDY_DROP_IN%/*}" 2>/dev/null || true
    fi
}

install_uninstall_helper() {
    local tmp

    refuse_link "${UNINSTALL_HELPER%/*}" "$UNINSTALL_HELPER" "$UNINSTALL_DIR"
    mkdir -p "${UNINSTALL_HELPER%/*}" "$UNINSTALL_DIR"
    chown root:root "${UNINSTALL_HELPER%/*}"
    chmod 0755 "${UNINSTALL_HELPER%/*}"
    chown root:coresmith "$UNINSTALL_DIR"
    chmod 1770 "$UNINSTALL_DIR"

    tmp="$(mktemp "${UNINSTALL_HELPER}.XXXXXX")"
    cat >"$tmp" <<-'UNINSTALLER'
	#!/usr/bin/env bash
	# Copyright 2026 Monoven Ltd. All rights reserved.
	# Licensed under the Elastic License v2 (ELv2).
	# See LICENSE file in the project root.

	set -Eeuo pipefail

	CORESMITH_ROOT="/opt/coresmith"
	SHARED_DIR="$CORESMITH_ROOT/shared"
	DATA_DIR="/var/lib/coresmith"
	APPS_DIR="/var/coresmith"
	CONFIG_DIR="/etc/coresmith"
	SYSTEMD_DIR="/etc/systemd/system"
	CADDY_DROPIN="/etc/systemd/system/caddy.service.d/coresmith.conf"
	THIS_MACHINE_HELPER="/usr/local/libexec/coresmith/this-machine"
	CADDY_PERSIST="/usr/local/libexec/coresmith/persist-caddy-config"
	THIS_MACHINE_DIR="/var/lib/coresmith-this-machine"
	UNINSTALL_HELPER="/usr/local/libexec/coresmith/uninstall"
	UNINSTALL_DIR="/var/lib/coresmith-uninstall"
	ANSWER_DIR="/run/coresmith-uninstall"
	APPS_SLICE="/etc/systemd/system/coresmith-apps.slice"
	CADDYFILE="/etc/caddy/Caddyfile"
	PANEL_SITE_DIR="/etc/caddy/coresmith"
	LEGACY_PANEL_SITE="/etc/caddy/panel.caddy"
	CADDY_CONFIG="/etc/caddy/caddy-config.json"
	CADDY_ADMIN_TMPFILES="/etc/tmpfiles.d/coresmith-caddy.conf"
	PHP_TMPFILES="/etc/tmpfiles.d/coresmith-php.conf"
	CADDY_ADMIN_DIR="/run/caddy-admin"
	FPM_POOLS="/etc/php/*/fpm/pool.d /etc/php-fpm.d /etc/php/fpm/pool.d"
	FPM_POOL="coresmith-panel.conf"
	FAIL2BAN_JAIL="/etc/fail2ban/jail.d/coresmith.conf"
	FAIL2BAN_FILTER="/etc/fail2ban/filter.d/coresmith-login.conf"
	NEEDRESTART_CONF="/etc/needrestart/conf.d/coresmith.conf"
	LOGS="/var/log/coresmith-*.log"
	SAVE_ROOT="/root"
	DEFAULT_REPOSITORY="https://github.com/monoventech/coresmith.git"
	UNITS="coresmith-update.path coresmith-update.service coresmith-address.path coresmith-address.service coresmith-horizon.service coresmith-reverb.service coresmith-scheduler.timer coresmith-scheduler.service coresmith-this-machine.path coresmith-this-machine.service coresmith-uninstall.path coresmith-uninstall.service"

	YES=false
	PURGE=false
	SAVED=""
	APPS=""
	REPOSITORY=""
	DB_CONNECTION=""
	DB_DATABASE=""
	REQUEST=""
	REQUEST_ID=""
	STATUS=""
	RELEASED=""
	RELEASE_OUTPUT=""

	if [ -t 1 ]; then
	    RED=$'\033[0;31m'
	    GREEN=$'\033[0;32m'
	    YELLOW=$'\033[1;33m'
	    CYAN=$'\033[0;36m'
	    NC=$'\033[0m'
	else
	    RED=""
	    GREEN=""
	    YELLOW=""
	    CYAN=""
	    NC=""
	fi

	log() { printf '%s[coresmith]%s %s\n' "$CYAN" "$NC" "$1"; }
	success() { printf '%s[✓]%s %s\n' "$GREEN" "$NC" "$1"; }
	warn() { printf '%s[!]%s %s\n' "$YELLOW" "$NC" "$1"; }

	fatal() {
	    printf '%s[✗]%s %s\n' "$RED" "$NC" "$1" >&2
	    exit 1
	}

	usage() {
	    cat <<USAGE
	Remove Coresmith from this server.

	Usage: sudo bash uninstall.sh [--yes] [--purge]

	  --yes     Remove it without asking first
	  --purge   Don't keep a copy of Coresmith's settings, backups and database
	  --help    Show this message

	Without --purge, Coresmith's .env, its backups and its SQLite database are saved under ${SAVE_ROOT} first.
	Apps deployed on this machine keep running.
	USAGE

	    exit 0
	}

	parse_args() {
	    while [ $# -gt 0 ]; do
	        case "$1" in
	        --yes) YES=true ;;
	        --purge) PURGE=true ;;
	        --request)
	            shift
	            REQUEST="${1:-}"
	            YES=true
	            ;;
	        --help | -h) usage ;;
	        *) fatal "Unknown option: $1. Run with --help to see the supported options." ;;
	        esac

	        shift
	    done
	}

	answer() {
	    local tmp

	    mkdir -p "$ANSWER_DIR"
	    chmod 0755 "$ANSWER_DIR"
	    tmp="$(mktemp "$ANSWER_DIR/.result.XXXXXX")"

	    if [ "$1" = true ]; then
	        printf '{"id":"%s","ok":true}\n' "$REQUEST_ID" >"$tmp"
	    else
	        printf '{"id":"%s","ok":false,"error":"%s"}\n' "$REQUEST_ID" "$2" >"$tmp"
	    fi

	    chmod 0644 "$tmp"
	    mv -f "$tmp" "$ANSWER_DIR/result.json"
	}

	take_request() {
	    local file="$REQUEST/request"
	    local line=""
	    local pattern='^([A-Za-z0-9]{1,64}) (ping|uninstall)$'
	    local refused="The request wasn't one Coresmith's uninstaller accepts, so nothing changed."

	    if [ -z "$REQUEST" ] || [ "$REQUEST" != "$UNINSTALL_DIR" ] || [ ! -d "$REQUEST" ] || [ -L "$REQUEST" ]; then
	        fatal "Requests are only taken from ${UNINSTALL_DIR}."
	    fi

	    if [ -L "$file" ] || [ ! -f "$file" ] || [ "$(wc -c <"$file")" -gt 128 ]; then
	        rm -f "$file"
	        answer false "$refused"
	        exit 1
	    fi

	    IFS= read -r line <"$file" || true
	    rm -f "$file"

	    if [[ ! "$line" =~ $pattern ]]; then
	        answer false "$refused"
	        exit 1
	    fi

	    REQUEST_ID="${BASH_REMATCH[1]}"

	    if [ "${BASH_REMATCH[2]}" = ping ]; then
	        answer true ""
	        exit 0
	    fi

	    mkdir -p "$ANSWER_DIR"
	    chmod 0755 "$ANSWER_DIR"
	    STATUS="$ANSWER_DIR/status.json"
	    RELEASED="$REQUEST/released.json"
	}

	progress() {
	    local tmp

	    if [ -z "$STATUS" ] || [ ! -d "$ANSWER_DIR" ]; then
	        return 0
	    fi

	    tmp="$(mktemp "$ANSWER_DIR/.status.XXXXXX")"
	    printf '{"id":"%s","stage":"%s","saved":"%s"}\n' "$REQUEST_ID" "$1" "$SAVED" >"$tmp"
	    chmod 0644 "$tmp"
	    mv -f "$tmp" "$STATUS"
	}

	release_servers() {
	    local args=(coresmith:release-servers --no-interaction)

	    if [ -n "$RELEASED" ]; then
	        args+=("--report=$RELEASED")
	    fi

	    if [ -f "$CORESMITH_ROOT/app/artisan" ] && id coresmith >/dev/null 2>&1; then
	        log "Taking Coresmith's key off its servers..."

	        if RELEASE_OUTPUT="$(runuser -u coresmith -- php "$CORESMITH_ROOT/app/artisan" "${args[@]}" 2>&1)"; then
	            printf '%s\n' "$RELEASE_OUTPUT"

	            return 0
	        fi
	    fi

	    RELEASE_OUTPUT=""
	    warn "Couldn't take Coresmith's key off its servers."
	}

	require_root() {
	    if [ "$(id -u)" -ne 0 ]; then
	        fatal "Run the uninstaller as root: sudo bash uninstall.sh"
	    fi
	}

	env_value() {
	    local file="$SHARED_DIR/.env"

	    [ -f "$file" ] || return 0

	    KEY="$1" awk '
	        BEGIN { key = ENVIRON["KEY"] }
	        index($0, key "=") == 1 { value = substr($0, length(key) + 2); gsub(/^"|"$/, "", value); print value; exit }
	    ' "$file"
	}

	read_install() {
	    local app

	    REPOSITORY="$(env_value CORESMITH_REPOSITORY)"
	    DB_CONNECTION="$(env_value DB_CONNECTION)"
	    DB_DATABASE="$(env_value DB_DATABASE)"

	    for app in "$APPS_DIR"/apps/*; do
	        if [ -e "$app" ]; then
	            APPS="${APPS:+$APPS, }${app##*/}"
	        fi
	    done
	}

	give_storage_back() {
	    local path

	    if [ ! -d "$SHARED_DIR/storage" ] || ! id coresmith >/dev/null 2>&1; then
	        return 0
	    fi

	    find "$SHARED_DIR/storage" -uid 0 -print0 2>/dev/null | while IFS= read -r -d '' path; do
	        chown -h coresmith:coresmith "$path" || true
	    done || true
	}

	confirm() {
	    local answer=""

	    if $YES; then
	        return 0
	    fi

	    if [ -n "$APPS" ]; then
	        printf 'This removes Coresmith from this server: its services, its Caddy site, PHP-FPM pool and fail2ban jail, %s, %s and its logs.\n' "$CORESMITH_ROOT" "$DATA_DIR"
	        printf 'Apps deployed here (%s) keep running, with %s, %s and the coresmith user.\n' "$APPS" "$APPS_DIR" "$CONFIG_DIR"
	    else
	        printf 'This removes Coresmith from this server: its services, its Caddy site, PHP-FPM pool and fail2ban jail, %s, %s, its logs and the coresmith user.\n' "$CORESMITH_ROOT" "$DATA_DIR"
	    fi

	    printf "Coresmith's key comes off each server it can reach. The servers, and everything on them, keep running.\n"

	    if ! $PURGE; then
	        printf 'A copy of its .env, backups and database is saved under %s first.\n' "$SAVE_ROOT"
	    fi

	    printf 'Type uninstall to remove Coresmith from this server: '
	    read -r answer || true

	    if [ "$answer" != "uninstall" ]; then
	        give_storage_back
	        fatal "Nothing was removed."
	    fi
	}

	save_copy() {
	    if $PURGE; then
	        return 0
	    fi

	    SAVED="$SAVE_ROOT/coresmith-uninstalled-$(date +%Y%m%d-%H%M%S)"
	    mkdir -p "$SAVED"
	    chmod 700 "$SAVED"

	    if [ -f "$SHARED_DIR/.env" ]; then
	        cp -p "$SHARED_DIR/.env" "$SAVED/.env"
	    fi

	    if [ -d "$SHARED_DIR/storage/app/private/backups" ]; then
	        cp -Rp "$SHARED_DIR/storage/app/private/backups" "$SAVED/backups"
	    fi

	    if [ -f "$DATA_DIR/database.sqlite" ]; then
	        if command -v sqlite3 >/dev/null 2>&1; then
	            sqlite3 "$DATA_DIR/database.sqlite" ".backup '$SAVED/database.sqlite'"
	        else
	            cp -p "$DATA_DIR/database.sqlite" "$SAVED/database.sqlite"
	        fi
	    fi

	    success "Saved Coresmith's settings, backups and database to $SAVED"
	}

	stop_units() {
	    local unit

	    log "Stopping Coresmith's services..."

	    for unit in $UNITS; do
	        if [ "$unit" = coresmith-uninstall.service ]; then
	            continue
	        fi

	        systemctl stop "$unit" >/dev/null 2>&1 || true
	        systemctl disable "$unit" >/dev/null 2>&1 || true
	    done
	}

	forget_this_machine() {
	    local request

	    if [ ! -x "$THIS_MACHINE_HELPER" ] || [ ! -d "$THIS_MACHINE_DIR" ]; then
	        return 0
	    fi

	    rm -f "$THIS_MACHINE_DIR/result.json"
	    request="$(mktemp "$THIS_MACHINE_DIR/.request.XXXXXX")"
	    printf 'uninstall remove\n' >"$request"
	    mv -f "$request" "$THIS_MACHINE_DIR/request"

	    if systemctl start coresmith-this-machine.service >/dev/null 2>&1 && grep -qF '"ok":true' "$THIS_MACHINE_DIR/result.json" 2>/dev/null; then
	        success "Took Coresmith's key and sshd rule off this machine"
	    else
	        warn "Couldn't take Coresmith's key off this machine. Remove the coresmith-this-machine lines from /root/.ssh/authorized_keys and /etc/ssh/sshd_config, and delete /etc/ssh/sshd_config.d/00-coresmith-local.conf."
	    fi
	}

	remove_units() {
	    local unit

	    for unit in $UNITS; do
	        rm -f "$SYSTEMD_DIR/$unit"
	    done

	    for unit in "$SYSTEMD_DIR"/*.service.d/coresmith-selinux.conf "$SYSTEMD_DIR"/*.service.d/coresmith-restart.conf; do
	        if [ -n "$APPS" ] && [ "$unit" = "${CADDY_DROPIN%/*}/coresmith-restart.conf" ]; then
	            continue
	        fi

	        rm -f "$unit"
	        rmdir "${unit%/*}" >/dev/null 2>&1 || true
	    done

	    if [ -z "$APPS" ]; then
	        rm -f "$CADDY_DROPIN" "$APPS_SLICE"
	        rmdir "${CADDY_DROPIN%/*}" >/dev/null 2>&1 || true
	    fi

	    systemctl daemon-reload >/dev/null 2>&1 || true
	    success "Removed Coresmith's services"
	}

	take_coresmith_out_of_caddy() {
	    local socket="$CADDY_ADMIN_DIR/admin.sock" policies id path

	    if ! grep -qsF -- "--config /etc/caddy/caddy-config.json" "$CADDY_DROPIN"; then
	        return 0
	    fi

	    policies="$(curl -fsS --max-time 30 --unix-socket "$socket" http://localhost/config/apps/tls/automation/policies 2>/dev/null || true)"

	    for id in coresmith-site coresmith-any $(printf '%s' "$policies" | grep -oE '"@id":"coresmith-[a-z]+-tls(-[0-9]+)?"' | cut -d'"' -f4 || true); do
	        curl -fsS --max-time 30 --unix-socket "$socket" -X DELETE "http://localhost/id/$id" >/dev/null 2>&1 || true
	    done

	    for path in apps/http/servers/coresmith-internal apps/tls/automation/on_demand logging/logs/coresmith; do
	        curl -fsS --max-time 30 --unix-socket "$socket" -X DELETE "http://localhost/config/$path" >/dev/null 2>&1 || true
	    done

	    if [ -x "$CADDY_PERSIST" ] && "$CADDY_PERSIST"; then
	        success "Took Coresmith's routes out of Caddy, which keeps serving the apps"
	    else
	        warn "Took Coresmith's routes out of Caddy, but couldn't save its config. Run curl --unix-socket ${socket} http://localhost/config/ > ${CADDY_CONFIG} so a restart keeps it."
	    fi
	}

	remove_caddy_site() {
	    if [ -n "$APPS" ]; then
	        take_coresmith_out_of_caddy
	    fi

	    rm -rf "$PANEL_SITE_DIR"
	    rm -f "$LEGACY_PANEL_SITE"

	    if [ -z "$APPS" ]; then
	        rm -f "$CADDY_CONFIG"
	    fi

	    if [ -f "$CADDYFILE" ] && { grep -qF "import $PANEL_SITE_DIR/" "$CADDYFILE" || grep -qF "import $LEGACY_PANEL_SITE" "$CADDYFILE"; }; then
	        if [ -n "$SAVED" ]; then
	            cp -p "$CADDYFILE" "$SAVED/Caddyfile"
	        fi

	        if [ -n "$APPS" ]; then
	            printf '{\n    admin unix/%s/admin.sock|0222\n}\n' "$CADDY_ADMIN_DIR" >"$CADDYFILE"
	        else
	            printf '{\n    admin localhost:2019\n}\n' >"$CADDYFILE"
	        fi
	    fi

	    if [ -n "$APPS" ]; then
	        systemctl restart caddy >/dev/null 2>&1 || warn "Caddy didn't restart. Run systemctl restart caddy so the apps' sites load."
	    else
	        systemctl reload caddy >/dev/null 2>&1 || systemctl restart caddy >/dev/null 2>&1 || true
	        rm -f "$CADDY_ADMIN_TMPFILES" "$PHP_TMPFILES"
	        rm -rf "$CADDY_ADMIN_DIR"
	    fi

	    success "Removed Coresmith's Caddy site"
	}

	remove_fpm_pool() {
	    local pool service version

	    for pool in $FPM_POOLS; do
	        if [ ! -f "$pool/$FPM_POOL" ]; then
	            continue
	        fi

	        rm -f "${pool:?}/$FPM_POOL"
	        service="php-fpm"

	        case "$pool" in
	        */php/[0-9]*/fpm/pool.d)
	            version="${pool%/fpm/pool.d}"
	            service="php${version##*/}-fpm"
	            ;;
	        esac

	        systemctl restart "$service" >/dev/null 2>&1 || warn "Couldn't restart ${service}. Restart it so Coresmith's pool stops."
	        success "Removed Coresmith's PHP-FPM pool"
	    done
	}

	remove_fail2ban() {
	    if [ ! -f "$FAIL2BAN_JAIL" ] && [ ! -f "$FAIL2BAN_FILTER" ]; then
	        return 0
	    fi

	    rm -f "$FAIL2BAN_JAIL" "$FAIL2BAN_FILTER"
	    systemctl restart fail2ban >/dev/null 2>&1 || true
	    success "Removed Coresmith's fail2ban jail"
	}

	forget_safe_directories() {
	    local value repository="${REPOSITORY:-$DEFAULT_REPOSITORY}"

	    if ! command -v git >/dev/null 2>&1; then
	        return 0
	    fi

	    for value in "$repository" "$repository/.git" "$CORESMITH_ROOT/app"; do
	        git config --system --fixed-value --unset-all safe.directory "$value" >/dev/null 2>&1 || true
	    done
	}

	remove_files() {
	    local file

	    rm -rf "${CORESMITH_ROOT:?}" "${DATA_DIR:?}" "${THIS_MACHINE_DIR:?}" "${UNINSTALL_DIR:?}" "${ANSWER_DIR:?}"
	    rm -f "$THIS_MACHINE_HELPER" "$UNINSTALL_HELPER" "$CADDY_PERSIST" "$NEEDRESTART_CONF"
	    rmdir "${THIS_MACHINE_HELPER%/*}" >/dev/null 2>&1 || true

	    for file in $LOGS; do
	        rm -f "$file"
	    done

	    if [ -n "$APPS" ]; then
	        warn "Apps are still deployed on this machine under ${APPS_DIR}/apps (${APPS}). They are left running; remove them yourself if you no longer need them."
	    else
	        rm -rf "${APPS_DIR:?}" "${CONFIG_DIR:?}"
	    fi

	    success "Removed Coresmith's files"
	}

	remove_user() {
	    local reason

	    if [ -n "$APPS" ] || ! id coresmith >/dev/null 2>&1; then
	        return 0
	    fi

	    if reason="$(userdel coresmith 2>&1)"; then
	        success "Removed the coresmith user"
	    else
	        warn "Couldn't remove the coresmith user: ${reason}."
	    fi
	}

	summary() {
	    printf '\n'
	    success "Coresmith is removed from this server."

	    if [ -n "$SAVED" ]; then
	        printf '  A copy of its .env, backups and database is in %s.\n' "$SAVED"
	    fi

	    case "$DB_CONNECTION" in
	    pgsql) printf '  Its PostgreSQL database %s is still on its database server. Drop it if you no longer need it.\n' "$DB_DATABASE" ;;
	    mysql) printf '  Its MySQL database %s is still on its database server. Drop it if you no longer need it.\n' "$DB_DATABASE" ;;
	    esac

	    if [ -n "$APPS" ]; then
	        printf '  Kept for the apps still deployed here: %s, %s, %s, %s, %s and the coresmith user.\n' "$APPS_DIR" "$CONFIG_DIR" "$CADDY_CONFIG" "$CADDY_DROPIN" "$APPS_SLICE"
	    fi

	    printf '  Caddy, Redis, PHP, Node.js, Bun, Composer and any database server are still installed, as other software may use them.\n'
	    printf '  Firewall rules for SSH, 80 and 443 are unchanged.\n'
	    if [ -z "$RELEASE_OUTPUT" ]; then
	        printf "  Servers Coresmith managed keep running. Its public key stays in their authorized_keys until you remove it.\n"
	    else
	        printf '  Servers Coresmith managed keep running. %s\n' "$(printf '%s\n' "$RELEASE_OUTPUT" | tail -n 1)"
	        printf '%s\n' "$RELEASE_OUTPUT" | grep "^Couldn't reach " | sed 's/^/  /' || true
	    fi
	}

	main() {
	    parse_args "$@"
	    require_root
	    cd /

	    if [ -n "$REQUEST" ]; then
	        take_request
	    fi

	    read_install
	    confirm
	    progress saving
	    save_copy
	    progress releasing
	    release_servers
	    progress stopping
	    stop_units
	    forget_this_machine
	    progress removing
	    remove_units
	    remove_caddy_site
	    remove_fpm_pool
	    remove_fail2ban
	    forget_safe_directories
	    remove_files
	    remove_user
	    summary
	}

	main "$@"
	UNINSTALLER
    chown root:root "$tmp"
    chmod 0755 "$tmp"
    mv -f "$tmp" "$UNINSTALL_HELPER"
}

create_apps_slice() {
    local total apps reserve=1024 limit=MemoryMax

    total="$(free -m | awk '/^Mem:/ {print $2}')"

    if [ "$DB_DRIVER" != "sqlite" ]; then
        case "$DB_HOST" in
        127.0.0.1 | localhost | ::1) reserve=$((reserve + 512)) ;;
        esac
    fi

    apps=$((total - reserve))
    [ "$apps" -ge $((total / 2)) ] || apps=$((total / 2))
    [ "$(systemctl --version | awk 'NR == 1 {print $2}')" -ge 231 ] || limit=MemoryLimit

    cat >"$APPS_SLICE" <<UNIT
[Unit]
Description=Apps Coresmith deploys on the machine it runs on

[Slice]
${limit}=${apps}M
UNIT
}

install_this_machine_helper() {
    local tmp

    refuse_link "${THIS_MACHINE_HELPER%/*}" "$THIS_MACHINE_HELPER" "$THIS_MACHINE_DIR"
    mkdir -p "${THIS_MACHINE_HELPER%/*}" "$THIS_MACHINE_DIR"
    chown root:root "${THIS_MACHINE_HELPER%/*}"
    chmod 0755 "${THIS_MACHINE_HELPER%/*}"
    chown root:coresmith "$THIS_MACHINE_DIR"
    chmod 1770 "$THIS_MACHINE_DIR"
    [ -d /root/.ssh ] || install -d -m 0700 /root/.ssh

    tmp="$(mktemp "${THIS_MACHINE_HELPER}.XXXXXX")"
    cat >"$tmp" <<'HELPER'
#!/bin/bash
set -euo pipefail
umask 077

readonly EXCHANGE=/var/lib/coresmith-this-machine
readonly KEYS=/root/.ssh/authorized_keys
readonly SSHD_CONFIG=/etc/ssh/sshd_config
readonly DROP_IN=/etc/ssh/sshd_config.d/00-coresmith-local.conf
readonly MOVE_DROP_IN=/etc/ssh/sshd_config.d/00-coresmith-move.conf
readonly BEGIN='# coresmith-this-machine begin'
readonly END='# coresmith-this-machine end'
readonly KEY_LIMITS='no-agent-forwarding,no-port-forwarding,no-X11-forwarding'
readonly KEY_OPTIONS="from=\"127.0.0.1,::1\",${KEY_LIMITS}"
readonly KEY_PATTERN='^ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI[A-Za-z0-9+/]{43}$'
readonly IPV4='^((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])$'
readonly IPV6='^[0-9A-Fa-f]{0,4}(:[0-9A-Fa-f]{0,4}){2,7}$'
readonly NO_KEY="Coresmith's key isn't on this machine, so there's nothing to hand over. Add this machine as a server again, then try again."
readonly TAKEN_OVER="Coresmith Cloud has already taken this machine over, so the move can't be cancelled. Remove Coresmith from it instead."
readonly REQUEST='^([A-Za-z0-9]{1,64}) (add (ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI[A-Za-z0-9+/]{43})|remove|handover ([0-9A-Fa-f.:,]+)|keep)$'
readonly REQUEST_ID='^([A-Za-z0-9]{1,64}) '
readonly FINGERPRINT='^SHA256:[A-Za-z0-9+/]{43}$'
readonly KEY_KIND='^[A-Z0-9-]{1,16}$'
readonly REFUSED="The request wasn't one Coresmith's helper accepts, so nothing changed."
readonly UNEXPECTED="Coresmith's helper stopped before it finished, so the old settings are back. See journalctl -u coresmith-this-machine."

ID=''
WORK=''
ANSWERED=''
EFFECTIVE=''
PORT=''

answer() {
    local tmp

    tmp="$(mktemp "$EXCHANGE/.result.XXXXXX")"
    printf '{"id":"%s",%s}\n' "$ID" "$1" >"$tmp"
    chgrp coresmith "$tmp"
    chmod 0640 "$tmp"
    mv -f -- "$tmp" "$EXCHANGE/result.json"
    ANSWERED=1
}

copy_out() {
    if [ -e "$1" ]; then
        cp -p -- "$1" "$WORK/$2"
    else
        : >"$WORK/$2.absent"
    fi
}

copy_back() {
    if [ -e "$WORK/$2" ]; then
        cp -p -- "$WORK/$2" "$1"
    elif [ -e "$WORK/$2.absent" ]; then
        rm -f -- "$1"
    fi
}

save() {
    WORK="$(mktemp -d)"
    copy_out "$KEYS" keys
    copy_out "$SSHD_CONFIG" sshd_config
    copy_out "$DROP_IN" drop_in
    copy_out "$MOVE_DROP_IN" move_drop_in
}

restore() {
    [ -n "$WORK" ] || return 0
    copy_back "$KEYS" keys
    copy_back "$SSHD_CONFIG" sshd_config
    copy_back "$DROP_IN" drop_in
    copy_back "$MOVE_DROP_IN" move_drop_in
}

fail() {
    restore
    answer "\"ok\":false,\"error\":\"$1\""
    exit 1
}

finish() {
    local status=$?

    if [ "$status" -ne 0 ] && [ -z "$ANSWERED" ]; then
        restore || true
        answer "\"ok\":false,\"error\":\"$UNEXPECTED\"" || true
    fi

    [ -z "$WORK" ] || rm -rf -- "$WORK"
}

strip() {
    awk -v start="$BEGIN" -v stop="$END" '$0 == start { printf "%s", held; held = ""; inside = 1; next } $0 == stop { held = ""; inside = 0; next } inside { held = held $0 ORS; next } { print } END { printf "%s", held }' "$1"
}

has_block() {
    [ -f "$1" ] && grep -qxF "$BEGIN" "$1"
}

reads_drop_ins() {
    grep -Eqi '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\.d/\*\.conf([[:space:]]|$)' "$SSHD_CONFIG"
}

rule() {
    printf '%s\n' 'Match User root Address 127.0.0.1,::1' '    PermitRootLogin prohibit-password' '    AllowUsers root' '    AllowGroups root' 'Match all'
}

lists() {
    awk -v key="$1" '$1 == key { found = 1 } END { exit !found }' <<<"$EFFECTIVE"
}

names_root() {
    local pattern

    while read -r pattern; do
        # shellcheck disable=SC2053
        [[ root == ${pattern%%@*} ]] && return 0
    done < <(awk -v key="$1" '$1 == key { print $2 }' <<<"$EFFECTIVE")

    return 1
}

write_keys() {
    local tmp

    tmp="$(mktemp "$KEYS.XXXXXX")"
    cat -- "$1" >"$tmp"
    chmod 0600 "$tmp"
    mv -f -- "$tmp" "$KEYS"
}

write_config() {
    cat -- "$1" >"$SSHD_CONFIG"
}

reload_sshd() {
    local unit

    for unit in sshd ssh; do
        if systemctl is-active --quiet "$unit"; then
            systemctl reload "$unit"
            return 0
        fi
    done
}

check_sshd() {
    sshd -t >/dev/null 2>&1 || fail 'sshd refused the new settings, so the old ones are back. Run sshd -t to see why.'
    EFFECTIVE="$(sshd -T -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null)" || fail "sshd didn't report its settings, so the old ones are back. Run sshd -T to see why."

    case "$(awk '$1 == "permitrootlogin" { print $2; exit }' <<<"$EFFECTIVE")" in
    prohibit-password | without-password | yes) ;;
    *) fail 'sshd still turns root away from this machine, so the old settings are back. Check PermitRootLogin in /etc/ssh/sshd_config.' ;;
    esac

    if lists allowusers && ! names_root allowusers; then
        fail "sshd's AllowUsers still leaves root out on this machine, so the old settings are back. Check AllowUsers in /etc/ssh/sshd_config and the files it includes."
    fi

    if lists allowgroups && ! names_root allowgroups; then
        fail "sshd's AllowGroups still leaves root out on this machine, so the old settings are back. Check AllowGroups in /etc/ssh/sshd_config and the files it includes."
    fi

    if names_root denyusers; then
        fail "sshd's DenyUsers turns root away, so the old settings are back. Take root out of DenyUsers in /etc/ssh/sshd_config or the files it includes, then try again."
    fi

    if names_root denygroups; then
        fail "sshd's DenyGroups turns root's group away, so the old settings are back. Take root out of DenyGroups in /etc/ssh/sshd_config or the files it includes, then try again."
    fi

    PORT="$(awk '$1 == "listenaddress" && $2 ~ /^(0\.0\.0\.0|127\.0\.0\.1):[0-9]+$/ { sub(/^.*:/, "", $2); print $2; exit }' <<<"$EFFECTIVE")"
    [ -n "$PORT" ] || fail "sshd doesn't listen on 127.0.0.1, so Coresmith can't reach it from this machine and the old settings are back. Check ListenAddress in /etc/ssh/sshd_config."
}

host_keys() {
    local path line fingerprint kind separator=''

    printf '{'
    while read -r path; do
        line="$(ssh-keygen -l -E sha256 -f "$path" 2>/dev/null)" || continue
        fingerprint="$(awk '{ print $2 }' <<<"$line")"
        kind="$(awk '{ print $NF }' <<<"$line" | tr -d '()')"
        [[ "$fingerprint" =~ $FINGERPRINT && "$kind" =~ $KEY_KIND ]] || continue
        printf '%s"%s":"%s"' "$separator" "$kind" "$fingerprint"
        separator=','
    done < <(awk '$1 == "hostkey" { print $2 }' <<<"$EFFECTIVE")
    printf '}'
}

add() {
    local keys

    save
    {
        [ ! -f "$KEYS" ] || strip "$KEYS"
        printf '%s\n%s %s coresmith-this-machine\n%s\n' "$BEGIN" "$KEY_OPTIONS" "$1" "$END"
    } >"$WORK/keys.new"
    write_keys "$WORK/keys.new"

    if reads_drop_ins; then
        mkdir -p -- "${DROP_IN%/*}"
        rule >"$DROP_IN"

        if has_block "$SSHD_CONFIG"; then
            strip "$SSHD_CONFIG" >"$WORK/sshd_config.new"
            write_config "$WORK/sshd_config.new"
        fi
    else
        {
            strip "$SSHD_CONFIG"
            printf '%s\n' "$BEGIN"
            rule
            printf '%s\n' "$END"
        } >"$WORK/sshd_config.new"
        write_config "$WORK/sshd_config.new"
        rm -f -- "$DROP_IN"
    fi

    check_sshd
    keys="$(host_keys)"
    reload_sshd
    answer "\"ok\":true,\"port\":${PORT},\"host_keys\":${keys}"
}

remove() {
    save

    if has_block "$KEYS"; then
        strip "$KEYS" >"$WORK/keys.new"
        write_keys "$WORK/keys.new"
    fi

    rm -f -- "$DROP_IN"

    if has_block "$SSHD_CONFIG"; then
        strip "$SSHD_CONFIG" >"$WORK/sshd_config.new"
        write_config "$WORK/sshd_config.new"
    fi

    sshd -t >/dev/null 2>&1 || fail 'sshd refused the new settings, so the old ones are back. Run sshd -t to see why.'
    reload_sshd
    answer '"ok":true'
}

block_key() {
    awk -v start="$BEGIN" -v stop="$END" '$0 == start { inside = 1; next } $0 == stop { inside = 0; next } inside && $NF == "coresmith-this-machine" { print $2 " " $3; exit }' "$KEYS"
}

move_rule() {
    printf '%s\n' "Match User root Address $1" '    PermitRootLogin prohibit-password' '    AllowUsers root' '    AllowGroups root' 'Match all'
}

root_from() {
    EFFECTIVE="$(sshd -T -C "user=root,host=localhost,addr=$1" 2>/dev/null)" || fail "sshd didn't report its settings, so the old ones are back. Run sshd -T to see why."

    case "$(awk '$1 == "permitrootlogin" { print $2; exit }' <<<"$EFFECTIVE")" in
    prohibit-password | without-password | yes) ;;
    *) fail "sshd still turns root away from $1, so the old settings are back. Check PermitRootLogin in /etc/ssh/sshd_config and the files it includes." ;;
    esac

    if { lists allowusers && ! names_root allowusers; } || { lists allowgroups && ! names_root allowgroups; } || names_root denyusers || names_root denygroups; then
        fail "sshd's allow or deny lists still keep root out from $1, so the old settings are back. Check AllowUsers, AllowGroups, DenyUsers and DenyGroups in /etc/ssh/sshd_config and the files it includes."
    fi
}

handover() {
    local address key
    local -a addresses

    IFS=',' read -r -a addresses <<<"$1"

    if [ "${#addresses[@]}" -lt 1 ] || [ "${#addresses[@]}" -gt 8 ]; then
        fail "$REFUSED"
    fi

    for address in "${addresses[@]}"; do
        [[ "$address" =~ $IPV4 || "$address" =~ $IPV6 ]] || fail "$REFUSED"
    done

    has_block "$KEYS" || fail "$NO_KEY"
    key="$(block_key)"
    [[ "$key" =~ $KEY_PATTERN ]] || fail "$NO_KEY"
    reads_drop_ins || fail "sshd here doesn't read /etc/ssh/sshd_config.d, so Coresmith can't add the rule that lets Coresmith Cloud in. Add Include /etc/ssh/sshd_config.d/*.conf at the top of /etc/ssh/sshd_config, then try again."

    save
    {
        strip "$KEYS"
        printf '%s\nfrom="127.0.0.1,::1,%s",%s %s coresmith-this-machine\n%s\n' "$BEGIN" "$1" "$KEY_LIMITS" "$key" "$END"
    } >"$WORK/keys.new"
    write_keys "$WORK/keys.new"
    mkdir -p -- "${MOVE_DROP_IN%/*}"
    move_rule "$1" >"$MOVE_DROP_IN"

    sshd -t >/dev/null 2>&1 || fail 'sshd refused the new settings, so the old ones are back. Run sshd -t to see why.'

    for address in "${addresses[@]}"; do
        root_from "$address"
    done

    reload_sshd
    answer '"ok":true'
}

keep() {
    local key=''

    if has_block "$KEYS"; then
        key="$(block_key)"
    fi

    if [ -e "$MOVE_DROP_IN" ] && [[ ! "$key" =~ $KEY_PATTERN ]]; then
        fail "$TAKEN_OVER"
    fi

    save

    if [[ "$key" =~ $KEY_PATTERN ]]; then
        {
            strip "$KEYS"
            printf '%s\n%s %s coresmith-this-machine\n%s\n' "$BEGIN" "$KEY_OPTIONS" "$key" "$END"
        } >"$WORK/keys.new"
        write_keys "$WORK/keys.new"
    fi

    rm -f -- "$MOVE_DROP_IN"
    sshd -t >/dev/null 2>&1 || fail 'sshd refused the new settings, so the old ones are back. Run sshd -t to see why.'
    reload_sshd
    answer '"ok":true'
}

handle_request() {
    local request

    [ -e "$EXCHANGE/request" ] || [ -L "$EXCHANGE/request" ] || exit 0

    if [ -L "$EXCHANGE/request" ] || [ ! -f "$EXCHANGE/request" ]; then
        rm -f -- "$EXCHANGE/request"
        fail "$REFUSED"
    fi

    request="$(head -c 513 -- "$EXCHANGE/request" 2>/dev/null)" || exit 0
    rm -f -- "$EXCHANGE/request"

    if [[ "$request" =~ $REQUEST_ID ]]; then
        ID="${BASH_REMATCH[1]}"
    fi

    if [ "${#request}" -gt 512 ] || ! [[ "$request" =~ $REQUEST ]]; then
        fail "$REFUSED"
    fi

    case "${BASH_REMATCH[2]}" in
    remove) remove ;;
    keep) keep ;;
    handover\ *) handover "${BASH_REMATCH[4]}" ;;
    *) add "${BASH_REMATCH[3]}" ;;
    esac
}

trap finish EXIT
handle_request
HELPER
    chown root:root "$tmp"
    chmod 0755 "$tmp"
    mv -f "$tmp" "$THIS_MACHINE_HELPER"

    tmp="$(mktemp "${CADDY_PERSIST}.XXXXXX")"
    cat >"$tmp" <<'PERSIST'
#!/bin/bash
set -euo pipefail
umask 022

readonly CONFIG=/etc/caddy/caddy-config.json
readonly DROP_IN=/etc/systemd/system/caddy.service.d/coresmith.conf
readonly LOCK=/run/lock/coresmith-caddy-config.lock

grep -qsF -- '--config /etc/caddy/caddy-config.json' "$DROP_IN" || exit 0

exec 9>"$LOCK"
flock -w 60 9

staged="$(mktemp "${CONFIG%/*}/.caddy-config.XXXXXX")"
trap 'rm -f "$staged"' EXIT

curl -fsS --max-time 30 --unix-socket /run/caddy-admin/admin.sock http://localhost/config/ >"$staged"
[ "$(head -c 1 "$staged")" = "{" ]
chmod 0644 "$staged"
mv -f "$staged" "$CONFIG"
PERSIST
    chown root:root "$tmp"
    chmod 0755 "$tmp"
    mv -f "$tmp" "$CADDY_PERSIST"
}

caddy_runs_managed_config() {
    grep -qsF -- "--config /etc/caddy/caddy-config.json" "$CADDY_DROP_IN"
}

wait_for_caddy_admin() {
    local _

    for _ in $(seq 1 30); do
        if curl -fsS --max-time 2 --unix-socket "$CADDY_ADMIN_SOCKET" http://localhost/config/ >/dev/null 2>&1; then
            return 0
        fi

        sleep 1
    done

    fatal "Caddy didn't answer on its admin socket after it restarted. See journalctl -u caddy, then run the installer again."
}

secure_logs() {
    local log

    for log in "$HORIZON_LOG" "$REVERB_LOG"; do
        refuse_link "$log"
        touch "$log"
        chown root:coresmith "$log"
        chmod 640 "$log"
    done

    refuse_link "$FPM_ERROR_LOG"
    touch "$FPM_ERROR_LOG"
    chown coresmith:coresmith "$FPM_ERROR_LOG"
    chmod 640 "$FPM_ERROR_LOG"
}

# ── Phase 8: start, harden, finish ───────────────────────────────────────────

configure_firewall() {
    if command -v ufw >/dev/null 2>&1; then
        if grep -q '^Status: active' <<<"$(ufw status 2>/dev/null || true)"; then
            run ufw allow 80/tcp || true
            run ufw allow 443/tcp || true
            run ufw allow 443/udp || true
            success "Firewall (ufw) was already on: opened 80, 443 and UDP 443 for HTTP/3, and left its SSH rules as they were"
        else
            run ufw allow "${SSH_PORT}/tcp" || true
            run ufw allow 80/tcp || true
            run ufw allow 443/tcp || true
            run ufw allow 443/udp || true
            run ufw --force enable || true
            success "Firewall configured (ufw), SSH kept open on ${SSH_PORT}"
        fi
    elif command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
        run firewall-cmd --permanent --add-service=http || true
        run firewall-cmd --permanent --add-service=https || true
        run firewall-cmd --permanent --add-port=443/udp || true
        run firewall-cmd --reload || true
        success "Firewall (firewalld) was already on: opened 80, 443 and UDP 443 for HTTP/3, and left its SSH rules as they were"
    else
        warn "No firewall is running. Before exposing this host, open 80 and 443 over TCP and 443 over UDP for HTTP/3, and keep ${SSH_PORT} open."
    fi
}

configure_fail2ban() {
    command -v fail2ban-client >/dev/null 2>&1 || {
        warn "fail2ban isn't installed, so nothing slows down repeated sign-in attempts."
        return 0
    }

    cat >/etc/fail2ban/filter.d/coresmith-login.conf <<'F2BFILTER'
[Definition]
failregex = "request":\{.*"method":"POST".*"uri":"/login".*"status":(401|422).*"client_ip":"<HOST>"
F2BFILTER

    cat >/etc/fail2ban/jail.d/coresmith.conf <<'F2BJAIL'
[coresmith-login]
enabled = true
port = http,https
filter = coresmith-login
logpath = /var/log/caddy/coresmith-panel.log
maxretry = 5
bantime = 3600
findtime = 600
F2BJAIL

    run systemctl enable --now fail2ban || true
    run systemctl restart fail2ban || true
    success "fail2ban is watching Coresmith sign-ins"
}

wait_for_service() {
    local service="$1" previous="${2:-}" waited=0

    until { systemctl is-active --quiet "$service" && [ "$(systemctl show -p MainPID --value "$service")" != "$previous" ]; } || [ "$waited" -ge 60 ]; do
        sleep 1
        waited=$((waited + 1))
    done

    if ! systemctl is-active --quiet "$service"; then
        error "$service did not start. Inspect it with: journalctl -u $service -n 50"
        return 1
    fi

    if [ -n "$previous" ] && [ "$(systemctl show -p MainPID --value "$service")" = "$previous" ]; then
        log "$service is finishing its current jobs and moves to the new version once they are done"
    else
        success "$service is running"
    fi
}

move_to_domain() {
    local output="" moved=false

    log "Moving Coresmith to ${TARGET_DOMAIN}. This can take a few minutes while its certificate is issued..."

    if output="$(cd "$INSTALL_DIR" && sudo -u coresmith php artisan coresmith:address-request "$TARGET_DOMAIN" --wait 2>&1)"; then
        moved=true
    fi

    ADDRESS_LINES="$(printf '%s\n' "$output" | grep -vE '^(Switching to |Coresmith now answers on )' || true)"

    if $moved; then
        PANEL_HOST="$TARGET_DOMAIN"
        PANEL_URL="https://${PANEL_HOST}"
        success "Coresmith now answers on ${PANEL_HOST}"
    else
        [ -n "$ADDRESS_LINES" ] || ADDRESS_LINES="Coresmith couldn't move to ${TARGET_DOMAIN}, and didn't say why."
        warn "Coresmith stays on ${PANEL_HOST} for now. The summary below says why."
    fi
}

link_loads() {
    if is_ip_address "$1"; then
        curl -fsk -o /dev/null --max-time 10 "https://${1}/up"
    else
        curl -fsk -o /dev/null --max-time 10 --resolve "${1}:443:127.0.0.1" "https://${1}/up"
    fi
}

finalize() {
    log "Phase 8/8: starting services..."

    redis_service enable --now || true
    local fpm_service

    for fpm_service in "php${PHP_VERSION}-fpm" php-fpm; do
        if run systemctl restart "$fpm_service"; then
            run systemctl enable "$fpm_service" || true
            break
        fi
    done

    run systemctl enable caddy
    run systemctl restart caddy

    if caddy_runs_managed_config; then
        wait_for_caddy_admin
        run sudo -u coresmith php "$INSTALL_DIR/artisan" coresmith:caddy-sync
        run "$CADDY_PERSIST"
    fi
    run systemctl enable coresmith-horizon coresmith-reverb

    local horizon_pid=""

    if systemctl is-active --quiet coresmith-horizon; then
        horizon_pid="$(systemctl show -p MainPID --value coresmith-horizon)"
        run sudo -u coresmith php "$INSTALL_DIR/artisan" horizon:terminate
    else
        run systemctl start coresmith-horizon
    fi

    run systemctl restart coresmith-reverb
    run systemctl enable --now coresmith-scheduler.timer
    run systemctl enable --now coresmith-update.path
    run systemctl enable --now coresmith-address.path
    run systemctl enable --now coresmith-this-machine.path
    run systemctl enable --now coresmith-uninstall.path

    configure_firewall
    configure_fail2ban

    local healthy=true
    wait_for_service caddy || healthy=false
    wait_for_service coresmith-horizon "$horizon_pid" || healthy=false
    wait_for_service coresmith-reverb || healthy=false

    if $healthy; then
        prune_releases
        run sudo -u coresmith php "$INSTALL_DIR/artisan" coresmith:site-refresh || warn "Coresmith couldn't refresh its Caddy site. See why with: cd ${INSTALL_DIR} && sudo -u coresmith php artisan coresmith:site-refresh"
    fi

    if [ -n "$TARGET_DOMAIN" ]; then
        if $healthy; then
            move_to_domain
        else
            ADDRESS_LINES="Some of Coresmith's services didn't start, so it didn't move to ${TARGET_DOMAIN}."
        fi
    fi

    local setup_link="" setup_output="" already_set_up=false

    refuse_link "$SETUP_TOKEN_FILE"
    install -o coresmith -g coresmith -m 600 /dev/null "$SETUP_TOKEN_FILE"
    setup_output="$(cd "$INSTALL_DIR" && sudo -u coresmith php artisan coresmith:setup-token --force 2>&1)" || true

    if grep -q 'already has an account' <<<"$setup_output"; then
        already_set_up=true
        rm -f "$SETUP_TOKEN_FILE"
    else
        setup_link="$(setup_link_from "$setup_output")"

        if [ -z "$setup_link" ]; then
            printf '%s\n' "$setup_output" >>"$LOG_FILE"
            warn "Coresmith could not issue the link that creates the owner account. Run this on the server, then open the link it prints:"
            warn "  cd ${INSTALL_DIR} && sudo -u coresmith php artisan coresmith:setup-token --force"
        fi
    fi

    print_summary "$setup_link" "$healthy" "$already_set_up"
}

setup_link_from() {
    printf '%s\n' "$1" | tail -n 1 | grep -E '^https?://[^[:space:]/?#]+/install\?token=[A-Za-z0-9]{64}$' || true
}

print_wrapped() {
    printf '%s\n' "$1" | fold -s -w 72 | sed -e 's/[[:space:]]*$//' -e 's/^/  /'
    printf '\n'
}

print_summary() {
    local setup_link="$1" healthy="$2" already_set_up="${3:-false}" loads=false note
    local colour="$YELLOW" title="   Coresmith is installed, but isn't answering    "

    if [ "$healthy" = "true" ] && link_loads "$PANEL_HOST"; then
        loads=true colour="$GREEN" title="       Coresmith is installed and answering       "
    fi

    printf '\n%s%s╔══════════════════════════════════════════════════╗%s\n' "$BOLD" "$colour" "$NC"
    printf '%s%s║%s║%s\n' "$BOLD" "$colour" "$title" "$NC"
    printf '%s%s╚══════════════════════════════════════════════════╝%s\n\n' "$BOLD" "$colour" "$NC"

    printf '  %sAddress:%s      %s\n' "$BOLD" "$NC" "$PANEL_URL"
    printf '  %sDatabase:%s     %s\n' "$BOLD" "$NC" "$DB_DRIVER"
    printf '  %sInstalled in:%s %s\n' "$BOLD" "$NC" "$RELEASE_DIR"
    printf '  %sData in:%s      %s\n\n' "$BOLD" "$NC" "$DATA_DIR"

    if [ -n "$setup_link" ]; then
        printf '  %s%s⚠  Finish setup now:%s\n\n' "$BOLD" "$YELLOW" "$NC"
        printf '  %s%s%s\n\n' "$BOLD" "$setup_link" "$NC"
        printf '  %sThis link works once. Coresmith clears it from the server%s\n' "$YELLOW" "$NC"
        printf '  %sas soon as the owner account exists.%s\n\n' "$YELLOW" "$NC"
    elif [ "$already_set_up" = "true" ]; then
        printf '  Coresmith is already set up. Sign in at %s%s%s\n\n' "$BOLD" "$PANEL_URL" "$NC"
    fi

    if caddy_signs_itself "$PANEL_HOST"; then
        print_wrapped "Your browser will warn about the certificate at ${PANEL_URL}, because Caddy signs it itself. Continue past the warning to open Coresmith."
    fi

    note="$(cloud_note)"
    [ -z "$note" ] || print_wrapped "$note"

    if [ -n "$TARGET_DOMAIN" ] && [ "$PANEL_HOST" != "$TARGET_DOMAIN" ]; then
        printf "  %s%s⚠  Coresmith isn't on %s yet:%s\n\n" "$BOLD" "$YELLOW" "$TARGET_DOMAIN" "$NC"
        print_wrapped "$ADDRESS_LINES"
        print_wrapped "Once that is fixed, move Coresmith to ${TARGET_DOMAIN} in Settings, General."
    elif [ -n "$ADDRESS_LINES" ]; then
        print_wrapped "$ADDRESS_LINES"
    fi

    printf '  %sManaging this instance:%s\n' "$CYAN" "$NC"
    printf '    Status:  systemctl status caddy coresmith-horizon coresmith-reverb\n'
    printf '    Logs:    tail -f %s\n' "$HORIZON_LOG"
    printf '    Health:  cd %s && sudo -u coresmith php artisan coresmith:health\n' "$INSTALL_DIR"
    printf '    Update:  cd %s && sudo -u coresmith php artisan coresmith:update\n\n' "$INSTALL_DIR"

    if [ "$healthy" != "true" ]; then
        warn "Some services didn't start, so Coresmith may not answer until they do."
    elif ! $loads; then
        warn "${PANEL_URL} didn't load from this server. Check Caddy's log with journalctl -u caddy -n 50."
    fi
}

# ── Main ─────────────────────────────────────────────────────────────────────

main() {
    parse_args "$@"
    preflight
    refuse_linked_layout
    adopt_legacy_layout
    adopt_existing_install
    interactive_prompts
    choose_address
    ensure_database_password

    mkdir -p "$(dirname "$LOG_FILE")"
    touch "$LOG_FILE"
    chmod 600 "$LOG_FILE"
    exec > >(tee -a "$LOG_FILE") 2>&1
    trap on_failure ERR

    install_system_packages
    install_caddy
    create_user_and_dirs
    install_coresmith_app
    configure_environment
    configure_caddy
    create_systemd_services
    finalize
}

main "$@"
