FROM php:8.4-fpm-alpine

# Instala dependências do sistema e extensões PHP exigidas pelo Core, NeoORM e adapters
RUN apk add --no-cache \
    postgresql-dev \
    libpq \
    mysql-client \
    curl \
    git \
    unzip \
    libzip-dev \
    zlib-dev \
    libxml2-dev \
    autoconf \
    g++ \
    make \
    bash \
    linux-headers \
    icu-dev \
    icu-data-full \
    libjpeg-turbo-dev \
    libwebp-dev \
    libpng-dev \
    freetype-dev \
    && docker-php-ext-install pdo_pgsql pgsql \
    && docker-php-ext-install intl \
    # sockets: exigido pelo SDK do RoadRunner, que fala com o processo pai por socket
    && docker-php-ext-install sockets exif zip \
    && docker-php-ext-install pdo_mysql mysqli \
    # gd para o adapter de imagem opcional (packages/image)
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install gd

# Extensão Redis via PECL
RUN pecl install redis && docker-php-ext-enable redis

# pcov desligado por padrão; `php -d pcov.enabled=1` habilita sob demanda
RUN pecl install pcov \
    && docker-php-ext-enable pcov \
    && echo "pcov.enabled=0" > /usr/local/etc/php/conf.d/zz-pcov.ini

# Instala o Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

WORKDIR /var/www/html

EXPOSE 9000

CMD ["php-fpm"]
