FROM composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac AS composer

FROM php:8.4-fpm-alpine@sha256:78cd8de9970a9cd6ff4d98860a94eb5bf37dd2d5776b4785562dbfad01c29d5a AS app
RUN apk add --no-cache icu-libs icu-data-full libpq oniguruma libzip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev oniguruma-dev libzip-dev \
    && docker-php-ext-install -j$(nproc) intl pdo_pgsql mbstring opcache zip pcntl \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && apk del .build-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
ARG INSTALL_DEV=1
COPY composer.json composer.lock symfony.lock ./
RUN if [ "$INSTALL_DEV" = "0" ]; then \
        composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-progress; \
    else \
        composer install --no-interaction --prefer-dist --no-scripts --no-progress; \
    fi
COPY . .
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
RUN if [ "$INSTALL_DEV" = "0" ]; then composer dump-autoload --no-dev --classmap-authoritative --no-scripts; fi \
    && mkdir -p var/cache var/log var/sessions \
    && php bin/console assets:install public --env=prod --no-debug \
    && chown -R www-data:www-data var
USER www-data
CMD ["php-fpm"]

FROM nginx:1.28-alpine@sha256:a8b39bd9cf0f83869a2162827a0caf6137ddf759d50a171451b335cecc87d236 AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /app/public /app/public
