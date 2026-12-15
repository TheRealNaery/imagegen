#!/bin/sh
# Run migrations on boot, on the WEB app only.
#
# MIGRATE_ON_BOOT=false on imagegen-worker and imagegen-scheduler: Laravel's
# migrator takes no cross-process lock, so three containers booting together
# would race through the same migrations.
#
# If the database is unreachable this fails the boot on purpose: better that
# CapRover restarts the container than it serves code against the wrong schema.
set -e

if [ "${MIGRATE_ON_BOOT:-true}" != "true" ]; then
    echo "[imagegen] MIGRATE_ON_BOOT is not 'true'; skipping migrations."
    exit 0
fi

cd /var/www/html
php artisan migrate --force --no-interaction
