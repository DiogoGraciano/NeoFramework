FROM full-webman:latest

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN rm -rf /app/* /app/.[!.]*

COPY packages /neoframework/packages
WORKDIR /app
COPY benchmarks/techempower-json/neoframework/composer.json /app/composer.json
COPY benchmarks/techempower-json/neoframework/Config /app/Config
COPY benchmarks/techempower-json/neoframework/warmup.php /app/warmup.php
COPY benchmarks/techempower-full/shared/BenchDb.php /app/App/Db/BenchDb.php
COPY benchmarks/techempower-full/neoframework/BenchController.php /app/App/Controllers/BenchController.php
COPY benchmarks/techempower-full/neoframework-workerman/worker-workerman.php /app/worker-workerman.php

RUN composer require --no-interaction --no-update workerman/workerman:"^5.1" \
    && composer install --no-dev --no-interaction --optimize-autoloader --classmap-authoritative --ignore-platform-req=ext-intl \
    && php warmup.php \
    && mkdir -p /app/Logs /tmp/php-sessions \
    && chmod -R 777 /app/Cache /app/Logs /tmp/php-sessions

EXPOSE 8080
CMD ["php", "/app/worker-workerman.php", "start"]
