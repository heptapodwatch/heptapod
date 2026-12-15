#!/bin/sh
set -eu
case "${HEPTAPOD_ROLE:-web}" in
    web) exec curl -fsS http://localhost:8080/up ;;
    scheduler) exec pgrep -f '^sh /app/docker/prod/scheduler.sh$' ;;
    reverb) exec php -r 'exit((int) !@fsockopen("127.0.0.1", 8080));' ;;
    # The engine touches this file after every successful dispatcher tick, which records its heartbeat.
    engine) test "$(($(date +%s) - $(stat -c %Y /tmp/heptapod-engine-tick)))" -lt 60 ;;
    worker|all-in-one-worker)
        # Every supervised process must be RUNNING, or STARTING: supervisord restarts a queue worker after each memory
        # or timeout exit. A start that keeps failing ends in FATAL, which stops the container instead.
        # supervisorctl exits nonzero whenever a process is not RUNNING; the states decide.
        states=$(supervisorctl -c "$(dirname -- "$0")/supervisord.conf" status) || true
        printf '%s\n' "$states" | awk '$2 != "RUNNING" && $2 != "STARTING" { failed = 1 } END { exit (failed || NR == 0) }'
        ;;
    *) echo "Unsupported healthcheck role: $HEPTAPOD_ROLE" >&2; exit 1 ;;
esac
