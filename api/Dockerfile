# syntax=docker/dockerfile:1

# Multi-stage build, the same file for local development and for the images
# that run on the Raspberry Pi (linux/amd64 and linux/arm64).
#
#   base    PHP-FPM with the extensions the app needs
#   dev     base + Composer; code is bind-mounted by compose
#   vendor  installs production dependencies (build-time only)
#   prod    base + code + vendor, no Composer, runs as www-data

ARG PHP_VERSION=8.5

FROM php:${PHP_VERSION}-fpm-alpine AS base

# pdo_pgsql: PostgreSQL; redis: phpredis; pcntl: signals for long-running
# workers; sockets: php-amqplib. Opcache is built into PHP 8.5.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql redis pcntl sockets

COPY docker/php.ini "$PHP_INI_DIR/conf.d/00-app.ini"

WORKDIR /var/www/html


FROM base AS dev

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php-dev.ini "$PHP_INI_DIR/conf.d/10-dev.ini"

# Compose runs this stage as the host user, who has no home directory inside
# the container. Composer and Tinker need a writable one.
ENV HOME=/tmp \
    COMPOSER_HOME=/tmp/composer


FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Dependencies first: this layer is rebuilt only when the lock file changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction


FROM base AS prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php-prod.ini "$PHP_INI_DIR/conf.d/10-prod.ini"

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html

USER www-data

# Configuration comes from real environment variables at runtime, so nothing
# is cached at build time: `config:cache` here would bake in empty values.
CMD ["php-fpm"]
