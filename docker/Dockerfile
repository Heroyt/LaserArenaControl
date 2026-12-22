# PHP version of the image. Production builds keep the default; the dev compose file builds 8.6 (LAC-15).
ARG PHP_VERSION=8.4

FROM php:${PHP_VERSION}-cli-alpine AS ext-builder

ARG PHP_VERSION

COPY --from=ghcr.io/mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=ghcr.io/php/pie:1.6.1-bin /pie /usr/local/bin/pie

# PHP extensions and their transient build dependencies are handled by the installer.
#
# On PHP 8.6 the PECL releases of igbinary and redis do not compile yet, so both come from PIE, pinned to the commits that
# do (switch each to its first release that supports 8.6): igbinary first, so redis is built with its igbinary serializer.
# The 8.6 base image no longer bundles mbstring, so it is built here too. The application uses neither imagick nor
# apcu (D-107), so no image installs them.
RUN set -eux; \
    case "$PHP_VERSION" in \
      8.6*) \
        install-php-extensions mbstring mysqli curl gettext sockets pdo_mysql zip pcntl intl opcache gd; \
        apk add --no-cache --virtual .pie-build $PHPIZE_DEPS git linux-headers; \
        pie install -n 'igbinary/igbinary:dev-master#2b1f5d62e3037b07c2a46499ac32091cdb41fb40'; \
        pie install -n 'phpredis/phpredis:dev-develop#a6ce1e60b3e81ce3b25174aa5aaefd5590dc64fd' --enable-redis-igbinary; \
        apk del .pie-build; \
        rm -rf /tmp/pie* ~/.pie ~/.cache; \
        ;; \
      *) \
        install-php-extensions \
            mysqli \
            curl \
            gettext \
            sockets \
            pdo_mysql \
            zip \
            pcntl \
            intl \
            opcache \
            gd \
            igbinary \
            redis; \
        ;; \
    esac

# Final image
FROM php:${PHP_VERSION}-cli-alpine AS php

# Install runtime dependencies only
RUN apk add --no-cache \
        wget git gettext icu-libs oniguruma zip unzip ffmpeg \
        freetype libjpeg-turbo libpng libwebp libwebpdemux libavif libxpm \
        libzip libcurl curl lz4-libs nano \
        openssh-client \
        tzdata \
        nodejs npm

COPY docker/core/php.ini "$PHP_INI_DIR/php.ini"
COPY docker/core/php-staging.ini "$PHP_INI_DIR/php-staging.ini"

# Copy built extensions from builder
COPY --from=ext-builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=ext-builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# Setup gettext languages (Alpine way)
RUN apk add --no-cache --virtual .locale-build musl-locales musl-locales-lang && \
    echo "export LANG=en_US.UTF-8" >> /etc/profile

# Pinned: velox 3.x (`latest` since December 2026) rejects the 2.x configuration of `velox_rr.toml` ("plugins configuration is required").
FROM ghcr.io/roadrunner-server/velox:2025.1.5 AS roadrunner

ARG APP_VERSION="1.0.2"
ARG VERSION="v2025.1.13"

COPY docker/velox_rr.toml .

ENV CGO_ENABLED=0
ENV GOTOOLCHAIN=auto
# Temporary workaround for go.work support in Velox until it's officially supported
RUN mv /usr/local/go/bin/go /usr/local/go/bin/go-real && \
    printf '%s\n' \
        '#!/bin/sh' \
        'if [ -f go.work ]; then' \
        '  /usr/local/go/bin/go-real work use' \
        'fi' \
        'exec /usr/local/go/bin/go-real "$@"' \
        > /usr/local/go/bin/go && \
    chmod +x /usr/local/go/bin/go
RUN --mount=type=secret,id=RT_TOKEN \
    export GITHUB_TOKEN=$(cat /run/secrets/RT_TOKEN) && \
    vx build -c velox_rr.toml -o /usr/bin/

FROM node:current-alpine AS node_base
FROM composer:latest AS composer
FROM php AS project

LABEL Author="Tomáš Vojík"
LABEL Name="Laser Arena Control"
LABEL Vendor="Laser Liga"
LABEL cz.laserliga.author="Tomáš Vojík"
LABEL cz.laserliga.contact="info@laserliga.cz"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node_base /usr/local/lib/node_modules /usr/local/lib/node_modules
COPY --from=node_base /usr/local/bin/node /usr/local/bin/node
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm || true

# Install PNPM (official method for Docker)
RUN npm install -g corepack
RUN corepack enable  \
    && corepack prepare pnpm@latest --activate
# Project files
RUN mkdir -p "/var/www/.npm" && chown -R 33:33 "/var/www/.npm"

# Move to project directory
WORKDIR /var/www/

# Initialize git and download project
RUN git init \
    && git remote add origin https://github.com/eSoul-cz/LaserArenaControl.git
RUN git fetch --all --tags \
    && git config pull.ff only --autostash
#    && git checkout -t origin/stable \
#    && git switch stable \
#    && git pull \
#    && git submodule init && git submodule update --init --recursive --remote \
#    && git pull --recurse-submodules=yes

# Initialize all configs and create necessary directories
RUN mkdir -p logs && \
    mkdir -p temp && \
    mkdir -p lmx && \
    mkdir -p lmx6 && \
    mkdir -p private && \
    mkdir -p lmx/results && \
    mkdir -p lmx/games
COPY private/docker-config.ini private/config.ini

ENV COMPOSER_ALLOW_SUPERUSER=1
# Background jobs survive a restart: kept in temp/jobs by the boltdb driver of the stock RoadRunner below.
ENV RR_JOBS_DRIVER=boltdb
RUN mkdir -p temp/jobs && chmod 0777 temp/jobs

# Copy shell scripts
COPY start.sh /usr/local/bin/start.sh
RUN chmod +x /usr/local/bin/start.sh

RUN chmod 0777 -R logs
RUN chmod 0777 -R temp

SHELL ["/bin/sh", "-c"]

COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr

# HEALTHCHECK for RoadRunner status plugin
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
  CMD wget --spider --quiet http://localhost:2114/health || exit 1

# Start command
ENTRYPOINT ["/usr/local/bin/start.sh"]
CMD ["/usr/local/bin/start.sh"]
