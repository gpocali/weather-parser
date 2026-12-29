#!/bin/sh
set -eu

# Preserve environment overrides before loading the config file
ENV_SERVER_DOMAIN="${SERVER_DOMAIN:-}"
ENV_SERVER_IP="${SERVER_IP:-}"
ENV_SSL_PEM_FILE="${SSL_PEM_FILE:-}"
ENV_SSL_CERT_DAYS="${SSL_CERT_DAYS:-}"
ENV_SSL_RENEW_DAYS="${SSL_RENEW_DAYS:-}"
ENV_SSL_FORCE_REFRESH="${SSL_FORCE_REFRESH:-}"

CONFIG_FILE="${WEATHER_CONFIG:-/opt/weather-parser.conf}"
NL="$(printf '\n.')"
NL="${NL%.}"
CR="$(printf '\r')"

strip_quotes() {
    _sq_val="$1"
    # Trim leading whitespace
    _sq_val="${_sq_val#"${_sq_val%%[! 	]*}"}"
    case "$_sq_val" in
        \"*\")
            _sq_val="${_sq_val#\"}"
            _sq_val="${_sq_val%\"}"
            ;;
        \'*\')
            _sq_val="${_sq_val#\'}"
            _sq_val="${_sq_val%\'}"
            ;;
        *)
            # Strip inline comment and trailing whitespace for unquoted values
            _sq_val="${_sq_val%%#*}"
            _sq_val="${_sq_val%"${_sq_val##*[! 	]}"}"
            ;;
    esac
    printf '%s' "$_sq_val"
}

# Safely parse whitelisted KEY=VALUE entries without sourcing/executing the file
load_config_file() {
    _cfg_path="$1"
    [ -f "$_cfg_path" ] || return 0
    if [ ! -r "$_cfg_path" ]; then
        echo "Error: Configuration file ${_cfg_path} is not readable by UID $(id -u):$(id -g) (expected group GID 10001)." >&2
        exit 1
    fi

    while IFS= read -r _line || [ -n "$_line" ]; do
        _line="${_line%"$CR"}"
        _line="${_line#"${_line%%[! 	]*}"}"
        case "$_line" in
            ""|\#*) continue ;;
            *=*) ;;
            *) continue ;;
        esac

        _key="${_line%%=*}"
        _key="${_key%"${_key##*[! 	]}"}"
        _raw_val="${_line#*=}"
        _val="$(strip_quotes "$_raw_val")"

        case "$_key" in
            TIMEZONE) TIMEZONE="$_val" ;;
            OUTPUT_DIR) OUTPUT_DIR="$_val" ;;
            WEB_PORT) WEB_PORT="$_val" ;;
            HTTPS_PORT) HTTPS_PORT="$_val" ;;
            SERVER_DOMAIN) SERVER_DOMAIN="$_val" ;;
            SERVER_IP) SERVER_IP="$_val" ;;
            SSL_PEM_FILE) SSL_PEM_FILE="$_val" ;;
            SSL_CERT_DAYS) SSL_CERT_DAYS="$_val" ;;
            SSL_RENEW_DAYS) SSL_RENEW_DAYS="$_val" ;;
            SSL_FORCE_REFRESH) SSL_FORCE_REFRESH="$_val" ;;
            *) continue ;;
        esac
    done < "$_cfg_path"
}

is_valid_port() {
    case "$1" in
        ""|*[!0-9]*) return 1 ;;
        *)
            [ "$1" -ge 1 ] && [ "$1" -le 65535 ]
            ;;
    esac
}

is_positive_int() {
    case "$1" in
        ""|*[!0-9]*) return 1 ;;
        *)
            [ "$1" -ge 1 ]
            ;;
    esac
}

is_safe_path() {
    case "$1" in
        ""|*" "*|*"	"*|*"$NL"*|*\;*|*\{*|*\}*|*\"*|*\'*)
            return 1
            ;;
        /*)
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

is_safe_hostname() {
    printf '%s\n' "$1" | grep -Eq '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$'
}

is_safe_ip() {
    case "$1" in
        ""|*[!0-9A-Fa-f.:]*)
            return 1
            ;;
        *.*.*.*|*:*)
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

is_safe_timezone() {
    case "$1" in
        ""|*..*|*[!A-Za-z0-9_/+.-]*)
            return 1
            ;;
        *)
            return 0
            ;;
    esac
}

load_config_file "$CONFIG_FILE"
export WEATHER_CONFIG="$CONFIG_FILE"

TIMEZONE="${TIMEZONE:-US/Eastern}"
OUTPUT_DIR="${OUTPUT_DIR:-/var/www/weather}"
WEB_PORT="${WEB_PORT:-8080}"
HTTPS_PORT="${HTTPS_PORT:-8443}"
CERT_DIR="/etc/weather-parser/certs"

SERVER_DOMAIN="${SERVER_DOMAIN:-$ENV_SERVER_DOMAIN}"
SERVER_IP="${SERVER_IP:-$ENV_SERVER_IP}"
SSL_PEM_FILE="${SSL_PEM_FILE:-$ENV_SSL_PEM_FILE}"
SSL_CERT_DAYS="${SSL_CERT_DAYS:-${ENV_SSL_CERT_DAYS:-365}}"
SSL_RENEW_DAYS="${SSL_RENEW_DAYS:-${ENV_SSL_RENEW_DAYS:-30}}"
SSL_FORCE_REFRESH="${SSL_FORCE_REFRESH:-${ENV_SSL_FORCE_REFRESH:-false}}"

# Validate configuration inputs to prevent Nginx config or OpenSSL argument injection
if ! is_valid_port "$HTTPS_PORT"; then
    echo "Error: Invalid HTTPS_PORT '${HTTPS_PORT}'. Expected an integer between 1 and 65535." >&2
    exit 1
fi

if [ -n "$WEB_PORT" ] && ! is_valid_port "$WEB_PORT"; then
    echo "Error: Invalid WEB_PORT '${WEB_PORT}'. Expected empty or an integer between 1 and 65535." >&2
    exit 1
fi

if ! is_positive_int "$SSL_CERT_DAYS"; then
    echo "Error: Invalid SSL_CERT_DAYS '${SSL_CERT_DAYS}'. Expected a positive integer." >&2
    exit 1
fi

if ! is_positive_int "$SSL_RENEW_DAYS"; then
    echo "Error: Invalid SSL_RENEW_DAYS '${SSL_RENEW_DAYS}'. Expected a positive integer." >&2
    exit 1
fi

if ! is_safe_timezone "$TIMEZONE"; then
    echo "Error: Invalid TIMEZONE '${TIMEZONE}'." >&2
    exit 1
fi

if ! is_safe_path "$OUTPUT_DIR"; then
    echo "Error: Invalid OUTPUT_DIR '${OUTPUT_DIR}'. Expected an absolute path without whitespace or special characters." >&2
    exit 1
fi

if [ -n "$SSL_PEM_FILE" ] && ! is_safe_path "$SSL_PEM_FILE"; then
    echo "Error: Invalid SSL_PEM_FILE '${SSL_PEM_FILE}'. Expected an absolute path without whitespace or special characters." >&2
    exit 1
fi

# Configure timezone via TZ env var (compatible with read-only rootfs and musl/PHP tzdata)
if [ -f "/usr/share/zoneinfo/${TIMEZONE}" ]; then
    export TZ="${TIMEZONE}"
else
    echo "Warning: Timezone '${TIMEZONE}' not found in /usr/share/zoneinfo; defaulting to UTC." >&2
    export TZ="UTC"
fi

# Prepare writable runtime directories under /tmp for read-only rootfs Nginx
mkdir -p /tmp/nginx/conf.d \
         /tmp/nginx/client_body \
         /tmp/nginx/proxy \
         /tmp/nginx/fastcgi \
         /tmp/nginx/uwsgi \
         /tmp/nginx/scgi
chmod 700 /tmp/nginx

if ! mkdir -p "$OUTPUT_DIR" 2>/dev/null || [ ! -w "$OUTPUT_DIR" ]; then
    echo "Error: OUTPUT_DIR (${OUTPUT_DIR}) is not writable by UID $(id -u):$(id -g). Ensure host bind mount is owned by 10001:10001." >&2
    exit 1
fi

is_valid_fqdn() {
    case "$1" in
        ""|localhost|localhost.localdomain|*.localhost|*[!A-Za-z0-9.-]*)
            return 1
            ;;
        *.*)
            is_safe_hostname "$1"
            ;;
        *)
            return 1
            ;;
    esac
}

is_container_id() {
    case "$1" in
        [0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f])
            [ -f /.dockerenv ] && return 0
            ;;
    esac
    return 1
}

detect_server_ip() {
    if [ -n "${SERVER_IP:-}" ] && is_safe_ip "$SERVER_IP"; then
        printf '%s' "$SERVER_IP"
        return 0
    fi
    _ip=""
    if command -v ip >/dev/null 2>&1; then
        _ip=$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1); exit}}' || true)
    fi
    if [ -z "$_ip" ]; then
        _ip=$(hostname -i 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i !~ /^127\./ && $i != "::1") {print $i; exit}}' || true)
    fi
    if is_safe_ip "$_ip"; then
        printf '%s' "$_ip"
    fi
}

detect_server_domain() {
    _candidate=""
    _host_ip="$(detect_server_ip)"

    # 1. Reverse DNS (PTR) lookup of the server IP
    if [ -n "$_host_ip" ]; then
        if command -v getent >/dev/null 2>&1; then
            _candidate=$(getent hosts "$_host_ip" 2>/dev/null | awk '{for(i=2;i<=NF;i++) if($i ~ /\./) {print $i; exit}}' | sed 's/\.$//' || true)
        fi
        if ! is_valid_fqdn "$_candidate" && command -v nslookup >/dev/null 2>&1; then
            _candidate=$(nslookup "$_host_ip" 2>/dev/null | awk -F'name = ' 'NF>1 {print $2; exit}' | awk '{print $1}' | sed 's/\.$//' || true)
        fi
        if is_valid_fqdn "$_candidate"; then
            printf '%s' "$_candidate"
            return 0
        fi
    fi

    # 2. System FQDN via hostname -f
    _candidate=$(hostname -f 2>/dev/null | sed 's/\.$//' || true)
    if is_valid_fqdn "$_candidate"; then
        printf '%s' "$_candidate"
        return 0
    fi

    # 3. Short hostname combined with DNS domain/search suffix from /etc/resolv.conf
    _short_host=$(hostname -s 2>/dev/null || hostname 2>/dev/null || true)
    if [ -n "$_short_host" ] && [ "$_short_host" != "localhost" ] && ! is_container_id "$_short_host"; then
        if [ -f /etc/resolv.conf ]; then
            _dns_suffix=$(awk '/^(domain|search)[ \t]+/ {print $2; exit}' /etc/resolv.conf 2>/dev/null | sed 's/\.$//' || true)
            if [ -n "$_dns_suffix" ]; then
                _candidate="${_short_host}.${_dns_suffix}"
                if is_valid_fqdn "$_candidate"; then
                    printf '%s' "$_candidate"
                    return 0
                fi
            fi
        fi
        if is_safe_hostname "$_short_host"; then
            printf '%s' "$_short_host"
            return 0
        fi
    fi

    printf '%s' "localhost"
}

SERVER_IP="$(detect_server_ip)"
if [ -n "$SERVER_DOMAIN" ]; then
    SERVER_DOMAIN=$(printf '%s' "$SERVER_DOMAIN" | sed 's/\.$//')
    if ! is_safe_hostname "$SERVER_DOMAIN"; then
        echo "Warning: Invalid SERVER_DOMAIN '${SERVER_DOMAIN}'; falling back to localhost." >&2
        SERVER_DOMAIN="localhost"
    fi
else
    SERVER_DOMAIN="$(detect_server_domain)"
fi

# Resolve combined PEM file path (containing both X.509 certificate/chain and private key)
if [ -n "$SSL_PEM_FILE" ]; then
    PEM_FILE="$SSL_PEM_FILE"
else
    PEM_FILE="${CERT_DIR}/server.pem"
fi
PEM_DIR="$(dirname -- "$PEM_FILE")"

if ! mkdir -p "$PEM_DIR" 2>/dev/null; then
    echo "Error: Certificate directory (${PEM_DIR}) cannot be created or accessed by UID $(id -u):$(id -g). Ensure host bind mount is owned by 10001:10001." >&2
    exit 1
fi

if [ -f "$PEM_FILE" ] && [ ! -r "$PEM_FILE" ]; then
    echo "Error: Existing TLS PEM (${PEM_FILE}) is not readable by UID $(id -u):$(id -g). Ensure host bind mount files are owned by 10001:10001." >&2
    exit 1
fi

# Validate existing combined PEM file (X.509 certificate, private key match, validity dates, and domain match)
inspect_certificate() {
    php -r '
        $pemFile = $argv[1];
        $expectedDomain = strtolower($argv[2]);
        $renewDays = (int)$argv[3];
        $forceRefresh = in_array(strtolower($argv[4]), ["1", "true", "yes"], true);

        if (!is_file($pemFile)) {
            echo "ACTION=generate\nREASON=missing\n";
            exit(0);
        }

        $pemContent = @file_get_contents($pemFile);
        if (!$pemContent) {
            echo "ACTION=generate\nREASON=unreadable\nBACKUP=1\n";
            exit(0);
        }

        $cert = @openssl_x509_read($pemContent);
        if ($cert === false) {
            echo "ACTION=generate\nREASON=invalid_x509\nBACKUP=1\n";
            exit(0);
        }

        $parsed = @openssl_x509_parse($cert);
        if (!is_array($parsed) || !isset($parsed["validFrom_time_t"], $parsed["validTo_time_t"])) {
            echo "ACTION=generate\nREASON=unparseable_x509\nBACKUP=1\n";
            exit(0);
        }

        $key = @openssl_pkey_get_private($pemContent);
        if ($key === false) {
            echo "ACTION=generate\nREASON=invalid_key\nBACKUP=1\n";
            exit(0);
        }

        if (!@openssl_x509_check_private_key($cert, $key)) {
            echo "ACTION=generate\nREASON=key_mismatch\nBACKUP=1\n";
            exit(0);
        }

        $now = time();
        $validFrom = (int)$parsed["validFrom_time_t"];
        $validTo = (int)$parsed["validTo_time_t"];
        $isSelfSigned = (($parsed["subject"] ?? null) === ($parsed["issuer"] ?? null));

        $sanRaw = $parsed["extensions"]["subjectAltName"] ?? "";
        $dnsNames = [];
        if ($sanRaw !== "") {
            foreach (explode(",", $sanRaw) as $entry) {
                $entry = trim($entry);
                if (stripos($entry, "DNS:") === 0) {
                    $dnsNames[] = strtolower(trim(substr($entry, 4)));
                }
            }
        }
        $cn = strtolower((string)($parsed["subject"]["CN"] ?? ""));
        $primaryName = $dnsNames[0] ?? $cn;

        $domainMatches = false;
        $matchCandidates = !empty($dnsNames) ? $dnsNames : ($cn !== "" ? [$cn] : []);
        foreach ($matchCandidates as $pattern) {
            if ($pattern === $expectedDomain) {
                $domainMatches = true;
                break;
            }
            if (strpos($pattern, "*.") === 0) {
                $suffix = substr($pattern, 1);
                if (substr($expectedDomain, -strlen($suffix)) === $suffix &&
                    substr_count($expectedDomain, ".") === substr_count($pattern, ".")) {
                    $domainMatches = true;
                    break;
                }
            }
        }

        $notBeforeStr = gmdate("Y-m-d H:i:s\\Z", $validFrom);
        $notAfterStr = gmdate("Y-m-d H:i:s\\Z", $validTo);
        echo "CERT_CN=" . preg_replace("/[^A-Za-z0-9._*-]/", "", $primaryName) . "\n";
        echo "CERT_NOT_BEFORE=" . $notBeforeStr . "\n";
        echo "CERT_NOT_AFTER=" . $notAfterStr . "\n";
        echo "CERT_SELF_SIGNED=" . ($isSelfSigned ? "1" : "0") . "\n";
        echo "CERT_DOMAIN_MATCH=" . ($domainMatches ? "1" : "0") . "\n";

        if ($now < $validFrom) {
            echo "ACTION=generate\nREASON=not_yet_valid\nBACKUP=" . ($isSelfSigned ? "0" : "1") . "\n";
            exit(0);
        }

        if ($now >= $validTo) {
            echo "ACTION=generate\nREASON=expired\nBACKUP=" . ($isSelfSigned ? "0" : "1") . "\n";
            exit(0);
        }

        if (!$isSelfSigned) {
            echo "ACTION=use\nREASON=valid_external_cert\n";
            exit(0);
        }

        if ($forceRefresh) {
            echo "ACTION=generate\nREASON=force_refresh\nBACKUP=0\n";
            exit(0);
        }

        if (($validTo - $now) < ($renewDays * 86400)) {
            echo "ACTION=generate\nREASON=expiring_soon\nBACKUP=0\n";
            exit(0);
        }

        if ($sanRaw === "") {
            echo "ACTION=generate\nREASON=missing_san\nBACKUP=0\n";
            exit(0);
        }

        if (!$domainMatches) {
            echo "ACTION=generate\nREASON=domain_mismatch\nBACKUP=0\n";
            exit(0);
        }

        echo "ACTION=use\nREASON=valid_self_signed_cert\n";
    ' "$PEM_FILE" "$SERVER_DOMAIN" "$SSL_RENEW_DAYS" "$SSL_FORCE_REFRESH"
}

generate_self_signed_cert() {
    (
        umask 077

        _san="DNS:${SERVER_DOMAIN}"
        _short="${SERVER_DOMAIN%%.*}"
        if [ -n "$_short" ] && [ "$_short" != "$SERVER_DOMAIN" ] && is_safe_hostname "$_short"; then
            _san="${_san},DNS:${_short}"
        fi
        if [ "$SERVER_DOMAIN" != "localhost" ]; then
            _san="${_san},DNS:localhost"
        fi
        _san="${_san},IP:127.0.0.1"
        if [ -n "${SERVER_IP:-}" ] && [ "$SERVER_IP" != "127.0.0.1" ] && is_safe_ip "$SERVER_IP"; then
            _san="${_san},IP:${SERVER_IP}"
        fi

        _tmp_key="${PEM_FILE}.key.tmp.$$"
        _tmp_cert="${PEM_FILE}.crt.tmp.$$"
        _tmp_pem="${PEM_FILE}.tmp.$$"

        trap 'rm -f "$_tmp_key" "$_tmp_cert" "$_tmp_pem"' EXIT INT TERM

        echo "Generating X.509 v3 ECDSA P-256 self-signed TLS PEM for ${SERVER_DOMAIN} (SAN: ${_san}, valid ${SSL_CERT_DAYS} days)..."
        if ! openssl req -x509 -nodes -sha256 -days "$SSL_CERT_DAYS" \
            -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
            -keyout "$_tmp_key" -out "$_tmp_cert" \
            -subj "/CN=${SERVER_DOMAIN}" \
            -addext "basicConstraints=critical,CA:FALSE" \
            -addext "keyUsage=critical,digitalSignature" \
            -addext "extendedKeyUsage=serverAuth" \
            -addext "subjectAltName=${_san}" 2>/dev/null; then
            openssl req -x509 -nodes -sha256 -days "$SSL_CERT_DAYS" \
                -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
                -keyout "$_tmp_key" -out "$_tmp_cert" \
                -subj "/CN=${SERVER_DOMAIN}" \
                -addext "subjectAltName=${_san}"
        fi

        cat "$_tmp_cert" "$_tmp_key" > "$_tmp_pem"
        chmod 600 "$_tmp_pem"
        mv -f "$_tmp_pem" "$PEM_FILE"
        rm -f "$_tmp_key" "$_tmp_cert"
        trap - EXIT INT TERM
    )
}

ACTION=""
REASON=""
BACKUP="0"
CERT_CN=""
CERT_NOT_BEFORE=""
CERT_NOT_AFTER=""
CERT_SELF_SIGNED="1"
CERT_DOMAIN_MATCH=""

CERT_INFO="$(inspect_certificate)"
while IFS='=' read -r _k _v; do
    case "$_k" in
        ACTION) ACTION="$_v" ;;
        REASON) REASON="$_v" ;;
        BACKUP) BACKUP="$_v" ;;
        CERT_CN) CERT_CN="$_v" ;;
        CERT_NOT_BEFORE) CERT_NOT_BEFORE="$_v" ;;
        CERT_NOT_AFTER) CERT_NOT_AFTER="$_v" ;;
        CERT_SELF_SIGNED) CERT_SELF_SIGNED="$_v" ;;
        CERT_DOMAIN_MATCH) CERT_DOMAIN_MATCH="$_v" ;;
    esac
done <<EOF
$CERT_INFO
EOF

if [ -z "$ACTION" ]; then
    echo "Error: TLS certificate inspection failed." >&2
    exit 1
fi

if [ "$ACTION" = "use" ]; then
    echo "Applying existing valid X.509 PEM (${PEM_FILE}, valid ${CERT_NOT_BEFORE} to ${CERT_NOT_AFTER})."
    # If DNS could not resolve a domain name and an existing external cert has a specific domain, use it
    if [ "$SERVER_DOMAIN" = "localhost" ] && [ -n "$CERT_CN" ] && [ "$CERT_CN" != "localhost" ]; then
        case "$CERT_CN" in
            \**) ;;
            *)
                if is_safe_hostname "$CERT_CN"; then
                    SERVER_DOMAIN="$CERT_CN"
                fi
                ;;
        esac
    elif [ "$CERT_DOMAIN_MATCH" = "0" ]; then
        echo "Warning: Existing certificate (${CERT_CN}) does not match resolved server domain (${SERVER_DOMAIN})." >&2
    fi
else
    if [ ! -w "$PEM_DIR" ]; then
        echo "Error: Certificate directory (${PEM_DIR}) is not writable by UID $(id -u):$(id -g). Ensure host bind mount is owned by 10001:10001." >&2
        exit 1
    fi
    echo "Refreshing TLS PEM (reason: ${REASON})..."
    if [ "$BACKUP" = "1" ] && [ -f "$PEM_FILE" ]; then
        _ts=$(date +%Y%m%d%H%M%S)
        (umask 077 && cp -f "$PEM_FILE" "${PEM_FILE}.${REASON}.${_ts}.bak" 2>/dev/null) || true
    fi
    generate_self_signed_cert
    CERT_SELF_SIGNED="1"
fi

chmod 600 "$PEM_FILE" 2>/dev/null || true

echo "Configuring Nginx for server domain: ${SERVER_DOMAIN}"

# Build HTTPS redirect target using the server's DNS domain name when available
if [ "$SERVER_DOMAIN" != "localhost" ]; then
    REDIRECT_HOST="$SERVER_DOMAIN"
else
    REDIRECT_HOST="\$host"
fi

if [ "$HTTPS_PORT" = "443" ]; then
    REDIRECT_TARGET="https://${REDIRECT_HOST}\$request_uri"
else
    REDIRECT_TARGET="https://${REDIRECT_HOST}:${HTTPS_PORT}\$request_uri"
fi

# Generate hardened Nginx server configuration under writable /tmp/nginx/conf.d
NGINX_CONF="/tmp/nginx/conf.d/default.conf"
: > "$NGINX_CONF"

IPV6_ENABLED=0
if [ -e /proc/net/if_inet6 ]; then
    IPV6_ENABLED=1
fi

if [ -n "$WEB_PORT" ] && [ "$WEB_PORT" != "$HTTPS_PORT" ]; then
    {
        echo "server {"
        echo "    listen ${WEB_PORT} default_server;"
        if [ "$IPV6_ENABLED" = "1" ]; then
            echo "    listen [::]:${WEB_PORT} default_server;"
        fi
        echo "    server_name ${SERVER_DOMAIN};"
        echo "    return 301 ${REDIRECT_TARGET};"
        echo "}"
        echo ""
    } >> "$NGINX_CONF"
fi

{
    echo "server {"
    echo "    listen ${HTTPS_PORT} ssl default_server;"
    if [ "$IPV6_ENABLED" = "1" ]; then
        echo "    listen [::]:${HTTPS_PORT} ssl default_server;"
    fi
    echo "    http2 on;"
    echo "    server_name ${SERVER_DOMAIN};"
    echo ""
    echo "    ssl_certificate ${PEM_FILE};"
    echo "    ssl_certificate_key ${PEM_FILE};"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305;"
    echo "    ssl_prefer_server_ciphers off;"
    echo "    ssl_ecdh_curve X25519:prime256v1:secp384r1;"
    echo "    ssl_session_timeout 1d;"
    echo "    ssl_session_cache shared:SSL:10m;"
    echo "    ssl_session_tickets off;"
    echo ""
    echo "    # Security headers defined together at server level so Nginx does not drop them in child locations"
    echo "    add_header Cache-Control \"no-cache, no-store, must-revalidate\" always;"
    echo "    add_header X-Content-Type-Options \"nosniff\" always;"
    echo "    add_header X-Frame-Options \"SAMEORIGIN\" always;"
    echo "    add_header Referrer-Policy \"no-referrer\" always;"
    echo "    add_header Permissions-Policy \"geolocation=(), microphone=(), camera=(), payment=(), usb=()\" always;"
    echo "    add_header Content-Security-Policy \"default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' https://*.weather.gov https://cdn.star.nesdis.noaa.gov; connect-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; object-src 'none';\" always;"
    if [ "$CERT_SELF_SIGNED" = "0" ]; then
        echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    fi
    echo ""
    echo "    # Redirect plain HTTP requests sent directly to the HTTPS port"
    echo "    error_page 497 =301 ${REDIRECT_TARGET};"
    echo ""
    echo "    if (\$request_method !~ ^(GET|HEAD)\$) {"
    echo "        return 405;"
    echo "    }"
    echo ""
    echo "    root ${OUTPUT_DIR};"
    echo "    index index.html;"
    echo ""
    echo "    location ~ /\\. {"
    echo "        deny all;"
    echo "        return 404;"
    echo "    }"
    echo ""
    echo "    location / {"
    echo "        try_files \$uri \$uri/ =404;"
    echo "    }"
    echo "}"
} >> "$NGINX_CONF"

nginx -e /dev/stderr -t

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

nginx -e /dev/stderr -g "daemon off;" &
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
