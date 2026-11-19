FROM alpine:3.20

RUN apk add --no-cache \
    php \
    php-simplexml \
    php-openssl \
    php-json \
    nginx \
    openssl \
    ca-certificates \
    tzdata

RUN mkdir -p /var/www/weather /etc/weather-parser/certs /run/nginx /etc/nginx/http.d

COPY weather-parser.php /usr/libexec/weather-parser.php
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN chmod +x /usr/libexec/weather-parser.php /usr/local/bin/docker-entrypoint.sh

EXPOSE 8080 8443

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
