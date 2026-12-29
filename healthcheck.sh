#!/bin/sh
set -eu

CONFIG_FILE="${WEATHER_CONFIG:-/opt/weather-parser.conf}"
HTTPS_PORT="8443"

if [ -f "$CONFIG_FILE" ] && [ -r "$CONFIG_FILE" ]; then
    while IFS= read -r _line || [ -n "$_line" ]; do
        # Strip trailing carriage return
        _line="${_line%"$(printf '\r')"}"
        # Trim leading whitespace
        _line="${_line#"${_line%%[! 	]*}"}"
        case "$_line" in
            HTTPS_PORT=*)
                _val="${_line#HTTPS_PORT=}"
                # Strip inline comment if unquoted
                case "$_val" in
                    \"*\")
                        _val="${_val#\"}"
                        _val="${_val%\"}"
                        ;;
                    \'*\')
                        _val="${_val#\'}"
                        _val="${_val%\'}"
                        ;;
                    *)
                        _val="${_val%%#*}"
                        _val="${_val%"${_val##*[! 	]}"}"
                        ;;
                esac
                HTTPS_PORT="$_val"
                ;;
        esac
    done < "$CONFIG_FILE"
fi

case "$HTTPS_PORT" in
    ""|*[!0-9]*)
        HTTPS_PORT="8443"
        ;;
    *)
        if [ "$HTTPS_PORT" -lt 1 ] || [ "$HTTPS_PORT" -gt 65535 ]; then
            HTTPS_PORT="8443"
        fi
        ;;
esac

exec php -r '
    $port = (int)$argv[1];
    $ctx = stream_context_create([
        "ssl" => [
            "verify_peer" => false,
            "verify_peer_name" => false,
            "allow_self_signed" => true,
        ],
    ]);
    $errno = 0;
    $errstr = "";
    $fp = @stream_socket_client(
        "ssl://127.0.0.1:" . $port,
        $errno,
        $errstr,
        3,
        STREAM_CLIENT_CONNECT,
        $ctx
    );
    if ($fp === false) {
        fwrite(STDERR, "Healthcheck TLS connect failed: {$errstr}\n");
        exit(1);
    }
    stream_set_timeout($fp, 3);
    $req = "HEAD / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n";
    if (@fwrite($fp, $req) === false) {
        fclose($fp);
        exit(1);
    }
    $status = @fgets($fp, 512);
    fclose($fp);
    if ($status === false || !preg_match("#^HTTP/1\.[01] 200\b#", $status)) {
        fwrite(STDERR, "Healthcheck unexpected response: " . trim((string)$status) . "\n");
        exit(1);
    }
    exit(0);
' "$HTTPS_PORT"
