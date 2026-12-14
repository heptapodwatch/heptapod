#!/bin/sh
set -u
# The scheduler role: like `php artisan schedule:work`, start one `schedule:run` at every minute boundary without waiting
# for the previous one (a slow hourly task must not hold back the minute tasks; withoutOverlapping guards each task), but
# with no PHP process resident between the runs. On SIGTERM it starts no new run and waits for the running ones.
cd "$(dirname -- "$0")/../.." || exit
# A hung run is stopped after an hour, with every process it started.
run_timeout_seconds=3600
stopping=0
sleeper=
# sleep runs on the monotonic clock and date on the wall clock: a slewed or leap second can wake twice in one minute.
last_minute=$(($(date +%s) / 60))
trap 'stopping=1; [ -z "$sleeper" ] || kill "$sleeper" 2>/dev/null' TERM INT
while [ "$stopping" = 0 ]; do
    # Waiting on a background sleep lets the trap run at once.
    sleep "$((60 - $(date +%s) % 60))" &
    sleeper=$!
    wait "$sleeper"
    sleeper=
    # dash keeps finished background jobs in its job table until they are reported.
    jobs >/dev/null
    [ "$stopping" = 0 ] || break
    minute=$(($(date +%s) / 60))
    [ "$minute" != "$last_minute" ] || continue
    last_minute=$minute
    (
        timeout --kill-after=30 "$run_timeout_seconds" php artisan schedule:run --no-interaction
        status=$?
        [ "$status" = 0 ] || echo "scheduler: schedule:run exited with status $status" >&2
    ) &
done
# A repeated stop signal must not cut the drain short.
trap '' TERM INT
wait
