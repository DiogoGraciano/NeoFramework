FROM php:8.4-cli-alpine

RUN apk add --no-cache $PHPIZE_DEPS linux-headers libevent-dev openssl-dev \
    && docker-php-ext-install pcntl sockets \
    && pecl install --configureoptions='with-event-libevent-dir="/usr" enable-event-debug="no" enable-event-sockets="yes" with-event-extra="" with-event-openssl="no" with-event-pthreads="no"' event \
    && docker-php-ext-enable --ini-name zzz-event.ini event \
    && apk del $PHPIZE_DEPS linux-headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY shared/php-bench.ini /usr/local/etc/php/conf.d/99-bench.ini

WORKDIR /app
RUN composer create-project --no-interaction --no-dev --prefer-dist workerman/webman . \
    && composer dump-autoload --optimize --classmap-authoritative --no-dev

COPY webman/route.php /app/config/route.php
COPY webman/server.php /app/config/server.php
COPY webman/app.php /app/config/app.php

EXPOSE 8080
CMD ["php", "start.php", "start"]
