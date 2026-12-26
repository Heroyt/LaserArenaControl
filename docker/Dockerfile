# syntax=docker/dockerfile:1
#
# Stages (docs/adr/0010-the-image-holds-the-application.md):
#   production  the finished application; the default target
#   web         nginx with the static files of the same build
#   dev         the tools for a mounted checkout (docker-compose-dev.yml)
#
# The images are public: no credential, key or password file may reach a layer. .dockerignore is an allowlist and
# docker/check-image.py reads every layer of a built image.

# PHP version of the image: 8.6, as production runs; composer.json needs at least 8.5.
ARG PHP_VERSION=8.6

FROM ghcr.io/mlocati/php-extension-installer:2 AS extension-installer
FROM ghcr.io/php/pie:1.6.1-bin AS pie
# The stock RoadRunner: LAC needs no plugin of its own. The `production` and `dev` stages take it from here.
FROM ghcr.io/roadrunner-server/roadrunner:3.5.1 AS roadrunner
FROM composer:2 AS composer
FROM node:26-alpine AS node


FROM php:${PHP_VERSION}-cli-alpine AS base

ARG PHP_VERSION

# PHP extensions; the installer removes the compiler and headers it needs again.
#
# On PHP 8.6 the PECL releases of igbinary and redis do not compile yet, so both come from PIE, pinned to the commits that
# do (switch each to its first release that supports 8.6): igbinary first, so redis is built with its igbinary serializer.
# The 8.6 base image no longer bundles mbstring, so it is built here too. The application uses neither imagick nor
# apcu (D-107), so no image installs them.
RUN --mount=type=bind,from=extension-installer,source=/usr/bin/install-php-extensions,target=/usr/local/bin/install-php-extensions \
    --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    set -eux; \
    case "$PHP_VERSION" in \
      8.6*) \
        install-php-extensions mbstring mysqli curl gettext sockets pdo_mysql zip pcntl intl opcache gd; \
        apk add --no-cache --virtual .pie-build $PHPIZE_DEPS git linux-headers; \
        pie install -n 'igbinary/igbinary:dev-master#2b1f5d62e3037b07c2a46499ac32091cdb41fb40'; \
        pie install -n 'phpredis/phpredis:dev-develop#a6ce1e60b3e81ce3b25174aa5aaefd5590dc64fd' --enable-redis-igbinary; \
        apk del .pie-build; \
        rm -rf /tmp/pie* ~/.pie ~/.config/pie ~/.cache; \
        ;; \
      *) \
        install-php-extensions mysqli curl gettext sockets pdo_mysql zip pcntl intl opcache gd igbinary redis; \
        ;; \
    esac; \
    apk add --no-cache ffmpeg gettext tzdata unzip

COPY docker/core/php.ini "$PHP_INI_DIR/php.ini"
COPY docker/core/php-staging.ini "$PHP_INI_DIR/php-staging.ini"


# The tools of a development checkout mounted at /var/www; start.sh installs and builds in it at every start.
FROM base AS dev

RUN apk add --no-cache wget git zip curl nano openssh-client libstdc++ libatomic
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
COPY --from=node /usr/local/bin/node /usr/local/bin/node
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && npm install -g corepack \
    && corepack enable \
    && corepack prepare pnpm@latest --activate \
    && mkdir -p /var/www/.npm && chown -R 33:33 /var/www/.npm
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY --chmod=755 start.sh /usr/local/bin/start.sh
WORKDIR /var/www
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget --spider --quiet http://127.0.0.1:2114/health || exit 1
ENTRYPOINT ["/usr/local/bin/start.sh"]


# The PHP dependencies of production.
FROM base AS vendor

RUN apk add --no-cache git
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
WORKDIR /var/www
COPY composer.json composer.lock ./
# The dependencies are public. `composer_auth` (a BuildKit secret, never part of a layer) only raises GitHub's download
# limit; without it Composer falls back to git where the limit is reached.
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist --no-progress
COPY include include
COPY src src
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && find vendor -type d -name .git -prune -exec rm -rf {} +


# The frontend of both halves (esbuild and Vite), the texts and the compiled translations.
FROM base AS assets

# The node of node:alpine needs both (libatomic on amd64).
RUN apk add --no-cache libstdc++ libatomic
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
WORKDIR /var/www
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
ENV CI=true
RUN --mount=type=cache,target=/pnpm-store \
    ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && npm install --global "$(node -p 'require("./package.json").packageManager.split("+")[0]')" \
    && pnpm install --frozen-lockfile --store-dir /pnpm-store
COPY . .
COPY --from=vendor /var/www/vendor vendor
# The console boots for translations:compile with the default configuration; nothing here connects to a service.
RUN set -eu; \
    pnpm run build; \
    rm -f dist/meta.json dist/meta-compress.json; \
    mkdir -p private temp/di temp/latte temp/models temp/cache logs upload; \
    cp docker/production/config.ini private/config.ini; \
    php -d opcache.enable_cli=0 bin/console translations:compile; \
    php -d opcache.enable_cli=0 -r 'const ROOT = "/var/www/"; require "vendor/autoload.php"; (new App\Services\ImageService())->optimize(ROOT . "assets/images/questionmark.jpg");'


FROM base AS production

LABEL org.opencontainers.image.title="Laser Arena Control" \
    org.opencontainers.image.vendor="Laser Liga" \
    org.opencontainers.image.source="https://github.com/eSoul-cz/LaserArenaControl" \
    org.opencontainers.image.licenses="GPL-3.0-or-later"

# su-exec: the start prepares the volumes as root and runs everything else as www-data.
# Upgraded by name: packages of the base with a high weakness whose fix the newest base image does not hold yet
# (2026-12-26). Take a name out once the base ships the fix.
RUN apk upgrade --no-cache busybox busybox-binsh ssl_client sqlite-libs \
    && apk add --no-cache su-exec
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr

WORKDIR /var/www
# The application is owned by root and read-only for the user it runs as.
COPY --from=vendor /var/www/vendor vendor
COPY composer.json .rr.yaml psr-worker.php ./
COPY bin bin
COPY config config
COPY include include
COPY routes routes
COPY src src
COPY templates templates
COPY --from=assets /var/www/languages languages
COPY --from=assets /var/www/dist dist
COPY --from=assets /var/www/assets/favicon assets/favicon
COPY --from=assets /var/www/assets/flags assets/flags
COPY --from=assets /var/www/assets/fonts assets/fonts
COPY --from=assets /var/www/assets/icons assets/icons
COPY --from=assets /var/www/assets/images assets/images
COPY --from=assets /var/www/assets/scss assets/scss
COPY --from=assets /var/www/assets/manifest.json /var/www/assets/manifest-public.json /var/www/assets/vest-with-clip.svg assets/
COPY docker/production/config.ini docker/production/database-ready.php docker/production/
COPY --chmod=755 docker/production/start.sh /usr/local/bin/lac-start

# What the application writes: the volumes, its temporary files and the list of used icons. The generated theme lies in
# the upload volume, where the web server reads it too.
RUN set -eu; \
    mkdir -p temp logs upload private lmx/results lmx/games lmx6; \
    chown www-data:www-data temp logs upload private lmx lmx/results lmx/games lmx6 assets/icons/fontawesome.json assets/scss/fontawesome-icons.scss; \
    ln -sfn ../upload/theme.css dist/theme.css

ARG LAC_VERSION=dev
ARG GIT_COMMIT=""
ARG BUILD_TIME=""
LABEL org.opencontainers.image.version="${LAC_VERSION}" \
    org.opencontainers.image.revision="${GIT_COMMIT}" \
    org.opencontainers.image.created="${BUILD_TIME}"
RUN printf '{"version":"%s","revision":"%s","built":"%s"}\n' "$LAC_VERSION" "$GIT_COMMIT" "${BUILD_TIME:-$(date -u +%FT%TZ)}" >build.json

# The start may wait 120 s for the database and then update it for up to 600 s before anything listens.
HEALTHCHECK --interval=30s --timeout=10s --start-period=900s --start-interval=5s --retries=3 \
    CMD wget -q -O /dev/null http://127.0.0.1:8001/health || exit 1
ENTRYPOINT ["/usr/local/bin/lac-start"]


# Static files are served from the same build as the application; every other request goes to it over FastCGI.
# An arena may mount its own /etc/nginx over the configuration.
FROM nginx:stable-alpine AS web

LABEL org.opencontainers.image.title="Laser Arena Control web" \
    org.opencontainers.image.vendor="Laser Liga" \
    org.opencontainers.image.source="https://github.com/eSoul-cz/LaserArenaControl" \
    org.opencontainers.image.licenses="GPL-3.0-or-later"

# As in `production`: weaknesses fixed after the newest base image was built.
RUN apk upgrade --no-cache busybox busybox-binsh ssl_client

COPY docker/web/nginx.conf docker/nginx/mime-types.conf docker/nginx/fastcgi_params.conf docker/nginx/locations.conf /etc/nginx/
COPY --from=production /var/www/assets /var/www/assets
COPY --from=production /var/www/dist /var/www/dist

ARG LAC_VERSION=dev
ARG GIT_COMMIT=""
ARG BUILD_TIME=""
LABEL org.opencontainers.image.version="${LAC_VERSION}" \
    org.opencontainers.image.revision="${GIT_COMMIT}" \
    org.opencontainers.image.created="${BUILD_TIME}"

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -q -O /dev/null http://127.0.0.1/stub_status || exit 1


# A build without --target gives the application.
FROM production
