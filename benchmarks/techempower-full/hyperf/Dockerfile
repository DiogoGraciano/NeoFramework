FROM php:8.4-cli-alpine

RUN apk add --no-cache $PHPIZE_DEPS linux-headers postgresql-dev openssl-dev \
    && docker-php-ext-install -j"$(nproc)" pcntl sockets pdo_pgsql \
    && MAKEFLAGS="-j$(nproc)" pecl install -D 'enable-sockets="no" enable-openssl="no" enable-mysqlnd="no" enable-swoole-curl="no" enable-cares="no" enable-brotli="no" enable-swoole-pgsql="yes" enable-swoole-sqlite="no"' swoole \
    && docker-php-ext-enable swoole \
    && apk del $PHPIZE_DEPS linux-headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY techempower-json/shared/php-bench.ini /usr/local/etc/php/conf.d/99-bench.ini
RUN printf "swoole.use_shortname = Off\n" > /usr/local/etc/php/conf.d/99-hyperf.ini

WORKDIR /app
RUN composer create-project --no-interaction --no-dev --no-scripts --prefer-dist hyperf/hyperf-skeleton:3.2.0 . \
    && rm -rf runtime/container/*

COPY techempower-full/shared/BenchDb.php /app/app/Db/BenchDb.php
COPY techempower-full/hyperf/BenchDbPool.php /app/app/Db/BenchDbPool.php
COPY techempower-full/hyperf/BenchController.php /app/app/Controller/BenchController.php
COPY techempower-full/hyperf/config.php /app/config/config.php
COPY techempower-full/hyperf/routes.php /app/config/routes.php
COPY techempower-full/hyperf/server.php /app/config/autoload/server.php

RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && php bin/hyperf.php list >/dev/null

EXPOSE 8080
CMD ["php", "bin/hyperf.php", "start"]
