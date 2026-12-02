#!/bin/sh
set -eu
# Runs the worker pools (and, in the all-in-one-worker role, the dispatcher and scheduler) under supervisord.
marker=/tmp/heptapod/fatal
programs=/tmp/heptapod/workers.conf
# supervisord only warns about a missing include and would then run nothing while reporting healthy.
[ -s "$programs" ] || { echo "Missing $programs; render it with php artisan heptapod:worker-memory --programs=$programs" >&2; exit 1; }
rm -f "$marker"
supervisord -c "$(dirname -- "$0")/supervisord.conf" &
supervisor_pid=$!
# supervisord loses a SIGTERM that reaches a program between fork and exec (the child still runs supervisord's own
# handler then) and waits the full stopwaitsecs for that idle worker. While supervisord stops, repeat TERM to the queue
# workers it started; one that already has it just keeps draining its job, and job subprocesses are not signalled.
resender=
start_resender() {
    [ -z "$resender" ] || return 0
    (
        while kill -0 "$supervisor_pid" 2>/dev/null; do
            sleep 5
            pkill -TERM -P "$supervisor_pid" -f 'artisan queue:work' || true
        done
    ) &
    resender=$!
}
# A signal can race with normal child exit; there is nothing to forward then.
interrupted=0
trap 'interrupted=1; start_resender; kill -TERM "$supervisor_pid" 2>/dev/null || true' TERM INT
while true; do
    interrupted=0
    if wait "$supervisor_pid"; then
        status=0
        break
    else
        status=$?
        # Repeat an interrupted wait even if the child has already exited.
        [ "$interrupted" = 1 ] || break
    fi
done
[ -z "$resender" ] || kill "$resender" 2>/dev/null || true
[ ! -f "$marker" ] || exit 70
exit "$status"
