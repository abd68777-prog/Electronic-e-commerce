# syntax=docker/dockerfile:1

# Smart Life API — one Dockerfile, several targets:
#   dev    PHP-FPM with the code bind-mounted (compose.yaml)
#   prod   PHP-FPM with the code and production dependencies baked in (compose.prod.yaml)
#   web    Nginx serving public/ and proxying PHP to the app container (compose.prod.yaml)

ARG PHP_VERSION=8.3

# ─── base: PHP-FPM and the extensions the app needs ───────────────────────────
FROM php:${PHP_VERSION}-fpm-alpine AS base

# gd (jpeg, png, webp) and exif: product images and uploads are converted to WebP (T12).
# mysql-client + mariadb-connector-c: mysqldump for backups; the connector brings the
# caching_sha2_password plugin MySQL 8.4 users need (without it every backup fails to log in).
RUN apk add --no-cache icu-libs libzip mysql-client mariadb-connector-c libpng libjpeg-turbo libwebp \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev linux-headers libpng-dev libjpeg-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install bcmath intl pdo_mysql opcache pcntl zip gd exif \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# ─── dev: code comes from a bind mount, vendor from a named volume ────────────
FROM base AS dev

# Everything in the dev containers (php-fpm, `docker compose exec`, queue, scheduler) runs as
# www-data, renumbered to the host user (UID/GID, 1000 by default), so storage/ and the logs are
# written by one user that also owns the bind-mounted files on a Linux host. Before this, exec
# ran as root and left root-owned files php-fpm could not write (laravel.log: Permission denied).
ARG UID=1000
ARG GID=1000
RUN apk add --no-cache shadow \
    && groupmod -o -g "$GID" www-data \
    && usermod -o -u "$UID" -g "$GID" www-data \
    && mkdir -p /var/www/html/vendor /tmp/composer \
    && chown www-data:www-data /var/www/html/vendor /tmp/composer

# pcov: code coverage for `php artisan test --coverage` (dev only; prod never loads it).
RUN apk add --no-cache --virtual .pcov-deps $PHPIZE_DEPS \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && apk del .pcov-deps

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"
COPY docker/php/dev.ini "$PHP_INI_DIR/conf.d/zz-app.ini"

ENV COMPOSER_HOME=/tmp/composer
USER www-data

# ─── vendor: production dependencies only ─────────────────────────────────────
FROM base AS vendor

COPY composer.json composer.lock ./
COPY modules ./modules
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# ─── prod: the application image ──────────────────────────────────────────────
FROM base AS prod

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/prod.ini "$PHP_INI_DIR/conf.d/zz-app.ini"

COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

USER www-data
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]

# ─── web: Nginx with the public assets ────────────────────────────────────────
FROM nginx:1.27-alpine AS web

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public
