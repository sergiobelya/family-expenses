FROM php:8.5.12-cli-bookworm AS base

ARG APP_UID=1000
ARG APP_GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libicu-dev \
        libpq-dev \
        libzip-dev \
        librabbitmq-dev \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        pcntl \
        pdo_pgsql \
        sockets \
        zip \
    && pecl install amqp-2.2.0 \
    && docker-php-ext-enable amqp \
    && groupadd --gid "${APP_GID}" app \
    && useradd --uid "${APP_UID}" --gid app --create-home --shell /bin/bash app \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

FROM base AS dev

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
    && git config --system --add safe.directory /app \
    && rm -rf /var/lib/apt/lists/*

RUN pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && printf '%s\n' \
        'xdebug.mode=debug,develop' \
        'xdebug.start_with_request=trigger' \
        'xdebug.client_host=host.docker.internal' \
        'xdebug.client_port=9003' \
        > /usr/local/etc/php/conf.d/99-xdebug.ini

ENV PHP_IDE_CONFIG="serverName=family-expenses"

USER app

FROM base AS prod

USER app

COPY --chown=app:app . /app
