#!/bin/sh
set -e

# Setup/Update/Teardown Engine for Dockerized Weather Parser Service
CONFIG_PATH="/opt/weather-parser.conf"
PERSISTENT_DIR="/opt/weather-parser"
SSL_CERT_DIR="/opt/weather-parser/certs"
INIT_PATH="/etc/init.d/weather-parser"
REPO_SRC_DIR="/etc/weather-parser"
IMAGE_NAME="weather-parser:latest"
CONTAINER_NAME="weather-parser"
CONTAINER_UID=10001
CONTAINER_GID=10001

# Remote Tracking Git Repository
GIT_REPO_URL="https://github.com/gpocali/weather-parser.git"

is_valid_fqdn() {
    case "$1" in
        ""|localhost|localhost.localdomain|*.localhost|*[!A-Za-z0-9.-]*)
            return 1
            ;;
        *.*)
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

detect_host_ip() {
    _ip=""
    if command -v ip >/dev/null 2>&1; then
        _ip=$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1); exit}}')
    fi
    if [ -z "$_ip" ]; then
        _ip=$(hostname -i 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i !~ /^127\./ && $i != "::1") {print $i; exit}}')
    fi
    printf '%s' "$_ip"
}

detect_server_domain() {
    _candidate=""
    _host_ip="$(detect_host_ip)"

    if [ -n "$_host_ip" ]; then
        if command -v getent >/dev/null 2>&1; then
            _candidate=$(getent hosts "$_host_ip" 2>/dev/null | awk '{for(i=2;i<=NF;i++) if($i ~ /\./) {print $i; exit}}' | sed 's/\.$//')
        fi
        if ! is_valid_fqdn "$_candidate" && command -v nslookup >/dev/null 2>&1; then
            _candidate=$(nslookup "$_host_ip" 2>/dev/null | awk -F'name = ' 'NF>1 {print $2; exit}' | awk '{print $1}' | sed 's/\.$//')
        fi
        if is_valid_fqdn "$_candidate"; then
            printf '%s' "$_candidate"
            return 0
        fi
    fi

    _candidate=$(hostname -f 2>/dev/null | sed 's/\.$//' || true)
    if is_valid_fqdn "$_candidate"; then
        printf '%s' "$_candidate"
        return 0
    fi

    _short_host=$(hostname -s 2>/dev/null || hostname 2>/dev/null || true)
    if [ -n "$_short_host" ] && [ "$_short_host" != "localhost" ]; then
        if [ -f /etc/resolv.conf ]; then
            _dns_suffix=$(awk '/^(domain|search)[ \t]+/ {print $2; exit}' /etc/resolv.conf 2>/dev/null | sed 's/\.$//')
            if [ -n "$_dns_suffix" ]; then
                _candidate="${_short_host}.${_dns_suffix}"
                if is_valid_fqdn "$_candidate"; then
                    printf '%s' "$_candidate"
                    return 0
                fi
            fi
        fi
        printf '%s' "$_short_host"
        return 0
    fi

    printf '%s' "localhost"
}

ensure_config() {
    if [ ! -f "$CONFIG_PATH" ]; then
        echo "==> Generating Default Persistent Configuration ($CONFIG_PATH)..."
        cat << EOF > "$CONFIG_PATH"
# Weather Parser Configuration
# PLEASE EDIT THIS FILE TO SET YOUR SPECIFIC LOCATION AND PREFERENCES
TIMEZONE="US/Eastern"
LATITUDE="40.7128"
LONGITUDE="-74.0060"
OUTPUT_DIR="/var/www/weather"
WEB_PORT="8080"
HTTPS_PORT="8443"
SSL_CERT_DIR="$SSL_CERT_DIR"
GIT_REPO="$GIT_REPO_URL"
EOF
    else
        echo "==> Preserving existing persistent configuration at $CONFIG_PATH..."
        if [ -s "$CONFIG_PATH" ] && [ -n "$(tail -c 1 "$CONFIG_PATH")" ]; then
            printf '\n' >> "$CONFIG_PATH"
        fi
        if ! grep -q '^HTTPS_PORT=' "$CONFIG_PATH"; then
            echo 'HTTPS_PORT="8443"' >> "$CONFIG_PATH"
        fi
        if ! grep -q '^SSL_CERT_DIR=' "$CONFIG_PATH"; then
            echo "SSL_CERT_DIR=\"$SSL_CERT_DIR\"" >> "$CONFIG_PATH"
        fi
    fi

    . "$CONFIG_PATH"
    ACTIVE_CERT_DIR="${SSL_CERT_DIR:-/opt/weather-parser/certs}"
    ACTIVE_OUTPUT_DIR="${OUTPUT_DIR:-/var/www/weather}"

    mkdir -p "$ACTIVE_CERT_DIR" "$ACTIVE_OUTPUT_DIR"

    if [ ! -f "$ACTIVE_CERT_DIR/server.pem" ]; then
        RESOLVED_DOMAIN="${SERVER_DOMAIN:-$(detect_server_domain)}"
        RESOLVED_IP="$(detect_host_ip)"
        SAN_ENTRIES="DNS:${RESOLVED_DOMAIN}"
        SHORT_DOMAIN="${RESOLVED_DOMAIN%%.*}"
        if [ -n "$SHORT_DOMAIN" ] && [ "$SHORT_DOMAIN" != "$RESOLVED_DOMAIN" ]; then
            SAN_ENTRIES="${SAN_ENTRIES},DNS:${SHORT_DOMAIN}"
        fi
        if [ "$RESOLVED_DOMAIN" != "localhost" ]; then
            SAN_ENTRIES="${SAN_ENTRIES},DNS:localhost"
        fi
        SAN_ENTRIES="${SAN_ENTRIES},IP:127.0.0.1"
        if [ -n "$RESOLVED_IP" ] && [ "$RESOLVED_IP" != "127.0.0.1" ]; then
            case "$RESOLVED_IP" in
                *.*.*.*|*:*)
                    SAN_ENTRIES="${SAN_ENTRIES},IP:${RESOLVED_IP}"
                    ;;
            esac
        fi
        (
            umask 077
            TMP_KEY="$ACTIVE_CERT_DIR/.server.key.tmp.$$"
            TMP_CERT="$ACTIVE_CERT_DIR/.server.crt.tmp.$$"
            TMP_PEM="$ACTIVE_CERT_DIR/.server.pem.tmp.$$"
            trap 'rm -f "$TMP_KEY" "$TMP_CERT" "$TMP_PEM"' EXIT INT TERM
            echo "==> Generating initial X.509 ECDSA P-256 self-signed TLS PEM for ${RESOLVED_DOMAIN} in $ACTIVE_CERT_DIR..."
            if ! openssl req -x509 -nodes -sha256 -days "${SSL_CERT_DAYS:-365}" \
                -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
                -keyout "$TMP_KEY" \
                -out "$TMP_CERT" \
                -subj "/CN=${RESOLVED_DOMAIN}" \
                -addext "basicConstraints=critical,CA:FALSE" \
                -addext "keyUsage=critical,digitalSignature" \
                -addext "extendedKeyUsage=serverAuth" \
                -addext "subjectAltName=${SAN_ENTRIES}" 2>/dev/null; then
                openssl req -x509 -nodes -sha256 -days "${SSL_CERT_DAYS:-365}" \
                    -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
                    -keyout "$TMP_KEY" \
                    -out "$TMP_CERT" \
                    -subj "/CN=${RESOLVED_DOMAIN}" \
                    -addext "subjectAltName=${SAN_ENTRIES}"
            fi
            cat "$TMP_CERT" "$TMP_KEY" > "$TMP_PEM"
            chmod 600 "$TMP_PEM"
            mv -f "$TMP_PEM" "$ACTIVE_CERT_DIR/server.pem"
            rm -f "$TMP_KEY" "$TMP_CERT"
            trap - EXIT INT TERM
        )
    fi

    # Set least-privilege ownership/permissions matching the non-root container user (UID/GID 10001)
    chown "root:${CONTAINER_GID}" "$CONFIG_PATH" && chmod 640 "$CONFIG_PATH"
    chown -R "${CONTAINER_UID}:${CONTAINER_GID}" "$ACTIVE_CERT_DIR" "$ACTIVE_OUTPUT_DIR"
    chmod 700 "$ACTIVE_CERT_DIR"
    if [ -f "$ACTIVE_CERT_DIR/server.pem" ]; then
        chmod 600 "$ACTIVE_CERT_DIR/server.pem"
    fi

    if command -v lbu >/dev/null 2>&1; then
        echo "==> Configuring Alpine LBU Tracking for persistent storage..."
        lbu include "$CONFIG_PATH"
        lbu include "$PERSISTENT_DIR"
        if [ "$ACTIVE_CERT_DIR" != "$PERSISTENT_DIR/certs" ]; then
            lbu include "$ACTIVE_CERT_DIR"
        fi
    fi
}

setup_motd() {
    echo "==> Setting up login instructions (MOTD)..."
    if grep -q "Weather Parser Service" /etc/motd 2>/dev/null; then
        sed -i '/--- Weather Parser Service Commands ---/,/---------------------------------------/d' /etc/motd
    fi

    {
        echo ""
        echo "--- Weather Parser Service Commands ---"
        echo "Manage: rc-service weather-parser {start|stop|restart|status}"
        echo "Update: rc-service weather-parser update (or setup.sh --update)"
        echo "Config: $CONFIG_PATH"
        echo "Certs:  $ACTIVE_CERT_DIR"
        echo "---------------------------------------"
    } >> /etc/motd

    cat << 'EOF' > /etc/profile.d/weather_motd.sh
#!/bin/sh
if ! grep -q "Weather Parser Service" /etc/motd 2>/dev/null; then
    echo ""
    echo "--- Weather Parser Service Commands ---"
    echo "Manage: rc-service weather-parser {start|stop|restart|status}"
    echo "Update: rc-service weather-parser update (or setup.sh --update)"
    echo "---------------------------------------"
fi
EOF
    chmod +x /etc/profile.d/weather_motd.sh
}

ensure_docker_running() {
    echo "==> Enabling and starting Docker service..."
    rc-update add docker default 2>/dev/null || true
    if ! rc-service docker status >/dev/null 2>&1; then
        rc-service docker start
    fi

    WAIT_COUNT=0
    until docker info >/dev/null 2>&1; do
        WAIT_COUNT=$((WAIT_COUNT + 1))
        if [ "$WAIT_COUNT" -ge 30 ]; then
            echo "Error: Docker daemon did not become ready within 30 seconds." >&2
            exit 1
        fi
        sleep 1
    done
}

install_service() {
    echo "==> Verifying System Prerequisites and Installing Dependencies..."
    apk update
    apk add docker git openssl ca-certificates terminus-font

    ensure_docker_running
    ensure_config

    echo "==> Provisioning Repository Source at $REPO_SRC_DIR..."
    SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" 2>/dev/null && pwd || true)
    if [ -n "$SCRIPT_DIR" ] && [ -f "$SCRIPT_DIR/Dockerfile" ]; then
        if [ "$SCRIPT_DIR" != "$REPO_SRC_DIR" ]; then
            rm -rf "$REPO_SRC_DIR"
            mkdir -p "$REPO_SRC_DIR"
            cp -a "$SCRIPT_DIR"/. "$REPO_SRC_DIR"/
        fi
    else
        rm -rf "$REPO_SRC_DIR"
        git clone "${GIT_REPO:-$GIT_REPO_URL}" "$REPO_SRC_DIR"
    fi

    echo "==> Building Docker Image ($IMAGE_NAME)..."
    docker build --pull -t "$IMAGE_NAME" "$REPO_SRC_DIR"

    echo "==> Registering OpenRC Service ($INIT_PATH)..."
    cp "$REPO_SRC_DIR/weather-parser.init" "$INIT_PATH"
    chmod +x "$INIT_PATH"

    if command -v lbu >/dev/null 2>&1; then
        lbu add "$INIT_PATH"
    fi

    setup_motd

    echo "==> Starting Weather Parser Docker Service..."
    rc-update add weather-parser default
    rc-service weather-parser restart

    . "$CONFIG_PATH"
    DISPLAY_DOMAIN="${SERVER_DOMAIN:-$(detect_server_domain)}"
    echo "------------------------------------------------------"
    echo "Installation Complete!"
    echo "The weather-parser Docker service has been started and enabled on boot."
    echo ""
    echo "Persistent Configuration: $CONFIG_PATH"
    echo "Persistent TLS Certs:     ${SSL_CERT_DIR:-/opt/weather-parser/certs}"
    echo "Generated Output Dir:     ${OUTPUT_DIR:-/var/www/weather}"
    echo "Server Domain (DNS):      ${DISPLAY_DOMAIN}"
    echo ""
    echo "To change your location or ports, edit:"
    echo "  nano $CONFIG_PATH"
    echo "Then run: rc-service weather-parser restart"
    echo ""
    echo "If using a diskless Alpine install, remember to run: lbu commit -d"
    echo "HTTPS Web Interface: https://${DISPLAY_DOMAIN}:${HTTPS_PORT:-8443}"
    echo "HTTP Redirect Port:  http://${DISPLAY_DOMAIN}:${WEB_PORT:-8080} -> HTTPS"
    echo "------------------------------------------------------"
}

update_service() {
    echo "==> Updating Weather Parser Docker Service..."
    ensure_docker_running
    ensure_config

    . "$CONFIG_PATH"
    REPO_URL="${GIT_REPO:-$GIT_REPO_URL}"

    if [ -d "$REPO_SRC_DIR/.git" ]; then
        echo "==> Pulling latest updates in $REPO_SRC_DIR..."
        cd "$REPO_SRC_DIR"
        git fetch origin
        git pull origin main || git pull origin master
    else
        echo "==> Cloning repository into $REPO_SRC_DIR..."
        rm -rf "$REPO_SRC_DIR"
        git clone "$REPO_URL" "$REPO_SRC_DIR"
    fi

    echo "==> Updating OpenRC Init Script ($INIT_PATH)..."
    cp "$REPO_SRC_DIR/weather-parser.init" "$INIT_PATH"
    chmod +x "$INIT_PATH"
    if command -v lbu >/dev/null 2>&1; then
        lbu add "$INIT_PATH"
    fi

    echo "==> Rebuilding Docker Image ($IMAGE_NAME)..."
    docker build --pull -t "$IMAGE_NAME" "$REPO_SRC_DIR"

    echo "==> Restarting Weather Parser Docker Service..."
    rc-service weather-parser restart

    echo "------------------------------------------------------"
    echo "Update Complete!"
    echo "Persistent config and certificates in /opt were preserved."
    echo "If using a diskless Alpine install, remember to run: lbu commit -d"
    echo "------------------------------------------------------"
}

uninstall_service() {
    echo "==> Initializing System Teardown Protocol..."

    if [ -f "$INIT_PATH" ]; then
        echo "Stopping and unregistering OpenRC service..."
        rc-service weather-parser stop 2>/dev/null || true
        rc-update del weather-parser default 2>/dev/null || true
        rm -f "$INIT_PATH"
    fi

    if command -v docker >/dev/null 2>&1; then
        echo "Removing Docker container and image..."
        docker rm -f "$CONTAINER_NAME" 2>/dev/null || true
        docker rmi -f "$IMAGE_NAME" 2>/dev/null || true
    fi

    if [ -f "$CONFIG_PATH" ]; then
        . "$CONFIG_PATH"
        if [ -n "${OUTPUT_DIR:-}" ] && [ -d "$OUTPUT_DIR" ]; then
            _clean_out="${OUTPUT_DIR%/}"
            case "$_clean_out" in
                ""|"/"|"/var"|"/var/www"|"/opt"|"/etc"|"/usr"|"/home"|"/root")
                    echo "Warning: Refusing to remove unsafe OUTPUT_DIR path ($OUTPUT_DIR)." >&2
                    ;;
                *)
                    echo "Removing generated web assets directory ($OUTPUT_DIR)..."
                    rm -rf "$OUTPUT_DIR"
                    ;;
            esac
        fi
    fi

    rm -rf "$REPO_SRC_DIR"

    if command -v lbu >/dev/null 2>&1; then
        lbu exclude "$INIT_PATH" 2>/dev/null || true
    fi

    echo "==> Cleaning up login instructions (MOTD)..."
    if grep -q "Weather Parser Service" /etc/motd 2>/dev/null; then
        sed -i '/--- Weather Parser Service Commands ---/,/---------------------------------------/d' /etc/motd
    fi
    rm -f /etc/profile.d/weather_motd.sh

    echo "------------------------------------------------------"
    echo "Uninstallation Complete!"
    echo "Container, image, init script, and web assets have been removed."
    echo "Persistent config ($CONFIG_PATH) and TLS certs remain intact."
    echo "If using a diskless Alpine install, remember to run: lbu commit -d"
    echo "------------------------------------------------------"
}

case "$1" in
  --install)
    install_service
    ;;
  --update)
    update_service
    ;;
  --uninstall)
    uninstall_service
    ;;
  *)
    echo "Weather Parser Docker Setup Utility"
    echo "Usage: $0 {--install|--update|--uninstall}"
    echo "If running via wget pipe, use: wget -qO- https://raw.githubusercontent.com/gpocali/weather-parser/main/setup.sh | sh -s -- --install"
    exit 1
    ;;
esac
