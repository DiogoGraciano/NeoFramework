FROM bench-webman:latest

RUN apk add --no-cache postgresql-dev \
    && docker-php-ext-install pdo_pgsql

COPY techempower-full/shared/BenchDb.php /app/app/Db/BenchDb.php
COPY techempower-full/webman/route.php /app/config/route.php

RUN sed -i 's/"app\\\\": "app\/"/"app\\\\": "app\/", "App\\\\": "app\/"/' /app/composer.json || true \
    && composer dump-autoload --optimize --no-dev

EXPOSE 8080
CMD ["php", "start.php", "start"]
