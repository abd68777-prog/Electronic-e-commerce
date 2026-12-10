#!/usr/bin/env bash
# Smart Life API — production deploy on a Docker host (compose.prod.yaml).
#
#   ./deploy.sh
#
# Run from the repo on the server, with the production .env next to it (or APP_ENV_FILE=...).
# Stops at the first failing step. Steps:
#   1. git pull (fast-forward only)
#   2. build the images: composer install --no-dev --optimize-autoloader happens in the
#      Dockerfile's vendor/prod stages, and public/ is copied into the web image
#   3. maintenance mode on the running app (php artisan down --retry=15), if it is running
#   4. php artisan migrate --force, in a one-off container of the new image
#   5. start the new containers: their entrypoint caches config, routes and events
#   6. php artisan queue:restart, then php artisan up
#
# Product images and the ShamCash QR are on Cloudinary (MEDIA_DRIVER=cloudinary) and private
# files (receipts, CR images) on the storage-app volume, so no storage:link is needed.
set -euo pipefail

main() {
    cd "$(dirname "$0")"

    local compose=(docker compose -f compose.prod.yaml)

    # The explicit migrate step below runs it once, while the site is down.
    export RUN_MIGRATIONS=false

    echo "==> git pull"
    git pull --ff-only

    echo "==> build images"
    "${compose[@]}" build app web

    echo "==> maintenance mode"
    if "${compose[@]}" ps --status running --services | grep -qx app; then
        "${compose[@]}" exec -T app php artisan down --retry=15
    else
        echo "    app is not running (first deploy): skipped"
    fi

    echo "==> database"
    "${compose[@]}" up -d --wait mysql
    "${compose[@]}" run --rm --no-deps app php artisan migrate --force

    echo "==> start containers"
    "${compose[@]}" up -d --remove-orphans

    echo "==> queue restart, site up"
    "${compose[@]}" exec -T app php artisan queue:restart
    "${compose[@]}" exec -T app php artisan up

    echo "==> done"
}

main "$@"
