FROM dunglas/frankenphp:1-php8.4-alpine

COPY shared/php-bench.ini /usr/local/etc/php/conf.d/99-bench.ini
COPY shared/Caddyfile /etc/caddy/Caddyfile
COPY php-raw-frankenphp/index.php /app/public/index.php

WORKDIR /app
EXPOSE 8080
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
