#!/bin/sh
set -eu

CONFIG_FILE="${WEATHER_CONFIG:-/opt/weather-parser.conf}"
if [ -f "$CONFIG_FILE" ]; then
    . "$CONFIG_FILE"
fi
export WEATHER_CONFIG="$CONFIG_FILE"

TIMEZONE="${TIMEZONE:-US/Eastern}"
OUTPUT_DIR="${OUTPUT_DIR:-/var/www/weather}"
WEB_PORT="${WEB_PORT:-8080}"
HTTPS_PORT="${HTTPS_PORT:-8443}"
CERT_DIR="/etc/weather-parser/certs"
CERT_FILE="${CERT_DIR}/server.crt"
KEY_FILE="${CERT_DIR}/server.key"

# Configure system timezone when available
if [ -f "/usr/share/zoneinfo/${TIMEZONE}" ]; then
    ln -sf "/usr/share/zoneinfo/${TIMEZONE}" /etc/localtime
    echo "${TIMEZONE}" > /etc/timezone
fi

mkdir -p "$OUTPUT_DIR" "$CERT_DIR" /run/nginx /etc/nginx/http.d

# Auto-generate persistent self-signed TLS certificate if missing
if [ ! -f "$CERT_FILE" ] || [ ! -f "$KEY_FILE" ]; then
    echo "Generating self-signed TLS certificate in ${CERT_DIR}..."
    if ! openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
        -keyout "$KEY_FILE" -out "$CERT_FILE" \
        -subj "/CN=weather-parser" \
        -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" 2>/dev/null; then
        openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
            -keyout "$KEY_FILE" -out "$CERT_FILE" \
            -subj "/CN=weather-parser"
    fi
fi

chmod 600 "$KEY_FILE"
chmod 644 "$CERT_FILE"

# Build HTTPS redirect target
if [ "$HTTPS_PORT" = "443" ]; then
    REDIRECT_TARGET="https://\$host\$request_uri"
else
    REDIRECT_TARGET="https://\$host:${HTTPS_PORT}\$request_uri"
fi

# Generate Nginx configuration with HTTP-to-HTTPS redirect and HTTPS server
NGINX_CONF="/etc/nginx/http.d/default.conf"
: > "$NGINX_CONF"

IPV6_ENABLED=0
if [ -e /proc/net/if_inet6 ]; then
    IPV6_ENABLED=1
fi

if [ -n "$WEB_PORT" ] && [ "$WEB_PORT" != "$HTTPS_PORT" ]; then
    {
        echo "server {"
        echo "    listen ${WEB_PORT};"
        if [ "$IPV6_ENABLED" = "1" ]; then
            echo "    listen [::]:${WEB_PORT};"
        fi
        echo "    server_name _;"
        echo "    return 301 ${REDIRECT_TARGET};"
        echo "}"
        echo ""
    } >> "$NGINX_CONF"
fi

{
    echo "server {"
    echo "    listen ${HTTPS_PORT} ssl;"
    if [ "$IPV6_ENABLED" = "1" ]; then
        echo "    listen [::]:${HTTPS_PORT} ssl;"
    fi
    echo "    server_name _;"
    echo ""
    echo "    ssl_certificate ${CERT_FILE};"
    echo "    ssl_certificate_key ${KEY_FILE};"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    ssl_ciphers HIGH:!aNULL:!MD5;"
    echo ""
    echo "    # Redirect plain HTTP requests sent directly to the HTTPS port"
    echo "    error_page 497 =301 ${REDIRECT_TARGET};"
    echo ""
    echo "    root ${OUTPUT_DIR};"
    echo "    index index.html;"
    echo ""
    echo "    location / {"
    echo "        try_files \$uri \$uri/ =404;"
    echo "        add_header Cache-Control \"no-cache, no-store, must-revalidate\";"
    echo "    }"
    echo "}"
} >> "$NGINX_CONF"

nginx -t

PHP_PID=""
NGINX_PID=""

cleanup() {
    kill -TERM "$PHP_PID" "$NGINX_PID" 2>/dev/null || true
    wait "$PHP_PID" 2>/dev/null || true
    wait "$NGINX_PID" 2>/dev/null || true
    exit 0
}

trap cleanup TERM INT QUIT

php /usr/libexec/weather-parser.php &
PHP_PID=$!

nginx -g "daemon off;" &
NGINX_PID=$!

while kill -0 "$PHP_PID" 2>/dev/null && kill -0 "$NGINX_PID" 2>/dev/null; do
    sleep 2 &
    wait $! 2>/dev/null || true
done

echo "A managed process exited unexpectedly; shutting down container..." >&2
kill -TERM "$PHP_PID" "$NGINX_PID" 2>/dev/null || true
wait "$PHP_PID" 2>/dev/null || true
wait "$NGINX_PID" 2>/dev/null || true
exit 1
