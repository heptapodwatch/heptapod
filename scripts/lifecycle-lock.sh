#!/bin/sh
# Shared names are consumed by the scripts that source this file, which set release_dir.
# Container shell fragments expand in the container.
# shellcheck disable=SC2034,SC2016,SC2154
# All host lifecycle entry points use the same kernel-held lock, including after a crash.
lifecycle_prefix=heptapod
lifecycle_dir=.$lifecycle_prefix
component_label=com.$lifecycle_prefix.component
restore_volume_label=com.$lifecycle_prefix.restore-run
rollback_repository=$lifecycle_prefix-rollback
local_repository=$lifecycle_prefix-local
prepare_stop_seconds=1245

# Flysystem resolves separators and dot segments. Reserve case/space variants as well so a later name normalisation cannot expose lifecycle archives to daily cleanup.
normalize_backup_path() {
    printf '%s' "$1" | tr '\\' '/' | awk -F/ '
        { for (i=1; i<=NF; i++) {
            if ($i == "" || $i == ".") continue;
            if ($i == "..") { if (n>0) n--; continue; }
            part=tolower($i); gsub(/[[:space:]_]+/, "-", part); components[++n]=part;
        }}
        END { for (i=1; i<=n; i++) printf "%s%s", (i>1?"/":""), components[i]; }'
}

validate_backup_name() {
    backup_namespace=$(normalize_backup_path "$1")
    if [ -z "$backup_namespace" ]; then
        echo 'APP_NAME must resolve to a non-empty backup name; inspect it with grep -n APP_NAME .env.prod and choose another APP_NAME: https://heptapod.watch/docs/running-it/backups/' >&2
        return 1
    fi
    if [ "$backup_namespace" = upgrade-lifecycle ]; then
        echo 'APP_NAME resolves to reserved backup name upgrade-lifecycle; inspect it with grep -n APP_NAME .env.prod and choose another APP_NAME: https://heptapod.watch/docs/running-it/backups/' >&2
        return 1
    fi
    backup_root=$(printf '%s' "${2-/backups}" | tr '\\' '/')
    # Production app processes resolve relative local disks from /app, not from the host checkout.
    case "$backup_root" in /*) ;; *) backup_root="/app/$backup_root" ;; esac
    daily_backup_directory="/$(normalize_backup_path "$backup_root/$backup_namespace")"
    lifecycle_backup_directory=/backups/upgrade-lifecycle
    backup_overlap=false
    case "$daily_backup_directory/" in "$lifecycle_backup_directory/"*) backup_overlap=true ;; esac
    case "$lifecycle_backup_directory/" in "$daily_backup_directory/"*) backup_overlap=true ;; esac
    if [ "$backup_overlap" = true ]; then
        echo 'Daily backup directory overlaps reserved /backups/upgrade-lifecycle; inspect with grep -nE "APP_NAME|BACKUP_PATH" .env.prod and choose another value: https://heptapod.watch/docs/running-it/backups/' >&2
        return 1
    fi
}

# A release bundle install keeps .env.prod and .heptapod in its instance root, each release in releases/<tag>,
# current -> releases/<tag>, and one root symlink <entry> -> current/<entry> per top-level bundle entry.
# A Git checkout is its own instance root. Callers set release_dir to their own release, resolved once from
# their canonical path, and source helpers only from it, so one run never mixes the files of two releases.
enter_instance_root() {
    instance_root=$release_dir
    if [ -f "$release_dir/RELEASE" ]; then
        if [ "$(basename -- "$(dirname -- "$release_dir")")" != releases ]; then
            echo "Refusing $release_dir: a release bundle runs from releases/<tag> below its installation directory, as the one-line installer publishes it. Nothing was changed. Run curl -fsSL https://heptapod.watch/install.sh | sudo bash -s -- --domain monitor.example.com instead: https://heptapod.watch/docs/getting-started/install/" >&2
            exit 1
        fi
        instance_root=$(dirname -- "$(dirname -- "$release_dir")")
    fi
    cd "$instance_root" || exit 1
    if [ -e .git ] && { [ -e current ] || [ -L current ]; }; then
        echo "Refusing $PWD: it holds both a Git checkout (.git) and a release folder link (current). Inspect with ls -ld .git current and remove the one this installation does not use. Nothing was changed. See https://heptapod.watch/docs/running-it/updating/" >&2
        exit 1
    fi
    # Read-only before any write; acquire_lifecycle_lock checks again under the lock.
    if [ "$release_dir" != "$PWD" ]; then check_release_links; fi
}

owned_by_us() {
    [ "$(stat -c %u "$1")" = 0 ] || [ "$(stat -c %u "$1")" = "$(id -u)" ]
}

release_entries() {
    sed 's|^\./||; s|/.*||' "$1/MANIFEST" | LC_ALL=C sort -u
}

# Under the lock: current names this script's release, and every top-level entry of its MANIFEST is reached
# through a root symlink current/<entry> owned by root or this user.
check_release_links() {
    if ! [ -L current ] || ! owned_by_us current || [ "$(readlink current)" != "releases/${release_dir##*/}" ]; then
        echo "Refusing $PWD/current: expected a symlink to releases/${release_dir##*/}, the release of this script, owned by root or you. Run the lifecycle scripts as $PWD/scripts/<name>.sh. Nothing was changed. See https://heptapod.watch/docs/running-it/updating/" >&2
        exit 1
    fi
    for release_entry in $(release_entries "$release_dir"); do
        if ! [ -L "$release_entry" ] || ! owned_by_us "$release_entry" || [ "$(readlink "$release_entry")" != "current/$release_entry" ]; then
            echo "Refusing $PWD/$release_entry: expected a symlink to current/$release_entry owned by root or you. Nothing was changed. Inspect with ls -ld -- $(shell_quote "$PWD/$release_entry") and restore the expected link. See https://heptapod.watch/docs/running-it/updating/" >&2
            exit 1
        fi
    done
}

acquire_lifecycle_lock() {
    command -v flock >/dev/null 2>&1 || { echo 'flock (util-linux) is required for install/upgrade/rollback; install util-linux with your package manager and check command -v flock before rerunning: https://heptapod.watch/docs/running-it/hetzner/#other-linux-distributions' >&2; exit 1; }
    umask 077
    # A planted symlink would redirect chmod, the lock file or a bundle publication outside the installation.
    state_paths="$lifecycle_dir $lifecycle_dir/lifecycle.lock"
    if [ "$release_dir" != "$PWD" ]; then state_paths="$state_paths releases"; fi
    for state_path in $state_paths; do
        if [ -L "$state_path" ] || { [ -e "$state_path" ] && ! owned_by_us "$state_path"; }; then
            echo "Refusing $PWD/$state_path: it is a symlink or owned by another user. Nothing was changed. Inspect with ls -ld -- $(shell_quote "$PWD/$state_path") and correct its type or ownership before rerunning: https://heptapod.watch/docs/running-it/updating/" >&2
            exit 1
        fi
    done
    mkdir -p "$lifecycle_dir"
    chmod 700 "$lifecycle_dir"
    # Handoff: the hosted installer passes this lock already held on fd 9.
    # Reopening fd 9 would release it, and a child holding a second descriptor would block on its parent.
    lock_handoff=${HEPTAPOD_LIFECYCLE_LOCK_FD:-}
    unset HEPTAPOD_LIFECYCLE_LOCK_FD
    if ! [ "$lock_handoff" = 9 ] || [ "$(readlink -f "/proc/$$/fd/9")" != "$(readlink -f "$lifecycle_dir/lifecycle.lock")" ]; then
        exec 9>"$lifecycle_dir/lifecycle.lock"
    fi
    flock -n 9 || { echo 'Another install/upgrade/rollback is running; lifecycle lock held. Wait for it to finish, then run the command again: https://heptapod.watch/docs/running-it/updating/' >&2; exit 1; }
    # Only a lock holder swaps current, so from here on it stays this release.
    if [ "$release_dir" != "$PWD" ]; then check_release_links; fi
}

shell_quote() {
    printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")"
}

# Fsync the file before rename, then its directory before a data-changing step.
persist_lifecycle_file() {
    command -v sync >/dev/null 2>&1 || { echo 'sync (coreutils) is required for durable lifecycle state.' >&2; return 1; }
    sync "$1.tmp" || return 1
    mv "$1.tmp" "$1" || return 1
    sync "$(dirname -- "$1")" || return 1
}

print_artisan_up_command() {
    printf 'cd %s && COMPOSE_PROJECT_NAME=%s docker compose --env-file %s exec -T app php artisan up\n' "$(shell_quote "$PWD")" "$(shell_quote "$1")" "$(shell_quote "$PWD/.env.prod")" >&2
}

# Releases before the worker rename ran the queue workers as the Compose service horizon, which the current Compose
# model no longer names. Prints the IDs of that service's containers in the Compose project given as first argument,
# one per line: all of them, or with "service" only the service container (no retained docker compose run one-offs).
legacy_worker_containers() {
    if [ "${2:-all}" = service ]; then
        docker ps -aq --filter "label=com.docker.compose.project=$1" --filter label=com.docker.compose.oneoff=False --filter label=com.docker.compose.service=horizon
    else
        docker ps -aq --filter "label=com.docker.compose.project=$1" --filter label=com.docker.compose.service=horizon
    fi
}

# Stops each running legacy worker with the worker drain grace: up --remove-orphans would give it only 10 seconds and
# kill a running crawl. A failed lookup or inspection fails, so no orphan removal follows an unknown state.
stop_legacy_worker() {
    legacy_containers=$(legacy_worker_containers "$1") || return 1
    for legacy_container in $legacy_containers; do
        legacy_running=$(docker inspect --format '{{.State.Running}}' "$legacy_container") || return 1
        [ "$legacy_running" = true ] || continue
        echo "Stopping the legacy horizon worker container $legacy_container; it drains running jobs for up to 1275 seconds."
        docker stop --time 1275 "$legacy_container" || return 1
    done
}

# Releases before the engine ran every check ran the PHP dispatcher as the Compose service dispatcher, which the current
# Compose model no longer names. Prints the IDs of that service's containers in the Compose project given as first argument.
legacy_service_containers() {
    docker ps -aq --filter "label=com.docker.compose.project=$1" --filter label=com.docker.compose.oneoff=False --filter "label=com.docker.compose.service=$2"
}

# Stops a running legacy PHP dispatcher; it only claims checks, so its 15 s stop grace is enough. The swap's
# up --remove-orphans then removes the container.
stop_legacy_dispatcher() {
    legacy_containers=$(legacy_service_containers "$1" dispatcher) || return 1
    for legacy_container in $legacy_containers; do
        docker stop --time 15 "$legacy_container" || return 1
    done
}

# A killed host CLI can leave its one-shot container writing. Never race it with recovery.
guard_preparation_container() {
    guard_state=$1
    guard_script=$2
    guard_flag=$3
    [ -f "$guard_state/prepare-container" ] || return 0
    prepare_container=$(cat "$guard_state/prepare-container")
    container_names=$(docker ps -a --format '{{.Names}}')
    prepare_exists=false
    if printf '%s\n' "$container_names" | grep -qxF "$prepare_container"; then
        prepare_exists=true
        prepare_running=$(docker inspect --format '{{.State.Running}}' "$prepare_container")
        if [ "$prepare_running" = true ]; then
            echo "Preparation container $prepare_container is still running. Refusing concurrent prepare/restore. Stop it gracefully, then rerun:" >&2
            printf "docker stop --time %s '%s'\n" "$prepare_stop_seconds" "$prepare_container" >&2
            printf "cd '%s' && '%s' %s\n" "$PWD" "$guard_script" "$guard_flag" >&2
            exit 1
        fi
    fi
    case "$prepare_container" in ''|*[!a-zA-Z0-9_.-]*) echo 'Invalid recorded preparation name.' >&2; exit 1 ;; esac
    # PostgreSQL can finish a statement after its client/container exits, retaining the advisory lock.
    owned_pids=$(dc exec -T postgres sh -ec 'exec psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres -Atc "$1"' sh "SELECT pid FROM pg_stat_activity WHERE application_name = '$prepare_container' AND pid <> pg_backend_pid()")
    if [ -n "$owned_pids" ]; then
        pids_csv=$(printf '%s\n' "$owned_pids" | paste -sd,)
        printf '%s\n' "$pids_csv" | grep -Eq '^[0-9]+(,[0-9]+)*$' || { echo 'Invalid owned PostgreSQL PID list.' >&2; exit 1; }
        guard_project=$(cat "$guard_state/previous/project")
        guard_files=$(paste -sd: "$guard_state/previous/compose.files")
        terminate_sql="SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid IN ($pids_csv) AND application_name = '$prepare_container'"
        echo "Owned PostgreSQL preparation sessions still exist: $pids_csv ($prepare_container). No automatic termination. Explicitly terminate only those sessions, then rerun:" >&2
        printf 'cd %s && COMPOSE_PROJECT_NAME=%s COMPOSE_FILE=%s docker compose --project-directory %s --env-file %s exec -T postgres sh -ec %s sh %s\n' "$(shell_quote "$PWD")" "$(shell_quote "$guard_project")" "$(shell_quote "$guard_files")" "$(shell_quote "$PWD")" "$(shell_quote "$guard_state/previous/.env.prod")" "$(shell_quote 'exec psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres -c "$1"')" "$(shell_quote "$terminate_sql")" >&2
        printf "cd '%s' && '%s' %s\n" "$PWD" "$guard_script" "$guard_flag" >&2
        exit 1
    fi
    if [ "$prepare_exists" = true ]; then docker rm "$prepare_container"; fi
}

# Each step of the optional host agent (its token run, its start) ends within this many seconds; the token command also
# limits its own database waits (ProvisionHostAgentCommand).
host_agent_timeout_seconds=60

# The host agent (System → Server, the host-agent profile) never blocks an install, upgrade or rollback. Called with the
# compose command, not a shell function, once the core services are up and maintenance has ended: a one-off run writes
# its token (the host-agent-token service), then the agent is (re)started on its own, so it reads that token. Nothing
# waits on it; a failure or a timeout is one warning line, the caller goes on, and System → Server shows "No report". A
# release whose compose file has no host agent has nothing to start. This is the one command that (re)starts it.
start_host_agent() {
    "$@" --profile host-agent config --services 2>/dev/null | grep -qx host-agent || return 0
    host_agent_step "$@" --profile host-agent run --rm --no-deps -T host-agent-token &&
        host_agent_step "$@" --profile host-agent up -d --no-deps --force-recreate host-agent && return 0
    printf 'WARNING: the host agent (System → Server) did not start; Heptapod runs without it and shows "No report" there: %s\n' \
        "$host_agent_failure" >&2
}

# One step of start_host_agent under its time limit; on failure, host_agent_failure names why in one line.
host_agent_step() {
    host_agent_output=$(timeout --kill-after=10 "$host_agent_timeout_seconds" "$@" 2>&1) && return 0
    host_agent_status=$?
    if [ "$host_agent_status" -eq 124 ] || [ "$host_agent_status" -eq 137 ]; then
        host_agent_failure="no result within $host_agent_timeout_seconds s"
    else
        host_agent_failure=$(printf '%s\n' "$host_agent_output" | awk 'NF { last = $0 } END { print last }')
    fi
    return 1
}
