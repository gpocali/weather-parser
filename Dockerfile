FROM alpine:3.25

LABEL org.opencontainers.image.title="weather-parser" \
      org.opencontainers.image.description="Lightweight NWS weather forecast and AQI parser with hardened HTTPS Nginx server" \
      org.opencontainers.image.source="https://github.com/gpocali/weather-parser"

RUN apk upgrade --no-cache \
    && apk add --no-cache \
        php85 \
        php85-simplexml \
        php85-openssl \
        nginx \
        openssl \
        ca-certificates \
        tzdata \
        tini \
    && ([ -e /usr/bin/php ] || ln -sf /usr/bin/php85 /usr/bin/php) \
    && addgroup -g 10001 -S weather \
    && adduser -u 10001 -S -D -H -G weather -s /sbin/nologin weather \
    && rm -f /etc/nginx/http.d/default.conf \
    && mkdir -p /var/www/weather /etc/weather-parser/certs \
    && chown -R weather:weather /var/www/weather /etc/weather-parser/certs \
    && chmod 700 /etc/weather-parser/certs

COPY --chmod=0644 nginx.conf /etc/nginx/nginx.conf
COPY --chmod=0555 weather-parser.php /usr/libexec/weather-parser.php
COPY --chmod=0555 docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY --chmod=0555 healthcheck.sh /usr/local/bin/healthcheck.sh

USER weather

EXPOSE 8080 8443

HEALTHCHECK --interval=60s --timeout=5s --start-period=30s --retries=3 \
    CMD ["/usr/local/bin/healthcheck.sh"]

ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/docker-entrypoint.sh"]
