# syntax=docker/dockerfile:1
# API image (php-fpm, queue worker and scheduler share it). Development target.
FROM php:8.5-fpm-alpine

ARG PHPREDIS_VERSION=6.3.0

# OPcache is always built into PHP 8.5, so it is not installed here.
# Runtime libraries stay; build tools are removed in the same layer.
RUN set -eux; \
    apk add --no-cache icu-libs libzip libpq git unzip; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev postgresql-dev linux-headers; \
    docker-php-ext-configure intl; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql pcntl intl bcmath zip; \
    pecl bundle -d /usr/src/php/ext "redis-${PHPREDIS_VERSION}"; \
    docker-php-ext-install -j"$(nproc)" redis; \
    apk del .build-deps; \
    rm -rf /tmp/pear /usr/src/php /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-serviceflow.ini
COPY php-fpm.conf /usr/local/etc/php-fpm.d/zz-serviceflow.conf

ENV HOME=/tmp \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer-cache

WORKDIR /var/www/html
EXPOSE 9000
