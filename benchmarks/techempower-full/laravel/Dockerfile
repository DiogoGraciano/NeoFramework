FROM bench-laravel-frankenphp:latest

RUN install-php-extensions pdo_pgsql

COPY techempower-full/laravel/World.php /app/app/Models/World.php
COPY techempower-full/laravel/Fortune.php /app/app/Models/Fortune.php
COPY techempower-full/laravel/BenchController.php /app/app/Http/Controllers/BenchController.php
COPY techempower-full/laravel/bench.php /app/routes/bench.php

RUN sed -i 's/DB_CONNECTION=sqlite/DB_CONNECTION=pgsql/' .env \
    && printf '\nDB_HOST=127.0.0.1\nDB_PORT=5432\nDB_DATABASE=hello_world\nDB_USERNAME=benchmarkdbuser\nDB_PASSWORD=benchmarkdbpass\n' >> .env \
    && composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && php artisan config:clear \
    && php artisan route:clear \
    && php artisan config:cache \
    && php artisan route:cache \
    && chmod -R 777 /app/storage /app/bootstrap/cache

EXPOSE 8080
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
