#!/bin/sh
# Production entrypoint: cache config, routes and events with the runtime environment,
# optionally run migrations, then start the given command (php-fpm, queue:work, ...).
set -e

php artisan config:cache
php artisan route:cache
php artisan event:cache

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
fi

exec "$@"
