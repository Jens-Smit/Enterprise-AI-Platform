# syntax=docker/dockerfile:1.7
#
# Production image for the Enterprise AI Platform.
# Targets:  app (php-fpm, also used for worker + scheduler)  ·  web (nginx with the public assets)
#
ARG PHP_VERSION=8.5

############################
# Base: PHP + extensions
############################
FROM php:${PHP_VERSION}-fpm-bookworm AS php-base

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libpq5 libpq-dev libzip4 libzip-dev libicu72 libicu-dev unzip tesseract-ocr tesseract-ocr-deu tesseract-ocr-eng poppler-utils; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql zip intl; \
    # OPcache is built into PHP >= 8.5; older versions need the extension.
    php -m | grep -qi '^Zend OPcache$' || docker-php-ext-install opcache; \
    apt-get purge -y --auto-remove libpq-dev libzip-dev libicu-dev; \
    rm -rf /var/lib/apt/lists/*; \
    php -m | grep -qi sodium

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf

WORKDIR /app

############################
# Composer dependencies
############################
FROM php-base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock symfony.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction

############################
# Application image
############################
FROM php-base AS app
ENV APP_ENV=prod APP_DEBUG=0
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor /app/vendor
COPY . /app
RUN set -eux; \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction; \
    rm /usr/bin/composer; \
    mkdir -p var/cache var/log var/storage; \
    # Build-time placeholders only; real values come from the environment at runtime.
    APP_SECRET=build APP_ENCRYPTION_KEYS= php bin/console asset-map:compile; \
    rm -rf var/cache/*; \
    chown -R www-data:www-data var; \
    chmod +x docker/entrypoint.sh

USER www-data
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["app"]

############################
# Web server (static assets + FastCGI to app)
############################
FROM nginx:1.27-alpine AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /app/public /app/public