#!/bin/sh
# Build Laravel's runtime caches once the real environment exists.
#
# Runs on every container boot (web, worker and scheduler) before the CMD.
# config:cache cannot run at image-build time: it bakes env() values, so a
# build-time cache would freeze DB_HOST, APP_URL and the Pixelforge keys at
# their Dockerfile defaults and no later CapRover env change would apply.
set -e

cd /var/www/html

# Without APP_KEY the container would boot and /up would answer 200 while every
# session broke. Fail loudly instead.
if [ -z "${APP_KEY:-}" ]; then
    echo "[imagegen] FATAL: APP_KEY is not set (php artisan key:generate --show)." >&2
    exit 1
fi

mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs

echo "[imagegen] building config, route, view and event caches..."
php artisan config:cache --no-interaction
php artisan route:cache  --no-interaction
php artisan view:cache   --no-interaction
php artisan event:cache  --no-interaction
echo "[imagegen] caches built."
