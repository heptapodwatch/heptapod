#!/bin/sh
# Container shell fragments expand their variables inside the container.
# shellcheck disable=SC2016
set -eu
# Rerun by the canonical path first: through current, a concurrent swap could mix this body with another release's helpers.
script=$(readlink -f -- "$0")
[ "$0" = "$script" ] || exec sh "$script" "$@"
# Nothing here reads stdin, but "docker compose exec -T" passes it on: a script piped in by the caller
# (ssh host sh -s < script) would lose its remaining lines to a container.
exec < /dev/null
release_dir=${script%/scripts/*}
dc() { docker compose --env-file .env.prod "$@"; }
# shellcheck source=scripts/lifecycle-lock.sh
. "$release_dir/scripts/lifecycle-lock.sh"
enter_instance_root
acquire_lifecycle_lock
# shellcheck source=scripts/release-image.sh
. "$release_dir/scripts/release-image.sh"
build=false
resume=false
target_tag=
staged_revision=
usage='Usage: ./scripts/upgrade.sh [--to TAG|--build|--resume]'
case "${1:-}" in
    --help|-h)
        cat <<'HELP'
Usage: ./scripts/upgrade.sh [--to TAG|--build|--resume]

Release bundle installs (no Git): without arguments, upgrade to the latest
release; --to TAG selects one. Both download and verify the release bundle,
publish it as releases/TAG, point current at it (never touching .env.prod,
.heptapod or volumes), then continue with the new release's
upgrade.sh --staged REVISION. TAG is vX.Y.Z. The deployed release is a no-op;
an installed but undeployed one continues its upgrade; an older one is refused
(downgrades restore a backup). An interrupted publication leaves current
unchanged; the next run starts it again.

Git checkouts: run git fetch --tags && git checkout TAG first; HEAD selects the
release. --build makes a source build of the checkout instead.

--resume finishes the recorded interrupted upgrade without preparing it again.
Requires Docker Compose v5, flock, jq and Linux coreutils sync; bundle
downloads also need curl and tar.
HELP
        exit 0 ;;
    '') ;;
    --build) build=true ;;
    --resume) resume=true ;;
    --to)
        [ "$#" -eq 2 ] || { echo "$usage" >&2; exit 1; }
        validate_release_tag "$2"
        target_tag=$2; shift ;;
    --staged)
        if [ "$#" -ne 2 ] || ! printf '%s\n' "$2" | grep -Eq '^[a-f0-9]{40}$'; then
            echo '--staged requires the full 40-character REVISION of the bundle files in place' >&2; exit 1
        fi
        staged_revision=$2; shift ;;
    *) echo "$usage" >&2; exit 1 ;;
esac
[ "$#" -le 1 ] || { echo 'Too many arguments' >&2; exit 1; }
bundle_install=false
if [ "$release_dir" != "$PWD" ]; then
    bundle_install=true
    [ "$build" = false ] || { echo '--build needs a Git checkout; release bundle installs upgrade to published images.' >&2; exit 1; }
    if [ -n "$staged_revision" ] && [ "$(cat REVISION)" != "$staged_revision" ]; then
        echo "--staged $staged_revision does not match REVISION $(cat REVISION); rerun ./scripts/upgrade.sh to publish the release again." >&2
        exit 1
    fi
elif command -v git >/dev/null 2>&1 && git rev-parse HEAD >/dev/null 2>&1; then
    if [ -n "$target_tag" ] || [ -n "$staged_revision" ]; then
        echo 'This is a Git checkout: run git fetch --tags && git checkout <tag> first, then ./scripts/upgrade.sh without arguments.' >&2
        exit 1
    fi
    [ "$resume" = true ] || echo 'Git checkout: upgrading to HEAD. To select a release, run git fetch --tags && git checkout <tag> first.'
else
    echo 'Upgrades need a Git checkout of the release or a release bundle install (current -> releases/<tag>, as the one-line installer creates it). See docs/deploy/operations.md.' >&2
    exit 1
fi
state="$PWD/$lifecycle_dir/upgrade"
previous="$state/previous"
phase=
write_phase() {
    printf '%s\n' "$1" > "$state/phase.tmp" || return 1
    # A durable phase must never point at unflushed pins, backup metadata or previous snapshots.
    find "$state" -type f -exec sync {} + || return 1
    find "$state" -type d -exec sync {} + || return 1
    persist_lifecycle_file "$state/phase" || return 1
    phase=$1
}
recovery_commands() {
    echo "Upgrade stopped in phase $phase. Writers remain fenced; data may have changed." >&2
    if [ -f "$state/backup.env" ]; then
        recovery_backup=$(sed -n 's/^BACKUP_PATH=//p' "$state/backup.env")
        echo "Recorded backup: $recovery_backup (checksum in $state/backup.env)" >&2
    else
        recovery_backup=
        echo 'Recorded backup metadata is missing; no automatic restore command is safe.' >&2
    fi
    if [ -f "$state/release-intent" ]; then
        echo 'Release acceptance was attempted. Restoring the pre-upgrade backup would lose every write accepted since release. That is a manual operator decision outside this tool; fix forward only.' >&2
        print_artisan_up_command "$(cat "$previous/project")"
    elif [ -n "$recovery_backup" ]; then
        printf 'cd %s && %s --restore-backup %s\n' "$(shell_quote "$PWD")" "$(shell_quote "$PWD/scripts/rollback.sh")" "$(shell_quote "$recovery_backup")" >&2
    fi
    printf "# Fix the cause, then continue forward:\ncd '%s' && '%s/scripts/upgrade.sh' --resume\n" "$PWD" "$PWD" >&2
}
if [ -f "$state/phase" ]; then
    phase=$(cat "$state/phase")
    case "$phase" in
        committed|resumed|rolled-back) [ "$resume" = false ] || { echo "Cannot resume phase $phase" >&2; exit 1; } ;;
        preparing|swapping|starting-writers|releasing)
            if [ "$resume" = false ]; then recovery_commands; exit 1; fi ;;
        *)
            echo "Unfinished upgrade in phase $phase; recover the recorded old stack first:" >&2
            printf "cd '%s' && '%s/scripts/rollback.sh'\n" "$PWD" "$PWD" >&2
            exit 1 ;;
    esac
elif [ "$resume" = true ]; then
    echo 'No interrupted upgrade to resume.' >&2; exit 1
fi
# Bundle installs publish the release folder and point current at it while the old stack keeps serving, then
# run that release's own upgrade. From the swap on, current is the release whose scripts own .heptapod state.
if [ "$bundle_install" = true ] && [ "$resume" = false ] && [ -z "$staged_revision" ]; then
    command -v curl >/dev/null 2>&1 || { echo 'curl is required to download the release bundle.' >&2; exit 1; }
    [ -n "$target_tag" ] || target_tag=$(latest_release_tag)
    installed_tag=$(cat RELEASE)
    validate_release_tag "$installed_tag"
    if [ "$target_tag" = "$installed_tag" ]; then
        # Its files are in place, but a failed upgrade leaves the old images running: only a deployment counts.
        app_container=$(dc ps -q app)
        running_revision=
        if [ -n "$app_container" ]; then
            running_revision=$(docker inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$app_container")
        fi
        if [ "$running_revision" = "$(cat REVISION)" ] && { [ -z "$phase" ] || [ "$phase" = committed ]; }; then
            echo "Release $installed_tag is already deployed; nothing to upgrade."
            exit 0
        fi
        echo "Release $installed_tag is in place but not deployed (running revision ${running_revision:-none}); continuing its upgrade."
        export HEPTAPOD_LIFECYCLE_LOCK_FD=9
        exec "$release_dir/scripts/upgrade.sh" --staged "$(cat REVISION)"
    fi
    # Migrations only run forward: older code on the current schema is not a supported state.
    if release_tag_older "$target_tag" "$installed_tag"; then
        echo "Refusing to downgrade from $installed_tag to $target_tag. Returning to an older release means restoring a backup taken with it; see docs/deploy/operations.md." >&2
        exit 1
    fi
    publish_release "$target_tag"
    echo "Published $target_tag ($bundle_revision) as releases/$target_tag; continuing with its upgrade.sh."
    export HEPTAPOD_LIFECYCLE_LOCK_FD=9
    exec "$PWD/releases/$target_tag/scripts/upgrade.sh" --staged "$bundle_revision"
fi
if [ "$resume" = true ]; then
    COMPOSE_PROJECT_NAME=$(cat "$previous/project")
    export COMPOSE_PROJECT_NAME
fi
compose_environment=$(printf 'services:\n  environment:\n    image: scratch\n' |
    env -u COMPOSE_FILE docker compose --env-file .env.prod -f - config --environment)
validate_backup_name \
    "$(printf '%s\n' "$compose_environment" | awk '/^APP_NAME=/ {sub(/^APP_NAME=/, ""); print; found=1} END {if (!found) print "Heptapod"}')" \
    "$(printf '%s\n' "$compose_environment" | awk '/^BACKUP_PATH=/ {sub(/^BACKUP_PATH=/, ""); print; found=1} END {if (!found) print "/backups"}')"
compose_files=$(printf '%s\n' "$compose_environment" | sed -n 's/^COMPOSE_FILE=//p')
mentions=$(grep -cF COMPOSE_FILE .env.prod || [ "$?" = 1 ])
if [ "$mentions" -gt 1 ]; then
    echo 'Ambiguous COMPOSE_FILE in .env.prod; remove duplicate mentions' >&2
    exit 1
fi
if [ -z "$compose_files" ]; then
    echo 'Missing COMPOSE_FILE in .env.prod; rerun ./scripts/install.sh with your original flags (and COMPOSE_FILE exported if you use extra overrides) to persist the compose file list; it changes no other values' >&2
    exit 1
fi
if [ "${COMPOSE_FILE+x}" = x ] && [ "$COMPOSE_FILE" != "$compose_files" ]; then
    echo 'COMPOSE_FILE conflicts with .env.prod; unset it or export the identical file list' >&2
    exit 1
fi
export COMPOSE_FILE="$compose_files"

if [ "$build" = true ]; then
    HEPTAPOD_VERSION_BUILD=$(git describe --tags --always --dirty)
    export HEPTAPOD_VERSION_BUILD
fi
case "${COMPOSE_PROFILES:-}" in
    *'*'*) echo 'Wildcard COMPOSE_PROFILES is not supported; select browser or disabled explicitly.' >&2; exit 1 ;;
esac
# Resolve dotenv through Compose; browser services and dispatch must agree before freezing writers.
resolved=$(dc config --environment)
if [ "$build" = true ]; then
    expected_build_gb=$(printf '%s\n' "$resolved" | sed -n 's/^HEPTAPOD_BUILD_SIZE_GB=//p')
    expected_build_gb=${expected_build_gb:-6}
    case "$expected_build_gb" in
        *[!0-9]*|0*) echo 'HEPTAPOD_BUILD_SIZE_GB must be a positive integer (GiB)' >&2; exit 1 ;;
    esac
    build_cache_keep=$(printf '%s\n' "$resolved" | sed -n 's/^HEPTAPOD_BUILD_CACHE_KEEP=//p')
    build_cache_keep=${build_cache_keep:-5GB}
    required_kb=$(awk -v size="$expected_build_gb" 'BEGIN { printf "%.0f", 2 * size * 1024 * 1024 }')
else
    required_kb=12582912
fi
file_resolved=$(unset HEPTAPOD_BROWSER_ENABLED COMPOSE_PROFILES REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; dc config --environment)
for key in HEPTAPOD_BROWSER_ENABLED COMPOSE_PROFILES; do
    value=$(printf '%s\n' "$resolved" | sed -n "s/^$key=//p")
    file_value=$(printf '%s\n' "$file_resolved" | sed -n "s/^$key=//p")
    mentions=$(grep -cF "$key" .env.prod || [ "$?" = 1 ])
    if [ "$value" != "$file_value" ] || [ "$mentions" -gt 1 ]; then
        echo "Ambiguous $key in .env.prod or shell environment; remove duplicate mentions/overrides" >&2
        exit 1
    fi
    case "$key" in
        HEPTAPOD_BROWSER_ENABLED) browser=$file_value; browser_mentions=$mentions ;;
        COMPOSE_PROFILES) profiles=$file_value; profile_mentions=$mentions ;;
    esac
done
case "$profiles" in
    *'*'*) echo 'Wildcard COMPOSE_PROFILES is not supported; select browser or disabled explicitly.' >&2; exit 1 ;;
esac
# shellcheck source=scripts/check-disk.sh
. "$release_dir/scripts/check-disk.sh"
# Published release images already in the local store (pulled beforehand, or by a refused earlier run) need no pull
# space: only the backup share and the database copies are reserved. A legacy install without browser keys runs Lighthouse.
disk_minimum_kb=12582912
if [ "$build" = false ] && [ "$resume" = false ]; then
    release_checkout "$staged_revision"
    if [ "$browser" = false ]; then disk_browser=false; else disk_browser=true; fi
    if release_images_present "$disk_browser"; then
        disk_minimum_kb=6291456
        required_kb=$disk_minimum_kb
        echo "Disk preflight: the release images for $release_sha are already present locally; reserving 6 GiB backup headroom plus 2 x the database size, no image pull space."
    else
        echo "Disk preflight: reserving 6 GiB for the image pull and 6 GiB backup headroom plus 2 x the database size (the release images for $release_sha are not all present locally)."
    fi
fi
if [ "$resume" = false ]; then require_deployment_disk "$required_kb" "$disk_minimum_kb"; fi
# Releases up to v0.26.0 read HORIZON_MEMORY_LIMIT. Only one plain assignment of one of the two cap keys carries over
# unambiguously; refuse anything else before .env.prod changes.
cap_assignments() { grep -cE "^[[:space:]]*(export[[:space:]]+)?$1[[:space:]]*=" .env.prod || [ "$?" = 1 ]; }
cap_lines=$(($(cap_assignments HORIZON_MEMORY_LIMIT) + $(cap_assignments WORKER_MEMORY_LIMIT)))
plain_cap_lines=$(grep -cE '^(HORIZON|WORKER)_MEMORY_LIMIT=' .env.prod || [ "$?" = 1 ])
if [ "$cap_lines" -gt 1 ] || [ "$plain_cap_lines" != "$cap_lines" ]; then
    echo 'Ambiguous worker memory cap in .env.prod: keep a single WORKER_MEMORY_LIMIT=<size> line (no export, no HORIZON_MEMORY_LIMIT), then run the upgrade again.' >&2
    exit 1
fi
# Unset means "not decided yet" and gets this release's default list below; a set key, also an empty one, is the
# operator's decision and stays untouched.
engine_key_lines=$(cap_assignments HEPTAPOD_RUST_ENGINE_CHECK_TYPES)
if [ "$engine_key_lines" -gt 1 ] || [ "$(grep -cE '^HEPTAPOD_RUST_ENGINE_CHECK_TYPES=' .env.prod || [ "$?" = 1 ])" != "$engine_key_lines" ]; then
    echo 'Ambiguous HEPTAPOD_RUST_ENGINE_CHECK_TYPES in .env.prod: keep a single HEPTAPOD_RUST_ENGINE_CHECK_TYPES=<types> line (no export; empty keeps every check on PHP), then run the upgrade again.' >&2
    exit 1
fi
if [ "$browser_mentions" = 0 ] && [ "$profile_mentions" = 0 ]; then
    # Legacy installations always ran Lighthouse. Preserve that behavior explicitly.
    umask 077
    chmod 600 .env.prod
    printf '\nHEPTAPOD_BROWSER_ENABLED=true\nCOMPOSE_PROFILES=browser\n' >> .env.prod
    browser=true
else
    valid=false
    case ",$profiles," in
        *,browser,*) [ "$browser" != true ] || valid=true ;;
        *) [ "$browser" != false ] || valid=true ;;
    esac
    if [ "$browser_mentions" != 1 ] || [ "$profile_mentions" != 1 ] || [ "$valid" != true ]; then
        echo 'Inconsistent browser configuration: set HEPTAPOD_BROWSER_ENABLED=true with browser in COMPOSE_PROFILES, or false without browser. Configure both keys in .env.prod.' >&2
        exit 1
    fi
fi
# Validate the old dotenv before changing it; legacy installs have no Reverb credentials.
missing_reverb_keys=
for key in REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; do
    value=$(printf '%s\n' "$resolved" | sed -n "s/^$key=//p")
    file_value=$(printf '%s\n' "$file_resolved" | sed -n "s/^$key=//p")
    mentions=$(grep -cE "(^|[^[:alnum:]_])$key([^[:alnum:]_]|$)" .env.prod || [ "$?" = 1 ])
    if [ "$value" != "$file_value" ] || [ "$mentions" -gt 1 ]; then
        echo "Ambiguous $key in .env.prod or shell environment; remove duplicate mentions/overrides" >&2
        exit 1
    fi
    if [ -z "$file_value" ]; then
        if [ "$mentions" -ne 0 ]; then
            echo "Compose resolves $key empty but .env.prod mentions it; remove the definition to generate a value" >&2
            exit 1
        fi
        missing_reverb_keys="$missing_reverb_keys $key"
    fi
done
if [ -n "$missing_reverb_keys" ]; then
    command -v openssl >/dev/null
    umask 077
    chmod 600 .env.prod
    for key in $missing_reverb_keys; do
        printf '\n%s=%s\n' "$key" "$(openssl rand -hex 32)" >> .env.prod
    done
fi
# The EXIT handler resumes only while no candidate code has touched persistent data.
upgrade_exit() {
    status=$?
    trap - EXIT
    [ "$status" -ne 0 ] || return 0
    case "$phase" in
        recorded|candidate-ready)
            # The engine default may have rewritten .env.prod after the snapshot; the old stack keeps its own values.
            if ! cmp -s "$previous/.env.prod" .env.prod; then
                cp "$previous/.env.prod" .env.prod.recovery && chmod 600 .env.prod.recovery && mv .env.prod.recovery .env.prod && sync .env.prod ||
                    echo "WARNING: could not restore .env.prod; copy $previous/.env.prod back before the next start." >&2
            fi
            rm -f "$state/phase"
            echo 'Upgrade aborted before maintenance; old stack untouched.' >&2 ;;
        freezing|frozen|pinned)
            if cp "$previous/.env.prod" .env.prod.recovery && chmod 600 .env.prod.recovery && mv .env.prod.recovery .env.prod && sync .env.prod && sync . &&
                resume_workers && dc start scheduler && dc start dispatcher && resume_engine && write_phase resumed && dc exec -T app php artisan up; then
                rm -f "$state/phase"
                echo 'Upgrade aborted before any data change; old version resumed.' >&2
            else
                echo 'Automatic resume failed; recover the recorded old stack:' >&2
                if [ "$phase" = resumed ]; then
                    print_artisan_up_command "$(cat "$previous/project")"
                else
                    printf "cd '%s' && '%s/scripts/rollback.sh'\n" "$PWD" "$PWD" >&2
                fi
            fi ;;
        preparing|swapping|starting-writers)
            if ! stop_writers; then echo 'WARNING: could not stop all writers; inspect the Docker error above.' >&2; fi
            recovery_commands ;;
        releasing)
            recovery_commands ;;
    esac
    exit "$status"
}
trap upgrade_exit EXIT
# The engine is a writer too: it claims and records checks until it stops.
stop_writers() {
    dc stop worker dispatcher scheduler engine && stop_legacy_worker "$(cat "$previous/project")"
}
# Restarts the old engine only where the old stack ran one; releases before the engine have none.
resume_engine() {
    [ "$(cat "$previous/engine")" != true ] || dc start engine
}
# Restarts what stop_writers stopped: the legacy horizon service container(s) of a release before the rename, or worker.
resume_workers() {
    legacy_containers=$(legacy_worker_containers "$(cat "$previous/project")" service) || return 1
    [ -n "$legacy_containers" ] || { dc start worker; return; }
    for legacy_container in $legacy_containers; do docker start "$legacy_container" || return 1; done
}
# Deployment readiness of the new workers: every supervised process RUNNING, i.e. past startsecs. The container
# healthcheck also accepts STARTING (a worker restarts after each memory or timeout exit), which would let a
# crash-looping release through. During starting-writers maintenance is on, so no job makes a worker restart.
require_workers_running() {
    attempt=0
    while [ "$attempt" -lt 60 ]; do
        attempt=$((attempt + 1))
        # supervisorctl exits nonzero while any process is not RUNNING; the states decide.
        worker_states=$(dc exec -T worker supervisorctl -c /app/docker/prod/supervisord.conf status 2>&1) || true
        if printf '%s\n' "$worker_states" | awk '$2 == "FATAL" { fatal = 1 } END { exit !fatal }'; then
            printf 'Worker readiness failed: a worker pool is FATAL.\n%s\n' "$worker_states" >&2
            return 1
        fi
        if printf '%s\n' "$worker_states" | awk 'NF && $2 != "RUNNING" { waiting = 1 } NF { seen = 1 } END { exit (waiting || !seen) }'; then
            return 0
        fi
        sleep 1
    done
    printf 'Worker readiness failed: not every worker process reached RUNNING within 60 seconds.\n%s\n' "$worker_states" >&2
    return 1
}
# shellcheck source=scripts/worker-memory-preflight.sh
. "$release_dir/scripts/worker-memory-preflight.sh"
trap 'exit 130' INT
trap 'exit 143' TERM HUP
validate_image_keys
resume_run() {
    dc run --rm --no-deps -T -e RUN_MIGRATIONS=0 -e "PGAPPNAME=$prepare_container" --name "$prepare_container" --entrypoint sh app "$@"
}
if [ "$resume" = true ]; then
    for recorded in "$state/candidate.env" "$state/backup.env" "$state/prepare-container"; do
        [ -s "$recorded" ] || { echo "Cannot resume: missing verified upgrade record $recorded. Recover the recorded artifacts before retrying." >&2; exit 1; }
    done
    [ ! -f "$state/rollback.env" ] || { echo 'Backup restore already started; finish the recorded restore instead of resuming the candidate.' >&2; exit 1; }
    candidate_app=$(sed -n 's/^APP_IMAGE=//p' "$state/candidate.env")
    candidate_lighthouse=$(sed -n 's/^LIGHTHOUSE_IMAGE=//p' "$state/candidate.env")
    build=$(sed -n 's/^BUILD=//p' "$state/candidate.env")
    build_cache_keep=$(sed -n 's/^BUILD_CACHE_KEEP=//p' "$state/candidate.env")
    release_version=$(sed -n 's/^RELEASE_VERSION=//p' "$state/candidate.env")
    for candidate in "$candidate_app" "$candidate_lighthouse"; do
        [ -n "$candidate" ] || continue
        if ! docker image inspect "$candidate" >/dev/null; then
            echo "Cannot resume: recorded candidate $candidate is unavailable. Reacquire it with the first-run disk preflight; no acquisition is attempted during resume." >&2
            printf 'docker image inspect %s\n' "$(shell_quote "$candidate")" >&2
            exit 1
        fi
    done
    [ -n "$candidate_app" ] || { echo 'Cannot resume: no recorded app candidate.' >&2; exit 1; }
    guard_preparation_container "$state" "$PWD/scripts/upgrade.sh" --resume
    pin_release_images
    resume_backup=$(sed -n 's/^BACKUP_PATH=//p' "$state/backup.env")
    resume_checksum=$(sed -n 's/^BACKUP_SHA256=//p' "$state/backup.env")
    if ! runtime_environment=$(resume_run -ec 'printf "HEPTAPOD_STORAGE_DISK=%s\nBACKUP_DISK=%s\nBACKUP_PATH=%s\n" "${HEPTAPOD_STORAGE_DISK:-local}" "${BACKUP_DISK:-${HEPTAPOD_STORAGE_DISK:-backups}}" "${BACKUP_PATH:-/backups}"; checksum=$(sha256sum "$1"); printf "RECORDED_BACKUP_SHA256=%s\n" "${checksum%% *}"' sh "$resume_backup"); then
        echo "Cannot resume: cannot verify recorded lifecycle archive $resume_backup. Recover that exact archive before retrying; no replacement backup is safe after preparation." >&2
        exit 1
    fi
    actual_checksum=$(printf '%s\n' "$runtime_environment" | sed -n 's/^RECORDED_BACKUP_SHA256=//p')
    [ -n "$resume_checksum" ] && [ "$actual_checksum" = "$resume_checksum" ] || { echo "Cannot resume: checksum mismatch for recorded lifecycle archive $resume_backup." >&2; exit 1; }
else
    app_container=$(dc ps -q app)
    [ -n "$app_container" ] || { echo 'Upgrade requires a running app instance; use install.sh for a fresh installation.' >&2; exit 1; }
fi
# D5: new upgrades reserve image/backup space plus two database copies; resume only needs the remaining database headroom.
database_bytes=$(dc exec -T postgres sh -ec 'psql -X -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "select pg_database_size(current_database())"')
case "$database_bytes" in ''|*[!0-9]*) echo 'Cannot measure database size; upgrade refused.' >&2; exit 1 ;; esac
if [ "$resume" = true ]; then
    remaining_kb=$(awk -v db="$database_bytes" 'BEGIN { printf "%.0f", 2 * db / 1024 }')
    require_resume_disk "$remaining_kb"
else
    required_kb=$(awk -v base="$required_kb" -v db="$database_bytes" 'BEGIN { printf "%.0f", base + 2 * db / 1024 }')
    require_deployment_disk "$required_kb" "$disk_minimum_kb"
    runtime_environment=$(dc exec -T app sh -ec 'printf "HEPTAPOD_STORAGE_DISK=%s\nBACKUP_DISK=%s\nBACKUP_PATH=%s\n" "${HEPTAPOD_STORAGE_DISK:-local}" "${BACKUP_DISK:-${HEPTAPOD_STORAGE_DISK:-backups}}" "${BACKUP_PATH:-/backups}"')
fi
storage_disk=$(printf '%s\n' "$runtime_environment" | sed -n 's/^HEPTAPOD_STORAGE_DISK=//p')
backup_disk=$(printf '%s\n' "$runtime_environment" | sed -n 's/^BACKUP_DISK=//p')
backup_root=$(printf '%s\n' "$runtime_environment" | sed -n 's/^BACKUP_PATH=//p')
if [ "$storage_disk" != local ]; then
    echo "WARNING: $storage_disk media objects are NOT in the backup. rollback.sh --restore-backup restores the database only; protect remote media separately." >&2
fi
# Diagnostics must not block recovery or print raw engine errors.
# Without fd 9: its probe timers can outlive this script and would keep the lifecycle lock held.
capture_diagnostics() {
    if ! bash "$release_dir/scripts/retain-diagnostics.sh" snapshot 9>&-; then
        echo 'WARNING: retained worker stderr and container exit/OOM diagnostics are incomplete; upgrade continues.' >&2
    fi
}
if [ "$resume" = false ]; then
    guard_preparation_container "$state" "$PWD/scripts/upgrade.sh" --resume
    release_checkout "$staged_revision"
    # Replace the last completed generation only while holding the host lock.
    mkdir -p "$previous"
    for component in app lighthouse; do
        if [ -f "$previous/$component-image" ]; then cat "$previous/$component-image" >> "$state/obsolete-images"; fi
    done
    if [ -f "$state/backup.env" ]; then
        cp "$state/backup.env" "$previous/backup.env.tmp"
        persist_lifecycle_file "$previous/backup.env"
    fi
    rm -f "$state/backup.env" "$state/rollback.env"
    app_container=$(dc ps -q app)
    [ -n "$app_container" ] || { echo 'Upgrade requires a running app instance; use install.sh for a fresh installation.' >&2; exit 1; }
    old_app=$(docker inspect --format '{{.Image}}' "$app_container")
    docker tag "$old_app" "$rollback_repository/app:previous"
    project=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$app_container")
    printf '%s\n' "$project" > "$previous/project"
    # PostgreSQL application_name is limited to 63 bytes; container and session names must stay identical.
    project_hash=$(printf '%s' "$project" | sha256sum)
    project_key=$(printf '%.24s' "$project_hash")
    prepare_stamp=$(date -u +%Y%m%d%H%M%S)
    prepare_container="$lifecycle_prefix-$project_key-$prepare_stamp-prepare"
    printf '%s\n' "$prepare_container" > "$state/prepare-container"
    printf '%s\n' "$old_app" > "$previous/app-image"
    if [ "$browser" = true ]; then
        lighthouse_container=$(dc ps -q lighthouse)
        [ -n "$lighthouse_container" ] || { echo 'Running Lighthouse image missing; cannot record rollback generation.' >&2; exit 1; }
        old_lighthouse=$(docker inspect --format '{{.Image}}' "$lighthouse_container")
        docker tag "$old_lighthouse" "$rollback_repository/lighthouse:previous"
        printf '%s\n' "$old_lighthouse" > "$previous/lighthouse-image"
    fi
    # Releases before the worker rename read HORIZON_MEMORY_LIMIT. Carry the cap they ran with over once, before the
    # snapshot: a rollback runs the old image with this release's Compose model, which reads WORKER_MEMORY_LIMIT.
    # An empty or missing value meant their 1990m default; empty here would mean this release's lower default.
    legacy_containers=$(legacy_worker_containers "$project")
    if grep -q '^HORIZON_MEMORY_LIMIT=' .env.prod; then
        case "$(sed -n 's/^HORIZON_MEMORY_LIMIT=//p' .env.prod)" in
            ''|'""'|"''") sed -i 's/^HORIZON_MEMORY_LIMIT=.*$/WORKER_MEMORY_LIMIT=1990m/' .env.prod ;;
            *) sed -i 's/^HORIZON_MEMORY_LIMIT=/WORKER_MEMORY_LIMIT=/' .env.prod ;;
        esac
        sync .env.prod
        echo "Renamed HORIZON_MEMORY_LIMIT to WORKER_MEMORY_LIMIT in .env.prod: $(grep '^WORKER_MEMORY_LIMIT=' .env.prod)"
    elif [ -z "$(sed -n 's/^WORKER_MEMORY_LIMIT=//p' .env.prod | tr -d "\"'")" ] && [ -n "$legacy_containers" ]; then
        sed -i '/^WORKER_MEMORY_LIMIT=/d' .env.prod
        printf '\nWORKER_MEMORY_LIMIT=1990m\n' >> .env.prod
        sync .env.prod
        echo 'No worker memory cap in .env.prod: wrote WORKER_MEMORY_LIMIT=1990m, the default of the running release, so the worker and a rollback keep that budget.'
    fi
    cp .env.prod "$previous/.env.prod"
    printf '%s\n' "$browser" > "$previous/browser"
    if [ -n "$(dc ps -q engine)" ]; then echo true; else echo false; fi > "$previous/engine"
    printf '%s\n' "$release_sha" > "$previous/checkout-sha"
    dc exec -T postgres sh -ec 'psql -X -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "select count(*)||'"'"':'"'"'||coalesce(max(id),0) from migrations"' > "$previous/migrations"
    : > "$previous/compose.files"
    index=0
    old_ifs=$IFS
    IFS=:
    for compose_file in $compose_files; do
        index=$((index + 1))
        cp "$compose_file" "$previous/compose-$index.yaml"
        printf '%s\n' "$previous/compose-$index.yaml" >> "$previous/compose.files"
    done
    IFS=$old_ifs
    # Only recording a new generation may retire an earlier acceptance boundary.
    rm -f "$state/release-intent"
    write_phase recorded
    # The engine default, after the snapshot: an abort before maintenance and rollback.sh restore the pre-upgrade
    # .env.prod, so the PHP pools come back with the release they were sized for. The candidate preflight below checks
    # the new values.
    if [ "$engine_key_lines" = 0 ]; then
        engine_types=$(release_default HEPTAPOD_RUST_ENGINE_CHECK_TYPES)
        printf '\nHEPTAPOD_RUST_ENGINE_CHECK_TYPES=%s\n' "$engine_types" >> .env.prod
        echo "Rust check engine: wrote HEPTAPOD_RUST_ENGINE_CHECK_TYPES=$engine_types to .env.prod. To keep every check on PHP, empty it and set the PHP pools from https://heptapod.watch/docs/running-it/configuration/#rust-check-engine, then run docker compose --env-file .env.prod up -d --wait."
        # A pool key's value; unset or empty is its code default $2, an exported or repeated definition counts as customised.
        pool_value() {
            [ "$(cap_assignments "$1")" -le 1 ] && [ "$(cap_assignments "$1")" = "$(grep -cE "^$1=" .env.prod || [ "$?" = 1 ])" ] || { echo customised; return; }
            pool_text=$(sed -n "s/^$1=//p" .env.prod | tr -d "\"'")
            printf '%s\n' "${pool_text:-$2}"
        }
        engine_pools=
        for pool_key in HEPTAPOD_FAST_CONCURRENCY HEPTAPOD_CRAWL_CONCURRENCY HEPTAPOD_CRAWL_MEMORY_LIMIT_MB WORKER_MEMORY_LIMIT; do
            pool_default=$(release_default "$pool_key")
            engine_pools="${engine_pools:+$engine_pools }$pool_key=$pool_default"
        done
        case "$(pool_value HEPTAPOD_FAST_CONCURRENCY 2):$(pool_value HEPTAPOD_CRAWL_CONCURRENCY 1):$(pool_value HEPTAPOD_CRAWL_MEMORY_LIMIT_MB "$php_default_crawl_memory_limit_mb"):$(pool_value WORKER_MEMORY_LIMIT "$php_default_worker_memory_limit")" in
            "2:1:$php_default_crawl_memory_limit_mb:$php_default_worker_memory_limit"|"2:1:$php_small_crawl_memory_limit_mb:$php_small_worker_memory_limit")
                for pool_setting in $engine_pools; do
                    if grep -q "^${pool_setting%%=*}=" .env.prod; then
                        sed -i "s/^${pool_setting%%=*}=.*/$pool_setting/" .env.prod
                    else
                        printf '%s\n' "$pool_setting" >> .env.prod
                    fi
                done
                echo "Rust check engine: set the PHP worker pools in .env.prod to $engine_pools." ;;
            *) echo "Rust check engine: your PHP worker pool values in .env.prod stay. With the engine running every listed type, these are enough: $engine_pools." ;;
        esac
        sync .env.prod
    fi
    if [ "$build" = true ]; then
        release_version=
        candidate_app="$local_repository/app:$release_sha"
        candidate_lighthouse=
        [ -z "$release_dirty" ] || candidate_app="$candidate_app-dirty"
        APP_IMAGE=$candidate_app
        export APP_IMAGE
        APT_SNAPSHOT_DATE=$(date -u +%F)
        export APT_SNAPSHOT_DATE
        dc pull postgres redis
        if [ "$browser" = true ]; then
            candidate_lighthouse="$local_repository/lighthouse:$release_sha"
            [ -z "$release_dirty" ] || candidate_lighthouse="$candidate_lighthouse-dirty"
            LIGHTHOUSE_IMAGE=$candidate_lighthouse
            export LIGHTHOUSE_IMAGE
            dc build --pull app lighthouse
        else
            dc build --pull app
        fi
        unset APP_IMAGE LIGHTHOUSE_IMAGE
    else
        resolve_release_images "$browser"
        dc pull postgres redis
    fi
    # Fully obtained candidates also need retirement if they fail and a later generation succeeds.
    docker image inspect --format '{{.Id}}' "$candidate_app" >> "$state/obsolete-images"
    if [ -n "$candidate_lighthouse" ]; then docker image inspect --format '{{.Id}}' "$candidate_lighthouse" >> "$state/obsolete-images"; fi
    printf 'APP_IMAGE=%s\nLIGHTHOUSE_IMAGE=%s\nBUILD=%s\nBUILD_CACHE_KEEP=%s\nRELEASE_SHA=%s\nRELEASE_VERSION=%s\n' "$candidate_app" "$candidate_lighthouse" "$build" "${build_cache_keep:-5GB}" "$release_sha" "$release_version" > "$state/candidate.env"
    write_phase candidate-ready
    # The candidate's worker budget check under the configured worker cap, before maintenance and migrations.
    (APP_IMAGE=$candidate_app; export APP_IMAGE; require_worker_memory) || exit 1
    # Read-only report against the old schema; RUN_MIGRATIONS=0 keeps the entrypoint from migrating first.
    (APP_IMAGE=$candidate_app; export APP_IMAGE; dc run --rm --no-deps -T -e RUN_MIGRATIONS=0 app php artisan heptapod:notifications:migration-preview) > "$state/notification-migration-preview.txt" || preview_status=$?
    cat "$state/notification-migration-preview.txt"
    [ "${preview_status:-0}" = 0 ] || exit 1

    capture_diagnostics
    # Record this before down: even a failed maintenance command needs an explicit resume.
    write_phase freezing
    dc exec -T app php artisan down
    stop_writers
    backup_name="pre-upgrade-$release_sha-$(date -u +%Y%m%dT%H%M%SZ).zip"
    if [ "$backup_disk" != backups ] || [ "$backup_root" != /backups ]; then
        echo 'WARNING: lifecycle recovery backup is written locally to /backups/upgrade-lifecycle, not the configured backup disk/path. Scheduled/manual backup policy is unchanged.' >&2
    fi
    # Override only this backup's namespace; boot still validates the ordinary daily disk root.
    # Checks are frozen until this archive exists: the fastest deflate level keeps the stall short.
    dc exec -T -e BACKUP_DISK=backups -e BACKUP_PATH=/backups -e BACKUP_COMPRESSION_LEVEL=1 app sh -ec 'exec php artisan backup:run --no-interaction --disable-notifications --only-to-disk=backups --destination-path="upgrade-lifecycle/${APP_NAME:-Heptapod}" --filename="$1"' sh "$backup_name"
    backup_path=$(dc exec -T app find /backups/upgrade-lifecycle -type f -name "$backup_name")
    [ -n "$backup_path" ] && [ "$(printf '%s\n' "$backup_path" | wc -l | tr -d ' ')" = 1 ] || { echo 'Expected one local backup archive in /backups; cannot record recovery backup.' >&2; exit 1; }
    dc exec -T app sync "$backup_path" "$(dirname -- "$backup_path")" /backups
    backup_checksum_output=$(dc exec -T app sha256sum "$backup_path")
    backup_checksum=$(printf '%s\n' "$backup_checksum_output" | awk '{print $1}')
    printf 'BACKUP_PATH=%s\nBACKUP_SHA256=%s\n' "$backup_path" "$backup_checksum" > "$state/backup.env"
    write_phase frozen
    pin_release_images
    write_phase pinned
else
    if [ -f "$state/rollback.env" ]; then
        echo 'Rollback restore already started; finish that recorded restore instead of resuming the candidate.' >&2
        printf 'cd %s && %s --restore-backup %s\n' "$(shell_quote "$PWD")" "$(shell_quote "$PWD/scripts/rollback.sh")" "$(shell_quote "$(sed -n 's/^BACKUP_PATH=//p' "$state/backup.env")")" >&2
        exit 1
    fi
    resume_run -ec 'export HEPTAPOD_ROLE=web; exec sh /app/docker/prod/entrypoint.sh php artisan down'
    stop_writers
fi
# Supervised preparation has no web healthcheck deadline. Mark before starting candidate code.
write_phase preparing
dc run --rm --no-deps -T -e RUN_MIGRATIONS=1 -e "PGAPPNAME=$prepare_container" --name "$prepare_container" app true
write_phase swapping
if [ "$browser" = false ]; then
    dc --profile browser rm -s -f lighthouse lighthouse-proxy
fi
capture_diagnostics
export HEPTAPOD_APP_RUN_MIGRATIONS=0
if [ "$browser" = true ]; then
    dc up -d --remove-orphans --wait --wait-timeout 300 app reverb postgres redis lighthouse lighthouse-proxy
else
    dc up -d --remove-orphans --wait --wait-timeout 300 app reverb postgres redis
fi
# Horizon's job index and supervisor records outlive the package; nothing writes them since the old app and worker
# are gone. Leftover keys only cost Redis memory, so a failed cleanup warns instead of failing the upgrade.
# The scan runs inside Redis: key names such as Horizon's closure metrics contain spaces.
horizon_cleanup='local cursor, removed = "0", 0
repeat
    local page = redis.call("SCAN", cursor, "MATCH", ARGV[1], "COUNT", 1000)
    cursor = page[1]
    for _, key in ipairs(page[2]) do removed = removed + redis.call("UNLINK", key) end
until cursor == "0"
return removed'
# Horizon used the default Redis connection (REDIS_DB) with HORIZON_PREFIX; a REDIS_URL may point elsewhere.
horizon_prefix=$(printf '%s\n' "$resolved" | sed -n 's/^HORIZON_PREFIX=//p')
horizon_prefix=${horizon_prefix:-heptapod_horizon:}
redis_db=$(printf '%s\n' "$resolved" | sed -n 's/^REDIS_DB=//p')
redis_db=${redis_db:-0}
if [ -n "$(printf '%s\n' "$resolved" | sed -n 's/^REDIS_URL=//p')" ] || ! printf '%s' "$redis_db" | grep -Eqx '[0-9]+' || ! printf '%s' "$horizon_prefix" | grep -Eqx '[A-Za-z0-9_:.-]+'; then
    echo "WARNING: Horizon Redis cleanup skipped: REDIS_URL is set, or REDIS_DB or HORIZON_PREFIX is not a plain value. Delete the keys starting with the old HORIZON_PREFIX (default heptapod_horizon:) yourself; they are unused." >&2
elif removed_keys=$(dc exec -T redis redis-cli -n "$redis_db" eval "$horizon_cleanup" 0 "$horizon_prefix*") && [ -n "$removed_keys" ] && [ -z "$(printf '%s' "$removed_keys" | tr -d '0-9')" ]; then
    echo "Removed $removed_keys Horizon Redis keys."
else
    echo "WARNING: could not remove the Horizon Redis keys ($horizon_prefix* in Redis DB $redis_db); they are unused and only take memory." >&2
fi
write_phase starting-writers
dc up -d --wait --wait-timeout 300 worker scheduler dispatcher engine
require_workers_running
printf 'releasing\n' > "$state/release-intent.tmp"
persist_lifecycle_file "$state/release-intent"
write_phase releasing
dc exec -T app php artisan up
# Pruning keeps the release deployed before this one, which neither directory order nor current can tell.
current_tag=${release_dir##*/}
if [ "$bundle_install" = true ] && [ "$(cat "$state/deployed-release" 2>/dev/null || true)" != "$current_tag" ]; then
    if [ -f "$state/deployed-release" ] && grep -Eqx 'v[0-9]+\.[0-9]+\.[0-9]+' "$state/deployed-release"; then
        cp "$state/deployed-release" "$state/previous-release.tmp"
        persist_lifecycle_file "$state/previous-release"
    elif [ -f "$state/deployed-release" ]; then
        # Unreadable history: forget the previous release, so pruning waits until history is rebuilt.
        rm -f "$state/previous-release"
    fi
    printf '%s\n' "$current_tag" > "$state/deployed-release.tmp"
    persist_lifecycle_file "$state/deployed-release"
fi
write_phase committed
mv "$state/candidate.env" "$state/current.env"
# The optional host agent only after maintenance has ended and the upgrade is committed; it never fails the upgrade.
start_host_agent docker compose --env-file .env.prod
# Cleanup cannot turn an accepted, healthy upgrade into a failure.
# The host lock stays held: no upgrade or rollback can change the references during expiry.
if ! sh -ec 'release_dir=$1; . "$1/scripts/lifecycle-lock.sh"; . "$1/scripts/upgrade-backup-retention.sh"; expire_upgrade_backups --dry-run; expire_upgrade_backups --apply' sh "$release_dir"; then
    echo 'WARNING: lifecycle archive expiry failed; upgrade succeeded. Inspect the error above, then run scripts/expire-upgrade-backups.sh --dry-run.' >&2
fi
if ! docker image prune -f --filter "label=$component_label"; then
    echo 'WARNING: Heptapod dangling-image pruning failed (Docker error above); upgrade succeeded, but disk space was not fully reclaimed.' >&2
fi
# Pulling a SHA tag also retains that tag, so dangling-image prune alone cannot enforce two generations.
prune_recorded_generations() {
    [ -f "$state/obsolete-images" ] || return 0
    current_app=$(docker inspect --format '{{.Image}}' "$(dc ps -q app)") || return 1
    current_lighthouse=
    if [ "$browser" = true ]; then current_lighthouse=$(docker inspect --format '{{.Image}}' "$(dc ps -q lighthouse)") || return 1; fi
    sort -u "$state/obsolete-images" > "$state/obsolete-images.sorted" || return 1
    : > "$state/obsolete-images.remaining" || return 1
    available_images=$(docker image ls -q --no-trunc) || return 1
    while IFS= read -r obsolete; do
        if [ "$obsolete" = "$current_app" ] || [ "$obsolete" = "$current_lighthouse" ] || grep -qxF "$obsolete" "$previous/app-image" || { [ -f "$previous/lighthouse-image" ] && grep -qxF "$obsolete" "$previous/lighthouse-image"; }; then
            continue
        fi
        # An ID already removed by dangling-image prune has converged.
        if ! printf '%s\n' "$available_images" | grep -qxF "$obsolete"; then continue; fi
        label=$(docker image inspect --format "{{index .Config.Labels \"$component_label\"}}" "$obsolete") || return 1
        labelled=false
        case "$label" in app|lighthouse) labelled=true ;; esac
        container_ids=$(docker ps -aq) || return 1
        referenced_images=
        if [ -n "$container_ids" ]; then
            referenced_images=$(printf '%s\n' "$container_ids" | xargs docker inspect --format '{{.Image}}') || return 1
        fi
        if [ "$labelled" = false ] || printf '%s\n' "$referenced_images" | grep -qxF "$obsolete" || ! docker image rm -f "$obsolete"; then
            printf '%s\n' "$obsolete" >> "$state/obsolete-images.remaining" || return 1
            echo "WARNING: retained obsolete image $obsolete (unlabelled, referenced, or removal failed). After checking container references, remove manually: docker image rm -f '$obsolete'" >&2
        fi
    done < "$state/obsolete-images.sorted"
    mv "$state/obsolete-images.remaining" "$state/obsolete-images" || return 1
    rm "$state/obsolete-images.sorted" || return 1
}
if ! prune_recorded_generations; then
    echo "WARNING: recorded-image pruning failed; IDs remain in $state/obsolete-images. Inspect them, then rerun the scoped removal commands:"
    while IFS= read -r obsolete; do printf "docker image rm -f '%s'\n" "$obsolete"; done < "$state/obsolete-images"
fi
if [ "$build" = true ]; then
    if ! docker builder prune -f --keep-storage "$build_cache_keep"; then
        echo 'WARNING: build-cache pruning failed (Docker error above); upgrade succeeded, but disk space was not fully reclaimed.' >&2
    fi
fi
# Keep the current and the previously deployed release; remove every other release and .tmp folder. Until a
# second upgrade has recorded a previous release, nothing is removed. A container bind-mounting any path in the
# instance root may have resolved it through a root symlink, current or a since-removed entry into any release
# when it was created: then nothing is removed either.
prune_releases() {
    [ -f "$state/previous-release" ] || return 0
    previous_tag=$(cat "$state/previous-release") || return 1
    # Altered history could name no real release and lose the actual previous one: keep everything instead.
    if ! printf '%s\n' "$previous_tag" | grep -Eqx 'v[0-9]+\.[0-9]+\.[0-9]+' || [ "$previous_tag" = "$current_tag" ] || [ ! -d "releases/$previous_tag" ] \
        || [ "$(cat "$state/deployed-release" 2>/dev/null || true)" != "$current_tag" ]; then
        echo "WARNING: the recorded release history in $state is not consistent; no release folder was removed." >&2
        return 0
    fi
    container_ids=$(docker ps -q) || return 1
    bind_sources=
    if [ -n "$container_ids" ]; then
        bind_sources=$(printf '%s\n' "$container_ids" | xargs docker inspect --format '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Source}}{{end}}{{end}}') || return 1
    fi
    while IFS= read -r bind_source; do
        case "$bind_source" in
            "$PWD"|"$PWD"/*)
                echo "WARNING: a running container bind-mounts $bind_source from the installation directory, possibly from a release folder; no release folder was removed. Recreate or stop that container; the next upgrade removes them." >&2
                return 0 ;;
        esac
    done <<EOF
$bind_sources
EOF
    for release_path in releases/v* releases/.*.tmp; do
        release_tag=${release_path#releases/}
        case "$release_tag" in "$current_tag"|"$previous_tag") continue ;; esac
        if [ -d "$release_path" ] && printf '%s\n' "$release_tag" | grep -Eq '^(v[0-9]+\.[0-9]+\.[0-9]+|\..+\.tmp)$'; then
            rm -rf "$release_path" || return 1
        fi
    done
}
if [ "$bundle_install" = true ] && ! prune_releases; then
    echo "WARNING: release folder pruning failed (error above); upgrade succeeded. Only $PWD/releases/$current_tag and the previous release are needed." >&2
fi
backup_path=$(sed -n 's/^BACKUP_PATH=//p' "$state/backup.env")
echo "Upgrade committed. Previous images/configuration retained in $previous; backup: $backup_path"
