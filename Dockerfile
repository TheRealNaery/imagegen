# Imagegen, for CapRover.
#
# ONE image runs three CapRover apps, which differ only by their Args override
# (see deploy/CAPROVER.md):
#   imagegen             nginx + php-fpm on :8080 (default CMD); migrates on boot
#   imagegen-worker      php artisan queue:work   (submits to Pixelforge)
#   imagegen-scheduler   php artisan schedule:work (the reconciler, every minute)
#
# vendor/ and public/build are gitignored, so this must be a real image build,
# not the bind-mount pattern some apps on the host use.

############################################################
# Stage 1: Composer dependencies, production only
############################################################
FROM composer:2.8 AS vendor

WORKDIR /build

COPY composer.json composer.lock ./

# --no-scripts           artisan is not here yet
# --ignore-platform-reqs the composer image lacks some extensions; stage 3 has them
RUN composer install \
      --no-dev \
      --no-interaction \
      --no-progress \
      --no-scripts \
      --no-autoloader \
      --prefer-dist \
      --ignore-platform-reqs

COPY . .

RUN composer dump-autoload --no-dev --optimize --no-scripts

############################################################
# Stage 2: Front-end bundle
############################################################
# Needs PHP as well as Node: the Wayfinder Vite plugin runs
# `php artisan wayfinder:generate` to write the typed route helpers the
# pages import. Debian (glibc) rather than Alpine, for Vite+'s native binaries.
FROM php:8.4-cli-bookworm AS assets

COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

WORKDIR /build

COPY package.json package-lock.json ./
RUN npm ci

COPY --from=vendor /build ./

# artisan boots the app to list routes: it needs these directories, not a
# database or an APP_KEY.
RUN mkdir -p bootstrap/cache storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
 && npm run build

############################################################
# Stage 3: Runtime
############################################################
FROM serversideup/php:8.4-fpm-nginx-alpine

USER root

# bcmath speeds up brick/math (money is exact integer and decimal arithmetic);
# pdo_pgsql for Postgres; gd re-saves uploaded reference images as WebP, and exif
# reads which way up a phone photo goes. install-php-extensions skips any already present.
RUN install-php-extensions bcmath intl pdo_pgsql gd exif

# SSL_MODE=off            captain-nginx terminates TLS; serve plain HTTP
# AUTORUN_ENABLED=false   our own boot steps, so migrations run on web only
# HEALTHCHECK_PATH=/up    registered in bootstrap/app.php
# Request size limits      just above the 5 MB reference upload (default 100M each), so
#                          a bigger body is refused before it is written to disk
ENV SSL_MODE=off \
    AUTORUN_ENABLED=false \
    PHP_OPCACHE_ENABLE=1 \
    PHP_MEMORY_LIMIT=256M \
    PHP_UPLOAD_MAX_FILE_SIZE=6M \
    PHP_POST_MAX_SIZE=8M \
    NGINX_CLIENT_MAX_BODY_SIZE=8M \
    MIGRATE_ON_BOOT=true \
    HEALTHCHECK_PATH=/up \
    APP_ENV=production \
    APP_DEBUG=false \
    DB_CONNECTION=pgsql \
    LOG_CHANNEL=stderr

HEALTHCHECK --start-period=2m --interval=10s --timeout=5s --retries=3 \
    CMD curl -fsS "http://localhost:8080${HEALTHCHECK_PATH}" || exit 1

COPY --chown=www-data:www-data . /var/www/html
COPY --from=vendor --chown=www-data:www-data /build/vendor /var/www/html/vendor
COPY --from=assets --chown=www-data:www-data /build/public/build /var/www/html/public/build

COPY docker/entrypoint.d/ /etc/entrypoint.d/
RUN chmod +x /etc/entrypoint.d/*.sh

WORKDIR /var/www/html

# storage/ and bootstrap/cache are dockerignored, so the skeleton is built here.
# package:discover reads no env and belongs at build time; config:cache reads
# env and must NOT run here (it would freeze DB_HOST and the Pixelforge keys).
RUN mkdir -p \
      storage/app/public \
      storage/framework/cache/data \
      storage/framework/sessions \
      storage/framework/views \
      storage/logs \
      bootstrap/cache \
 && php artisan package:discover --ansi \
 && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 8080
