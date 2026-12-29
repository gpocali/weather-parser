#!/bin/sh
set -e

# Temporary Migration Script: Convert legacy script-based weather-parser to Docker + HTTPS

if [ "$(id -u)" -ne 0 ]; then
    echo "Error: Please run this migration script as root (or using sudo)." >&2
    exit 1
fi

CONFIG_PATH="/opt/weather-parser.conf"
LEGACY_CONFIG_PATH="/etc/weather-parser.conf"
BACKUP_PATH="/opt/weather-parser.conf.pre-docker.bak"
SSL_CERT_DIR="/opt/weather-parser/certs"
LEGACY_BIN="/usr/libexec/weather-parser.php"
REPO_DIR="/etc/weather-parser"
DEFAULT_GIT_REPO="https://github.com/gpocali/weather-parser.git"

echo "======================================================"
echo "Weather Parser Migration: Script -> Docker with HTTPS"
echo "======================================================"

# 1. Pre-flight & Config Preservation
echo "==> Step 1: Locating and preserving existing configuration..."
if [ ! -f "$CONFIG_PATH" ] && [ -f "$LEGACY_CONFIG_PATH" ]; then
    echo "Found legacy config at $LEGACY_CONFIG_PATH; migrating to $CONFIG_PATH..."
    cp "$LEGACY_CONFIG_PATH" "$CONFIG_PATH"
    mv "$LEGACY_CONFIG_PATH" "${LEGACY_CONFIG_PATH}.migrated.bak"
fi

if [ -f "$CONFIG_PATH" ]; then
    echo "Backing up existing configuration to $BACKUP_PATH..."
    cp "$CONFIG_PATH" "$BACKUP_PATH"
    chmod 600 "$BACKUP_PATH"

    if [ -s "$CONFIG_PATH" ] && [ -n "$(tail -c 1 "$CONFIG_PATH")" ]; then
        printf '\n' >> "$CONFIG_PATH"
    fi

    if ! grep -q '^HTTPS_PORT=' "$CONFIG_PATH"; then
        echo 'HTTPS_PORT="8443"' >> "$CONFIG_PATH"
    fi
    if ! grep -q '^SSL_CERT_DIR=' "$CONFIG_PATH"; then
        echo "SSL_CERT_DIR=\"$SSL_CERT_DIR\"" >> "$CONFIG_PATH"
    fi

    . "$CONFIG_PATH"

    if command -v lbu >/dev/null 2>&1; then
        lbu include "$CONFIG_PATH"
        lbu include "$BACKUP_PATH"
    fi
else
    echo "Warning: No existing configuration found at $CONFIG_PATH or $LEGACY_CONFIG_PATH."
    echo "A default configuration will be created during installation."
fi

# 2. Teardown of Legacy Script Installation
echo "==> Step 2: Stopping and removing legacy script installation..."
rc-service weather-parser stop 2>/dev/null || true

for pidfile in /var/run/weather-parser.pid /var/run/weather-darkhttpd.pid; do
    if [ -f "$pidfile" ]; then
        start-stop-daemon --stop --pidfile "$pidfile" 2>/dev/null || true
        PID=$(cat "$pidfile" 2>/dev/null || true)
        if [ -n "$PID" ]; then
            kill "$PID" 2>/dev/null || true
        fi
        rm -f "$pidfile"
    fi
done

pkill -f "$LEGACY_BIN" 2>/dev/null || true

if [ -f "$LEGACY_BIN" ]; then
    echo "Removing legacy PHP daemon script ($LEGACY_BIN)..."
    rm -f "$LEGACY_BIN"
fi

if command -v lbu >/dev/null 2>&1; then
    lbu exclude "$LEGACY_BIN" 2>/dev/null || true
fi

rm -f /var/log/weather-parser.log /var/log/weather-web.log

echo "Removing legacy host web/PHP packages now bundled inside Docker..."
apk del darkhttpd php php-simplexml php-openssl php-json 2>/dev/null || true

# 3. Provisioning the New Docker Installation
echo "==> Step 3: Installing Dockerized Weather Parser service..."
SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" 2>/dev/null && pwd || true)

if [ -n "$SCRIPT_DIR" ] && [ -f "$SCRIPT_DIR/setup.sh" ] && [ -f "$SCRIPT_DIR/Dockerfile" ]; then
    sh "$SCRIPT_DIR/setup.sh" --install
else
    if ! command -v git >/dev/null 2>&1; then
        apk update
        apk add git
    fi

    REPO_URL="${GIT_REPO:-$DEFAULT_GIT_REPO}"
    if [ -d "$REPO_DIR/.git" ]; then
        echo "Updating existing repository checkout in $REPO_DIR..."
        cd "$REPO_DIR"
        git fetch origin
        git pull origin main || git pull origin master
    else
        echo "Cloning repository into $REPO_DIR..."
        rm -rf "$REPO_DIR"
        git clone "$REPO_URL" "$REPO_DIR"
    fi

    sh "$REPO_DIR/setup.sh" --install
fi

# 4. Verification & Summary Output
echo "==> Step 4: Verifying migrated Docker service..."
if [ -f "$CONFIG_PATH" ]; then
    . "$CONFIG_PATH"
fi

rc-service weather-parser status

echo ""
echo "======================================================"
echo "Migration Complete!"
echo "------------------------------------------------------"
echo "Preserved Configuration ($CONFIG_PATH):"
echo "  TIMEZONE:     ${TIMEZONE:-US/Eastern}"
echo "  LATITUDE:     ${LATITUDE:-40.7128}"
echo "  LONGITUDE:    ${LONGITUDE:--74.0060}"
echo "  OUTPUT_DIR:   ${OUTPUT_DIR:-/var/www/weather}"
echo "  WEB_PORT:     ${WEB_PORT:-8080} (redirects to HTTPS)"
echo "  HTTPS_PORT:   ${HTTPS_PORT:-8443}"
echo "  SSL_CERT_DIR: ${SSL_CERT_DIR:-/opt/weather-parser/certs}"
echo ""
echo "Config Backup: $BACKUP_PATH"
echo ""
echo "Note: If using a diskless Alpine install, remember to run:"
echo "  lbu commit -d"
echo "======================================================"
