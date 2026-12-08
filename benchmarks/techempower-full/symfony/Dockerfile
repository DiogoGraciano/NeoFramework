FROM bench-symfony-frankenphp:latest

RUN install-php-extensions pdo_pgsql
RUN rm -f /app/src/Controller/JsonController.php
COPY techempower-full/shared/BenchDb.php /app/src/Db/BenchDb.php
COPY techempower-full/symfony/BenchController.php /app/src/Controller/BenchController.php

RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && env -u APP_RUNTIME php bin/console cache:clear --env=prod --no-debug \
    && env -u APP_RUNTIME php bin/console cache:warmup --env=prod --no-debug \
    && chmod -R 777 /app/var

EXPOSE 8080
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
