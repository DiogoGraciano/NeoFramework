FROM bench-slim-frankenphp:latest

RUN install-php-extensions pdo_pgsql
COPY techempower-full/shared/BenchDb.php /app/BenchDb.php
COPY techempower-full/slim/index.php /app/public/index.php

EXPOSE 8080
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
