# syntax=docker/dockerfile:1

# Same layout as api/Dockerfile, on the CLI image: this service is a queue
# consumer and has no HTTP side.
#
#   base    PHP CLI with the extensions the app needs
#   dev     base + Composer; code is bind-mounted by compose
#   vendor  installs production dependencies (build-time only)
#   prod    base + code + vendor, runs as www-data

ARG PHP_VERSION=8.5

FROM php:${PHP_VERSION}-cli-alpine AS base

# pdo_pgsql: PostgreSQL; pcntl: SIGTERM handling; sockets: php-amqplib.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql pcntl sockets

COPY docker/php.ini "$PHP_INI_DIR/conf.d/00-app.ini"

WORKDIR /var/www/html

CMD ["php", "artisan", "notifier:consume"]


FROM base AS dev

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV HOME=/tmp \
    COMPOSER_HOME=/tmp/composer


FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction


FROM base AS prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html

USER www-data
