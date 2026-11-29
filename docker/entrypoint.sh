#!/bin/sh
# Container entrypoint. Roles: app (php-fpm) | worker (background jobs) | scheduler (daily maintenance)
# | console <args> (one-off bin/console command).
set -eu

role="${1:-app}"
[ "$#" -gt 0 ] && shift

wait_for_database() {
    tries=0
    until php bin/console dbal:run-sql -q "SELECT 1" >/dev/null 2>&1; do
        tries=$((tries + 1))
        if [ "$tries" -ge 60 ]; then
            echo "Database not reachable after 60s - giving up." >&2
            exit 1
        fi
        sleep 1
    done
}

require_secrets() {
    if [ -z "${APP_SECRET:-}" ] || [ -z "${APP_ENCRYPTION_KEYS:-}" ]; then
        echo "APP_SECRET and APP_ENCRYPTION_KEYS must be set (run docker/init-env.sh)." >&2
        exit 1
    fi
}

mkdir -p var/storage var/log

case "$role" in
    app)
        require_secrets
        wait_for_database
        php bin/console cache:warmup --no-interaction
        if [ "${RUN_MIGRATIONS:-1}" = "1" ]; then
            php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
        fi
        exec php-fpm --nodaemonize
        ;;
    worker)
        require_secrets
        wait_for_database
        php bin/console cache:warmup --no-interaction
        # Restarts itself hourly / on memory growth; the container restart policy brings it back.
        exec php bin/console messenger:consume async --time-limit=3600 --memory-limit=256M --no-interaction -vv
        ;;
    scheduler)
        require_secrets
        wait_for_database
        php bin/console cache:warmup --no-interaction
        interval="${MAINTENANCE_INTERVAL_SECONDS:-86400}"
        while true; do
            php bin/console app:maintenance --no-interaction || echo "Maintenance run failed" >&2
            php bin/console app:audit:verify --no-interaction || echo "AUDIT LOG INTEGRITY CHECK FAILED" >&2
            sleep "$interval"
        done
        ;;
    console)
        exec php bin/console "$@"
        ;;
    *)
        exec "$role" "$@"
        ;;
esac