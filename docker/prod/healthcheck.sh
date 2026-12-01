#!/bin/sh
set -eu
case "${HEPTAPOD_ROLE:-web}" in
    web) exec curl -fsS http://localhost:8080/up ;;
    dispatcher) exec pgrep -f '^php artisan heptapod:dispatch$' ;;
    scheduler) exec pgrep -f '^php artisan schedule:work$' ;;
    reverb) exec php -r 'exit((int) !@fsockopen("127.0.0.1", 8080));' ;;
    worker|all-in-one-worker)
        # Every supervised process, including the FATAL listener, must be RUNNING.
        states=$(supervisorctl -c "$(dirname -- "$0")/supervisord.conf" status) || exit 1
        printf '%s\n' "$states" | awk '$2 != "RUNNING" { failed = 1 } END { exit (failed || NR == 0) }'
        ;;
    *) echo "Unsupported healthcheck role: $HEPTAPOD_ROLE" >&2; exit 1 ;;
esac
