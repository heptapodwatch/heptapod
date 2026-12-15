#!/bin/sh
set -eu
# Artisan writes its package/service manifests below /tmp/heptapod; create it before the first Artisan call.
mkdir -p "$LARAVEL_STORAGE_PATH/framework/cache" "$LARAVEL_STORAGE_PATH/framework/sessions" "$LARAVEL_STORAGE_PATH/framework/views" "$LARAVEL_STORAGE_PATH/logs"
worker_ini_scan_dir="${PHP_INI_SCAN_DIR:-}:/app/docker/prod/worker-ini"
export HEPTAPOD_WORKER_PHP_INI_SCAN_DIR="$worker_ini_scan_dir"
case "${HEPTAPOD_ROLE:-web}" in
    worker|scheduler|engine) export PHP_INI_SCAN_DIR="$worker_ini_scan_dir" ;;
esac
# The Rust check engine shares this image and its environment. It starts no migrations or caches; its only Artisan call
# is the system issue evaluation while the scheduler is stale, a CLI child without its own OPcache (worker-ini).
if [ "${HEPTAPOD_ROLE:-web}" = engine ]; then exec heptapod-engine run; fi
case "${HEPTAPOD_ROLE:-web}" in
    web) ;;
    worker)
        # Fail before supervisord starts when the container cap is below the worker pools' memory budget.
        php artisan heptapod:worker-memory --programs=/tmp/heptapod/workers.conf
        set -- sh /app/docker/prod/supervisord.sh ;;
    scheduler) set -- sh /app/docker/prod/scheduler.sh ;;
    reverb) set -- php artisan reverb:start --host=0.0.0.0 --port=8080 ;;
    all-in-one-worker)
        # The scheduler shares this container; it counts against the budget.
        php artisan heptapod:worker-memory --all-in-one --programs=/tmp/heptapod/workers.conf
        set -- sh /app/docker/prod/supervisord.sh ;;
    *) echo "Unknown HEPTAPOD_ROLE: $HEPTAPOD_ROLE" >&2; exit 1 ;;
esac
if [ "${RUN_MIGRATIONS:-0}" = 1 ]; then
    php /app/docker/prod/migrate.php
    # Upgrade step: relabel stored findings under the current link policy before the app is healthy, so no worker evaluates legacy rows.
    php artisan heptapod:reclassify-links --policy=2 --no-interaction
    php artisan heptapod:notifications:attention --no-interaction
fi
exec docker-php-entrypoint "$@"
