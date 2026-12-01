#!/bin/sh
set -eu

# Preserve environment overrides before sourcing the config file
ENV_SERVER_DOMAIN="${SERVER_DOMAIN:-}"
ENV_SERVER_IP="${SERVER_IP:-}"
ENV_SSL_CERT_FILE="${SSL_CERT_FILE:-}"
ENV_SSL_KEY_FILE="${SSL_KEY_FILE:-}"
ENV_SSL_CERT_DAYS="${SSL_CERT_DAYS:-}"
ENV_SSL_RENEW_DAYS="${SSL_RENEW_DAYS:-}"
ENV_SSL_FORCE_REFRESH="${SSL_FORCE_REFRESH:-}"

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

SERVER_DOMAIN="${SERVER_DOMAIN:-$ENV_SERVER_DOMAIN}"
SERVER_IP="${SERVER_IP:-$ENV_SERVER_IP}"
SSL_CERT_FILE="${SSL_CERT_FILE:-$ENV_SSL_CERT_FILE}"
SSL_KEY_FILE="${SSL_KEY_FILE:-$ENV_SSL_KEY_FILE}"
SSL_CERT_DAYS="${SSL_CERT_DAYS:-${ENV_SSL_CERT_DAYS:-365}}"
SSL_RENEW_DAYS="${SSL_RENEW_DAYS:-${ENV_SSL_RENEW_DAYS:-30}}"
SSL_FORCE_REFRESH="${SSL_FORCE_REFRESH:-${ENV_SSL_FORCE_REFRESH:-false}}"

# Configure system timezone when available
if [ -f "/usr/share/zoneinfo/${TIMEZONE}" ]; then
    ln -sf "/usr/share/zoneinfo/${TIMEZONE}" /etc/localtime
    echo "${TIMEZONE}" > /etc/timezone
fi

mkdir -p "$OUTPUT_DIR" "$CERT_DIR" /run/nginx /etc/nginx/http.d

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

is_container_id() {
    case "$1" in
        [0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f])
            [ -f /.dockerenv ] && return 0
            ;;
    esac
    return 1
}

detect_server_ip() {
    if [ -n "${SERVER_IP:-}" ]; then
        printf '%s' "$SERVER_IP"
        return 0
    fi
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
    _host_ip="$(detect_server_ip)"

    # 1. Reverse DNS (PTR) lookup of the server IP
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

SERVER_IP="$(detect_server_ip)"
if [ -z "$SERVER_DOMAIN" ]; then
    SERVER_DOMAIN="$(detect_server_domain)"
else
    SERVER_DOMAIN=$(printf '%s' "$SERVER_DOMAIN" | sed 's/\.$//')
fi

# Resolve certificate and key paths (supporting custom filenames or common PEM names)
if [ -n "$SSL_CERT_FILE" ] && [ -n "$SSL_KEY_FILE" ]; then
    CERT_FILE="$SSL_CERT_FILE"
    KEY_FILE="$SSL_KEY_FILE"
elif [ -f "${CERT_DIR}/server.crt" ] || [ -f "${CERT_DIR}/server.key" ]; then
    CERT_FILE="${CERT_DIR}/server.crt"
    KEY_FILE="${CERT_DIR}/server.key"
elif [ -f "${CERT_DIR}/fullchain.pem" ] && [ -f "${CERT_DIR}/privkey.pem" ]; then
    CERT_FILE="${CERT_DIR}/fullchain.pem"
    KEY_FILE="${CERT_DIR}/privkey.pem"
elif [ -f "${CERT_DIR}/cert.pem" ] && [ -f "${CERT_DIR}/privkey.pem" ]; then
    CERT_FILE="${CERT_DIR}/cert.pem"
    KEY_FILE="${CERT_DIR}/privkey.pem"
elif [ -f "${CERT_DIR}/cert.pem" ] && [ -f "${CERT_DIR}/key.pem" ]; then
    CERT_FILE="${CERT_DIR}/cert.pem"
    KEY_FILE="${CERT_DIR}/key.pem"
else
    CERT_FILE="${CERT_DIR}/server.crt"
    KEY_FILE="${CERT_DIR}/server.key"
fi

# Validate existing X.509 certificate, private key match, validity dates, and domain match
inspect_certificate() {
    php -r '
        $certFile = $argv[1];
        $keyFile = $argv[2];
        $expectedDomain = strtolower($argv[3]);
        $renewDays = (int)$argv[4];
        $forceRefresh = in_array(strtolower($argv[5]), ["1", "true", "yes"], true);

        if (!is_file($certFile) || !is_file($keyFile)) {
            echo "ACTION=generate\nREASON=missing\n";
            exit(0);
        }

        $certPem = @file_get_contents($certFile);
        $keyPem = @file_get_contents($keyFile);
        if (!$certPem || !$keyPem) {
            echo "ACTION=generate\nREASON=unreadable\nBACKUP=1\n";
            exit(0);
        }

        $cert = @openssl_x509_read($certPem);
        if ($cert === false) {
            echo "ACTION=generate\nREASON=invalid_x509\nBACKUP=1\n";
            exit(0);
        }

        $parsed = @openssl_x509_parse($cert);
        if (!is_array($parsed) || !isset($parsed["validFrom_time_t"], $parsed["validTo_time_t"])) {
            echo "ACTION=generate\nREASON=unparseable_x509\nBACKUP=1\n";
            exit(0);
        }

        $key = @openssl_pkey_get_private($keyPem);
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
                $suffix = substr($pattern, 1); // ".example.com"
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
            // Valid CA-signed / external certificate: always apply to the connection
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
    ' "$CERT_FILE" "$KEY_FILE" "$SERVER_DOMAIN" "$SSL_RENEW_DAYS" "$SSL_FORCE_REFRESH"
}

generate_self_signed_cert() {
    _san="DNS:${SERVER_DOMAIN}"
    _short="${SERVER_DOMAIN%%.*}"
    if [ -n "$_short" ] && [ "$_short" != "$SERVER_DOMAIN" ]; then
        _san="${_san},DNS:${_short}"
    fi
    if [ "$SERVER_DOMAIN" != "localhost" ]; then
        _san="${_san},DNS:localhost"
    fi
    _san="${_san},IP:127.0.0.1"
    if [ -n "${SERVER_IP:-}" ] && [ "$SERVER_IP" != "127.0.0.1" ]; then
        case "$SERVER_IP" in
            *.*.*.*|*:*)
                _san="${_san},IP:${SERVER_IP}"
                ;;
        esac
    fi

    _tmp_key="${KEY_FILE}.tmp.$$"
    _tmp_cert="${CERT_FILE}.tmp.$$"

    echo "Generating X.509 v3 self-signed TLS certificate for ${SERVER_DOMAIN} (SAN: ${_san}, valid ${SSL_CERT_DAYS} days)..."
    if ! openssl req -x509 -nodes -days "$SSL_CERT_DAYS" -newkey rsa:2048 \
        -keyout "$_tmp_key" -out "$_tmp_cert" \
        -subj "/CN=${SERVER_DOMAIN}" \
        -addext "basicConstraints=critical,CA:FALSE" \
        -addext "keyUsage=critical,digitalSignature,keyEncipherment" \
        -addext "extendedKeyUsage=serverAuth" \
        -addext "subjectAltName=${_san}" 2>/dev/null; then
        openssl req -x509 -nodes -days "$SSL_CERT_DAYS" -newkey rsa:2048 \
            -keyout "$_tmp_key" -out "$_tmp_cert" \
            -subj "/CN=${SERVER_DOMAIN}" \
            -addext "subjectAltName=${_san}"
    fi

    chmod 600 "$_tmp_key"
    chmod 644 "$_tmp_cert"
    mv -f "$_tmp_key" "$KEY_FILE"
    mv -f "$_tmp_cert" "$CERT_FILE"
}

ACTION=""
REASON=""
BACKUP="0"
CERT_CN=""
CERT_NOT_BEFORE=""
CERT_NOT_AFTER=""
CERT_SELF_SIGNED=""
CERT_DOMAIN_MATCH=""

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
$(inspect_certificate)
EOF

if [ "$ACTION" = "use" ]; then
    echo "Applying existing valid X.509 certificate (${CERT_FILE}, valid ${CERT_NOT_BEFORE} to ${CERT_NOT_AFTER})."
    # If DNS could not resolve a domain name and an existing external cert has a specific domain, use it
    if [ "$SERVER_DOMAIN" = "localhost" ] && [ -n "$CERT_CN" ] && [ "$CERT_CN" != "localhost" ]; then
        case "$CERT_CN" in
            \**) ;; # Do not use wildcard as redirect target
            *) SERVER_DOMAIN="$CERT_CN" ;;
        esac
    elif [ "$CERT_DOMAIN_MATCH" = "0" ]; then
        echo "Warning: Existing certificate (${CERT_CN}) does not match resolved server domain (${SERVER_DOMAIN})." >&2
    fi
else
    echo "Refreshing TLS certificate (reason: ${REASON})..."
    if [ "$BACKUP" = "1" ]; then
        _ts=$(date +%Y%m%d%H%M%S)
        [ -f "$CERT_FILE" ] && cp -f "$CERT_FILE" "${CERT_FILE}.${REASON}.${_ts}.bak" 2>/dev/null || true
        [ -f "$KEY_FILE" ] && cp -f "$KEY_FILE" "${KEY_FILE}.${REASON}.${_ts}.bak" 2>/dev/null || true
    fi
    generate_self_signed_cert
fi

chmod 600 "$KEY_FILE" 2>/dev/null || true
chmod 644 "$CERT_FILE" 2>/dev/null || true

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
    echo "    server_name ${SERVER_DOMAIN};"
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
