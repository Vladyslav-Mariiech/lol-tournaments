FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libpq-dev \
    && docker-php-ext-install intl pdo_pgsql \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && printf "pcov.enabled=1\npcov.directory=/app/src\n" >> /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
