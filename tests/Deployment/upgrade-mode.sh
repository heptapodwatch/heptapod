#!/bin/sh
# Check installer/upgrade file selection without starting production services.
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
fresh=$(mktemp -d)
export COMPOSE_PROJECT_NAME=upgrade-mode-test
REAL_DOCKER=$(command -v docker)
export REAL_DOCKER
mkdir "$fresh/scripts" "$fresh/bin"
cp "$root/scripts/install.sh" "$root/scripts/upgrade.sh" "$root/scripts/check-disk.sh" "$root/scripts/rollback.sh" "$root/scripts/lifecycle-lock.sh" "$root/scripts/release-image.sh" "$root/scripts/image-reference.sh" "$root/scripts/retain-diagnostics.sh" "$root/scripts/diagnostics-filter.jq" "$root/scripts/upgrade-backup-retention.sh" "$root/scripts/upgrade-backup-retention.php" "$root/scripts/worker-memory-preflight.sh" "$fresh/scripts/"
cp "$root/compose.prod.yaml" "$root/compose.proxy.yaml" "$root/.env.prod.example" "$fresh/"
cat > "$fresh/compose.rc.yaml" <<'YAML'
services:
    app:
        labels:
            upgrade-mode-test: rc
YAML
cat > "$fresh/bin/docker" <<'SH'
#!/bin/sh
if [ "$1" = info ]; then exec "$REAL_DOCKER" "$@"; fi
operation_phase=none
if [ -f .heptapod/upgrade/phase ]; then operation_phase=$(cat .heptapod/upgrade/phase); fi
printf '%s | %s | phase=%s | pin=%s\n' "${COMPOSE_FILE:-unset}" "$*" "$operation_phase" "$(if [ -f .env.prod ]; then sed -n 's/^APP_IMAGE=//p' .env.prod; fi)" >> all-operations.log
case "$*" in
    'pull '*) [ "${FAIL_PULL:-false}" = false ] || exit 42; touch "stub-pulled-${2##*/heptapod-}" ;;
    'image inspect --format {{range .RepoDigests}}{{println .}}{{end}} '*)
        # STUB_MISSING_IMAGE=app|lighthouse: that release image is absent from the local store until it is pulled.
        case "${5##*/heptapod-}" in "${STUB_MISSING_IMAGE:-none}":*) [ -f "stub-pulled-${5##*/heptapod-}" ] || exit 1 ;; esac
        printf '%s@sha256:%064d\n' "${5%:*}" 1 ;;
    'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}} '*) if [ "${STUB_BAD_REVISION:-false}" = true ]; then printf '%040d\n' 2; else printf '%040d\n' 1; fi ;;
    'inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}} '*) echo "${STUB_RUNNING_REVISION:-}" ;;
    'inspect --format {{index .Config.Labels "com.docker.compose.project"}} '*) echo upgrade-mode-test ;;
    'image inspect --format {{.Id}} '*) printf 'sha256:%064d\n' 2 ;;
    'ps -q') [ -z "${STUB_BIND_SOURCE:-}" ] || echo bind-container ;;
    'inspect --format {{range .Mounts}}'*) printf '%s\n' "${STUB_BIND_SOURCE:-}" ;;
    'inspect --format {{.Image}} '*) printf 'sha256:%064d\n' 2 ;;
    'ps -aq --filter '*'com.docker.compose.service=horizon')
        case "${STUB_LEGACY_HORIZON:-false}" in
            true) echo legacy-horizon ;;
            two) printf 'legacy-a\nlegacy-b\n' ;;
        esac ;;
    'inspect --format {{.State.Running}} legacy-'*) [ "${STUB_LEGACY_INSPECT_FAIL:-false}" = false ] || { echo 'Error: inspection failed' >&2; exit 1; }; echo true ;;
esac
if [ "$1" = compose ]; then
    shift
    for arg in "$@"; do
        if [ "$arg" = config ]; then exec "$REAL_DOCKER" compose "$@"; fi
        if [ "$arg" = ps ]; then [ "${STUB_RUNNING:-true}" = false ] || echo stub-container; exit 0; fi
    done
    printf '%s | %s\n' "${COMPOSE_FILE:-unset}" "$*" >> docker-operations.log
    # Like real "compose exec -T", the stub drains the caller's stdin.
    case " $* " in *" exec "*) cat > /dev/null ;; esac
    case "$*" in
        *'php artisan backup:run'*) [ "${FAIL_BACKUP:-false}" = false ] || exit 42 ;;
        *'--profile host-agent run --rm --no-deps -T host-agent-token'*)
            [ "${STUB_HOST_AGENT_FAIL:-false}" = false ] || { echo 'Error response from daemon: OPS host agent provisioning failed' >&2; exit 1; } ;;
        *'run --rm --no-deps -T --entrypoint sh worker'*'heptapod:worker-memory'*)
            [ "${STUB_WORKER_MEMORY_FAIL:-false}" = false ] || { echo 'WORKER_MEMORY_LIMIT is 832m; HEPTAPOD_FAST_CONCURRENCY=2, HEPTAPOD_CRAWL_CONCURRENCY=1 with HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768 needs at least 1640m.' >&2; exit 1; } ;;
        *'printf "HEPTAPOD_STORAGE_DISK='*)
            if [ "${STUB_MISSING_BACKUP:-false}" = true ]; then echo 'OPS missing recorded archive' >&2; exit 42; fi
            printf 'HEPTAPOD_STORAGE_DISK=local\nBACKUP_DISK=backups\nBACKUP_PATH=/backups\nRECORDED_BACKUP_SHA256=%064d\n' 3 ;;
        *pg_database_size*) echo 1024 ;;
        *'from migrations'*) echo 100:100 ;;
        *'find /backups/upgrade-lifecycle'*) echo /backups/upgrade-lifecycle/Heptapod/stub-backup.zip ;;
        *'sha256sum '*) printf '%064d  /backups/upgrade-lifecycle/Heptapod/stub-backup.zip\n' 3 ;;
        *'php -- plan '*) printf '{"migrations":[],"archives":[]}\n' ;;
        *'supervisorctl -c /app/docker/prod/supervisord.conf status')
            # A crash-looping pool: STARTING on the first look, FATAL afterwards.
            if [ "${STUB_WORKER_STATES:-running}" = fatal ]; then
                calls=$(($(cat worker-status-calls 2>/dev/null || echo 0) + 1)); echo "$calls" > worker-status-calls
                if [ "$calls" = 1 ]; then state=STARTING; else state=FATAL; fi
                printf 'fatal-exit RUNNING pid 9, uptime 0:00:05\nworkers:delivery-0 %s Exited too quickly\n' "$state"; exit 3
            fi
            printf 'fatal-exit RUNNING pid 9, uptime 0:00:05\nworkers:delivery-0 RUNNING pid 10, uptime 0:00:05\n' ;;
    esac
fi
SH
cat > "$fresh/bin/git" <<'SH'
#!/bin/sh
[ "${STUB_NO_GIT:-false}" = false ] || exit 128
case "$1" in
    rev-parse) printf '%040d\n' 1 ;;
    describe) echo fixture ;;
    tag) [ "$2" != --points-at ] || printf '%s\n' ${STUB_TAGS:-} ;;
    cat-file) case " ${STUB_LIGHTWEIGHT_TAGS:-} " in *" ${3#refs/tags/} "*) echo commit ;; *) echo tag ;; esac ;;
    status) [ "${STUB_DIRTY:-false}" = false ] || echo ' M tracked-file' ;;
esac
SH
REAL_DF=$(command -v df)
export REAL_DF
cat > "$fresh/bin/df" <<'SH'
#!/bin/sh
if [ -n "${STUB_FREE_KB:-}" ]; then
    printf 'Filesystem 1024-blocks Used Available Capacity Mounted-on\nfixture 999999999 0 %s 0%% /\n' "$STUB_FREE_KB"
else
    exec "$REAL_DF" "$@"
fi
SH
# No host listeners: the install port preflight must not depend on what this host serves on 80/443.
printf '#!/bin/sh\n' > "$fresh/bin/ss"
chmod +x "$fresh/bin/docker" "$fresh/bin/git" "$fresh/bin/df" "$fresh/bin/ss"
export PATH="$fresh/bin:$PATH"
cd "$fresh"
# shellcheck source=scripts/lifecycle-lock.sh
. "$fresh/scripts/lifecycle-lock.sh"
lifecycle_state="$fresh/$lifecycle_dir/upgrade"
trap 'rm -rf "$fresh"' EXIT HUP INT TERM
model() { "$REAL_DOCKER" compose --env-file .env.prod config --format json; }
# Reserve the resolved daily/lifecycle directories before any installer write or upgrade maintenance.
for invalid_backup in \
    'upgrade-lifecycle|/backups|reserved backup name upgrade-lifecycle' \
    'Upgrade-Lifecycle|/backups|reserved backup name upgrade-lifecycle' \
    'upgrade lifecycle|/backups|reserved backup name upgrade-lifecycle' \
    'nested/../upgrade-lifecycle|/backups|reserved backup name upgrade-lifecycle' \
    '|/backups|non-empty backup name' \
    '/|/backups|non-empty backup name' \
    '.|/backups|non-empty backup name' \
    'nested/..|/backups|non-empty backup name' \
    'Heptapod|/backups/upgrade-lifecycle|overlaps reserved /backups/upgrade-lifecycle' \
    'backups/upgrade-lifecycle|/|overlaps reserved /backups/upgrade-lifecycle' \
    'backups|/|overlaps reserved /backups/upgrade-lifecycle' \
    'Heptapod|/backups/scratch/../upgrade-lifecycle|overlaps reserved /backups/upgrade-lifecycle' \
    'Heptapod|/backups/upgrade-lifecycle/nested|overlaps reserved /backups/upgrade-lifecycle' \
    'Heptapod|/backups//upgrade-lifecycle/|overlaps reserved /backups/upgrade-lifecycle'; do
    invalid_name=${invalid_backup%%|*}
    invalid_remainder=${invalid_backup#*|}
    invalid_root=${invalid_remainder%%|*}
    expected_error=${invalid_remainder#*|}
    sed "s|^APP_NAME=.*|APP_NAME=\"$invalid_name\"|" "$root/.env.prod.example" > .env.prod
    printf '\nBACKUP_PATH="%s"\n' "$invalid_root" >> .env.prod
    cp .env.prod reserved-before.env
    if ./scripts/install.sh --domain own.example.com > reserved-install.log 2>&1; then
        echo "Installer accepted unsafe daily destination: APP_NAME=$invalid_name BACKUP_PATH=$invalid_root" >&2; exit 1
    fi
    grep -Fq "$expected_error" reserved-install.log || { cat reserved-install.log >&2; exit 1; }
    cmp reserved-before.env .env.prod
    [ ! -d .heptapod ]
    : > docker-operations.log
    if env -u COMPOSE_FILE ./scripts/upgrade.sh > reserved-upgrade.log 2>&1; then
        echo "Upgrade accepted unsafe daily destination: APP_NAME=$invalid_name BACKUP_PATH=$invalid_root" >&2; exit 1
    fi
    grep -Fq "$expected_error" reserved-upgrade.log || { cat reserved-upgrade.log >&2; exit 1; }
    cmp reserved-before.env .env.prod
    [ ! -s docker-operations.log ]
    printf 'PASS: installer/upgrade refuse APP_NAME="%s" BACKUP_PATH="%s" without writes/maintenance\n' "$invalid_name" "$invalid_root"
    rm -rf .heptapod
    rm .env.prod
done
validate_backup_name Heptapod /backups/upgrade-lifecycle-archive
printf 'PASS: similar sibling prefix is allowed\n'
# No shell selection is required after installation, including the own-TLS mode.
# A Git checkout on an annotated release tag pins that tag like a bundle install; off a tag the pin is dropped.
STUB_TAGS=v9.9.7 ./scripts/install.sh --domain own.example.com
[ "$(sed -n 's/^COMPOSE_FILE=//p' .env.prod)" = compose.prod.yaml ] || { echo 'Installer did not persist own-TLS COMPOSE_FILE' >&2; exit 1; }
model | jq -e '.services.app.ports | any(.[]; .published == "443" and .target == 8443)' >/dev/null
[ "$(grep '^HEPTAPOD_VERSION=' .env.prod)" = HEPTAPOD_VERSION=v9.9.7 ]
model | jq -e '.services.app.environment.HEPTAPOD_VERSION == "v9.9.7"' > /dev/null
env -u COMPOSE_FILE ./scripts/upgrade.sh
if grep -q HEPTAPOD_VERSION .env.prod; then echo 'Upgrade off a release tag kept the pinned tag' >&2; exit 1; fi
STUB_TAGS='v9.9.7 v9.9.10 v9.9.12-rc.1 v9.9.11' STUB_LIGHTWEIGHT_TAGS=v9.9.11 env -u COMPOSE_FILE ./scripts/upgrade.sh
[ "$(grep '^HEPTAPOD_VERSION=' .env.prod)" = HEPTAPOD_VERSION=v9.9.10 ]
# No exact annotated release tag is an empty result, also in a strict shell (the printed recovery block runs there too).
for tags in '' v9.9.12-rc.1 v9.9.11; do
    [ "$(STUB_TAGS=$tags STUB_LIGHTWEIGHT_TAGS=v9.9.11 bash -euo pipefail -c '. ./scripts/release-image.sh; release_tag_at HEAD; echo done')" = done ]
done
env -u COMPOSE_FILE ./scripts/upgrade.sh
if grep -q HEPTAPOD_VERSION .env.prod; then echo 'Upgrade off a release tag kept the pinned tag' >&2; exit 1; fi
printf 'PASS: a Git install on release tag v9.9.7 pins it as HEPTAPOD_VERSION; of several tags on HEAD the highest annotated release wins over a newer rc and a lightweight tag; an upgrade off a tag drops the pin\n'
cp .env.prod before.env
chmod 644 .env.prod
cp .env.prod private-before.env
: > docker-operations.log
for invalid_files in 'compose.prod.yaml:compose rc.yaml' 'compose.prod.yaml;exit'; do
    if COMPOSE_FILE="$invalid_files" ./scripts/install.sh --domain own.example.com > upgrade-error.log 2>&1; then exit 1; fi
    grep -q 'COMPOSE_FILE contains unsupported characters' upgrade-error.log
    cmp private-before.env .env.prod
    [ "$(find .env.prod -perm 644 | wc -l | tr -d ' ')" = 1 ]
    [ ! -s docker-operations.log ]
done
chmod 600 .env.prod
: > docker-operations.log
# Only bundle installs publish into releases/: a Git checkout ignores an untracked releases symlink.
ln -s "$fresh/no-such-dir" releases
env -u COMPOSE_FILE ./scripts/upgrade.sh
rm releases
cmp before.env .env.prod
grep -q '^compose.prod.yaml | --env-file .env.prod exec -T app php artisan down$' docker-operations.log
# Optional jq is not an install dependency. Every upgrade warns and still completes.
mkdir "$fresh/no-jq"
for command in bash sh readlink dirname env sed grep chmod openssl cat date df awk flock mkdir mv cp rm wc tr mktemp printenv sort xargs sync paste sha256sum find; do
    ln -s "$(command -v "$command")" "$fresh/no-jq/$command"
done
: > docker-operations.log
PATH="$fresh/no-jq:$fresh/bin" env -u COMPOSE_FILE ./scripts/upgrade.sh > missing-jq.log 2>&1
[ "$(grep -c 'optional host jq missing; worker stderr and container exit/OOM diagnostics are NOT captured' missing-jq.log)" = 2 ]
grep -q '^compose.prod.yaml | --env-file .env.prod up -d --remove-orphans --wait --wait-timeout 300 app reverb postgres redis lighthouse lighthouse-proxy$' docker-operations.log
cmp before.env .env.prod
printf 'PASS: missing optional jq warns at both capture points; upgrade completes without configuration changes\n'
# An RC installation lacks every Reverb setting; upgrade must supply the
# private credentials before maintenance and keep them byte-identical on reruns.
sed '/^REVERB_/d; /^BROADCAST_CONNECTION=/d' before.env > .env.prod
cp .env.prod rc.env
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh
head -c "$(wc -c < rc.env | tr -d ' ')" .env.prod | cmp rc.env -
for key in REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; do
    value=$(sed -n "s/^$key=//p" .env.prod)
    [ "${#value}" = 64 ]
done
model | jq -e '.services.app.environment | .BROADCAST_CONNECTION == "reverb" and .REVERB_HOST == "reverb" and .REVERB_PORT == "8080" and .REVERB_SCHEME == "http"' >/dev/null
cp .env.prod before.env
env -u COMPOSE_FILE ./scripts/upgrade.sh
cmp before.env .env.prod
sed '/^REVERB_APP_SECRET=/d' before.env > .env.prod
existing_id=$(sed -n 's/^REVERB_APP_ID=//p' .env.prod)
existing_key=$(sed -n 's/^REVERB_APP_KEY=//p' .env.prod)
env -u COMPOSE_FILE ./scripts/upgrade.sh
[ "$(sed -n 's/^REVERB_APP_ID=//p' .env.prod)" = "$existing_id" ]
[ "$(sed -n 's/^REVERB_APP_KEY=//p' .env.prod)" = "$existing_key" ]
[ "${#existing_id}" = 64 ]
[ "$(sed -n 's/^REVERB_APP_SECRET=//p' .env.prod | wc -c | tr -d ' ')" = 65 ]
# Legacy upgrade must fail before maintenance. Rerunning installation appends only the missing key.
sed '/^COMPOSE_FILE=/d' before.env > .env.prod
cp .env.prod legacy.env
: > docker-operations.log
if env -u COMPOSE_FILE ./scripts/upgrade.sh > upgrade-error.log 2>&1; then exit 1; fi
grep -q 'rerun ./scripts/install.sh with your original flags' upgrade-error.log
[ ! -s docker-operations.log ]
notice=$(STUB_RUNNING=false ./scripts/install.sh --domain own.example.com --owner-email owner@example.com)
printf '%s\n' "$notice" | grep -Fq 'docker compose --env-file .env.prod up -d --wait'
if printf '%s\n' "$notice" | grep -q 'Owner created'; then exit 1; fi
[ ! -s docker-operations.log ] || { echo 'Legacy installer started services before upgrade' >&2; exit 1; }
head -c "$(wc -c < legacy.env | tr -d ' ')" .env.prod | cmp legacy.env -
[ "$(sed -n 's/^COMPOSE_FILE=//p' .env.prod)" = compose.prod.yaml ]
# Proxy mode never publishes TLS ports, and preserves the loopback-only binding.
rm .env.prod
./scripts/install.sh --domain proxy.example.com --behind-proxy --port 8386 --without-browser
[ "$(sed -n 's/^COMPOSE_FILE=//p' .env.prod)" = compose.prod.yaml:compose.proxy.yaml ]
grep -q '^COMPOSE_PROFILES=disabled$' .env.prod
grep -q '^HEPTAPOD_BROWSER_ENABLED=false$' .env.prod
model | jq -e '.services.app.ports | length == 1 and .[0].host_ip == "127.0.0.1" and .[0].published == "8386" and .[0].target == 8080' >/dev/null
model | jq -e '.services | has("lighthouse") | not' >/dev/null
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh
grep -q '^compose.prod.yaml:compose.proxy.yaml | --env-file .env.prod exec -T app php artisan down$' docker-operations.log
grep -q '^compose.prod.yaml:compose.proxy.yaml | --env-file .env.prod --profile browser rm -s -f lighthouse lighthouse-proxy$' docker-operations.log
# Ordered extra overrides survive installation and upgrade unchanged.
rm .env.prod
COMPOSE_FILE=compose.prod.yaml:compose.rc.yaml:compose.proxy.yaml ./scripts/install.sh --domain extra.example.com --behind-proxy --port 8387
model | jq -e '.services.app.labels."upgrade-mode-test" == "rc" and (.services.app.ports | length == 1 and .[0].host_ip == "127.0.0.1")' >/dev/null
cp .env.prod before.env
COMPOSE_FILE=compose.prod.yaml:compose.rc.yaml:compose.proxy.yaml ./scripts/install.sh --domain extra.example.com --behind-proxy --port 8387
cmp before.env .env.prod
sed '/^COMPOSE_FILE=/d' before.env > .env.prod
cp .env.prod legacy.env
: > docker-operations.log
if COMPOSE_FILE=compose.prod.yaml:compose.rc.yaml:compose.proxy.yaml ./scripts/upgrade.sh > upgrade-error.log 2>&1; then exit 1; fi
grep -q 'rerun ./scripts/install.sh with your original flags' upgrade-error.log
[ ! -s docker-operations.log ]
notice=$(STUB_RUNNING=false COMPOSE_FILE=compose.prod.yaml:compose.rc.yaml:compose.proxy.yaml ./scripts/install.sh --domain extra.example.com --behind-proxy --port 8387)
printf '%s\n' "$notice" | grep -Fq 'docker compose --env-file .env.prod up -d --wait'
[ ! -s docker-operations.log ] || { echo 'Legacy installer started services before upgrade' >&2; exit 1; }
head -c "$(wc -c < legacy.env | tr -d ' ')" .env.prod | cmp legacy.env -
cp .env.prod before.env
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh
grep -q '^compose.prod.yaml:compose.rc.yaml:compose.proxy.yaml | --env-file .env.prod exec -T app php artisan down$' docker-operations.log
cmp before.env .env.prod
: > docker-operations.log
if COMPOSE_FILE=compose.prod.yaml:compose.proxy.yaml ./scripts/install.sh --domain extra.example.com --behind-proxy --port 8387 > upgrade-error.log 2>&1; then exit 1; fi
grep -q 'COMPOSE_FILE differs from .env.prod; export the original file list or edit .env.prod explicitly' upgrade-error.log
[ ! -s docker-operations.log ]
cmp before.env .env.prod
: > docker-operations.log
if COMPOSE_FILE=compose.prod.yaml ./scripts/upgrade.sh > upgrade-error.log 2>&1; then exit 1; fi
grep -q 'COMPOSE_FILE conflicts with .env.prod' upgrade-error.log
[ ! -s docker-operations.log ]
printf 'PASS: own-TLS, proxy, ordered overrides, legacy recovery and shell conflict before maintenance\n'
# Pull/inspect happen while serving; the backup sees the old pin; preparation precedes both ups.
sed 's|^APP_IMAGE=.*|APP_IMAGE=old-app:retained|' .env.prod > before-pin.env
mv before-pin.env .env.prod
: > all-operations.log
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh
awk '
    / \| pull ghcr.io/ { if (down) exit 1; pulled=1 }
    / \| image inspect / { if (down) exit 1; inspected=1 }
    /heptapod:worker-memory/ { if (down || !pulled) exit 1; budget=1 }
    /php artisan down/ { if (!pulled || !inspected || !budget) exit 1; down=1 }
    /php artisan backup:run/ { if (!down || $0 !~ /pin=old-app:retained$/ || $0 !~ / -e BACKUP_COMPRESSION_LEVEL=1 /) exit 1; backup=1 }
    /run --rm --no-deps -T -e RUN_MIGRATIONS=1 -e PGAPPNAME=[^ ]+ --name [^ ]+ app true/ { if (!backup || up) exit 1; prepared=1 }
    /up -d --remove-orphans/ { if (!prepared) exit 1; up=1 }
    /up -d --wait --wait-timeout 300 worker scheduler dispatcher engine/ { if (!up) exit 1; writers=1 }
    / exec -T app php artisan up \| / { if (!writers) exit 1; released=1 }
    / --profile host-agent run --rm --no-deps -T host-agent-token \| / { if (!released) exit 1; token=1 }
    / --profile host-agent up -d --no-deps --force-recreate host-agent \| / { if (!token) exit 1; agent=1 }
    # Nothing else names the host agent: no core start includes it.
    /host-agent/ && !/ --profile host-agent (config --services|run --rm --no-deps -T host-agent-token|up -d --no-deps --force-recreate host-agent) \| / { exit 1 }
    END { if (!writers || !agent) exit 1 }
' all-operations.log
# The host agent never blocks an upgrade: a failed provisioning is one warning line, and the upgrade commits.
: > docker-operations.log
STUB_HOST_AGENT_FAIL=true env -u COMPOSE_FILE ./scripts/upgrade.sh > host-agent-fail.log 2>&1 || { cat host-agent-fail.log >&2; exit 1; }
[ "$(grep -c '^WARNING: the host agent (System → Server) did not start; Heptapod runs without it and shows "No report" there: Error response from daemon: OPS host agent provisioning failed$' host-agent-fail.log)" = 1 ]
if grep -q 'up -d --no-deps --force-recreate host-agent' docker-operations.log; then echo 'The host agent started without its token' >&2; exit 1; fi
grep -q 'exec -T app php artisan up$' docker-operations.log
echo 'PASS: the upgrade starts the host agent alone after maintenance ends, waits on nothing, and a failed start is one warning line'
# An install of a Horizon release without either memory key ran at that release's 1990m default; the upgrade keeps it.
cp .env.prod with-cap.env
sed '/^WORKER_MEMORY_LIMIT=/d' with-cap.env > .env.prod
env -u COMPOSE_FILE ./scripts/upgrade.sh > no-cap.log 2>&1 || { cat no-cap.log >&2; exit 1; }
if grep -q '^WORKER_MEMORY_LIMIT=' .env.prod || grep -q 'No worker memory cap' no-cap.log; then echo 'Cap written without a legacy horizon worker' >&2; exit 1; fi
STUB_LEGACY_HORIZON=true env -u COMPOSE_FILE ./scripts/upgrade.sh > legacy-cap.log 2>&1 || { cat legacy-cap.log >&2; exit 1; }
[ "$(grep -c '^WORKER_MEMORY_LIMIT=' .env.prod)" = 1 ] && grep -qx 'WORKER_MEMORY_LIMIT=1990m' .env.prod
grep -qx 'No worker memory cap in .env.prod: wrote WORKER_MEMORY_LIMIT=1990m, the default of the running release, so the worker and a rollback keep that budget.' legacy-cap.log
grep -qx 'WORKER_MEMORY_LIMIT=1990m' "$lifecycle_state/previous/.env.prod"
mv with-cap.env .env.prod
printf 'PASS: an upgrade from a Horizon release without a memory key writes WORKER_MEMORY_LIMIT=1990m into .env.prod and the rollback snapshot; otherwise nothing\n'
# case empty-legacy-cap: an empty HORIZON_MEMORY_LIMIT ran at the 1990m default; renaming it empty would give 1640m.
cp .env.prod with-cap.env
sed '/^WORKER_MEMORY_LIMIT=/d' with-cap.env > .env.prod
printf 'HORIZON_MEMORY_LIMIT=\n' >> .env.prod
STUB_LEGACY_HORIZON=true env -u COMPOSE_FILE ./scripts/upgrade.sh > empty-cap.log 2>&1 || { cat empty-cap.log >&2; exit 1; }
grep -qx 'Renamed HORIZON_MEMORY_LIMIT to WORKER_MEMORY_LIMIT in .env.prod: WORKER_MEMORY_LIMIT=1990m' empty-cap.log
grep -qx 'WORKER_MEMORY_LIMIT=1990m' .env.prod && ! grep -q '^HORIZON_MEMORY_LIMIT' .env.prod
grep -qx 'WORKER_MEMORY_LIMIT=1990m' "$lifecycle_state/previous/.env.prod"
mv with-cap.env .env.prod
printf 'PASS: an empty HORIZON_MEMORY_LIMIT becomes WORKER_MEMORY_LIMIT=1990m in .env.prod and the rollback snapshot\n'
# end case
# case ambiguous-cap: ambiguous cap assignments refuse before any change to .env.prod (here: no Reverb keys yet).
cp .env.prod with-cap.env
for variant in duplicate export both; do
    sed '/^WORKER_MEMORY_LIMIT=/d; /^REVERB_APP_/d' with-cap.env > .env.prod
    case "$variant" in
        duplicate) printf 'HORIZON_MEMORY_LIMIT=1990m\nHORIZON_MEMORY_LIMIT=2990m\n' >> .env.prod ;;
        export) printf 'export HORIZON_MEMORY_LIMIT=2990m\n' >> .env.prod ;;
        both) printf 'HORIZON_MEMORY_LIMIT=1990m\nWORKER_MEMORY_LIMIT=2990m\n' >> .env.prod ;;
    esac
    cp .env.prod ambiguous-before.env
    : > docker-operations.log
    if STUB_LEGACY_HORIZON=true env -u COMPOSE_FILE ./scripts/upgrade.sh > ambiguous-cap.log 2>&1; then cat ambiguous-cap.log >&2; echo "Ambiguous cap ($variant) was accepted" >&2; exit 1; fi
    grep -q '^Ambiguous worker memory cap in .env.prod' ambiguous-cap.log
    cmp ambiguous-before.env .env.prod
    # The last completed upgrade's phase stays as it was: no new generation was recorded.
    [ "$(cat "$lifecycle_state/phase")" = committed ]
    if grep -q 'php artisan down' docker-operations.log; then exit 1; fi
done
mv with-cap.env .env.prod
printf 'PASS: duplicate, exported or doubled worker memory cap assignments refuse before any change to .env.prod\n'
# end case
# case engine-default: an install from before the engine default (key unset) gets the release's list, and its PHP pools
# shrink only from a profile default. The installer wrote the release's shape into .env.prod, which is the expectation.
cp .env.prod with-engine.env
engine_line=$(grep '^HEPTAPOD_RUST_ENGINE_CHECK_TYPES=' "$root/.env.prod.example")
[ "$(grep -cx "$engine_line" with-engine.env)" = 1 ] || { echo 'The installer did not write the default engine list' >&2; exit 1; }
settings() { grep -v '^$' "$1" | LC_ALL=C sort; }
# A .env.prod of the engine-less shape: no key, the given PHP pools (one sed expression per pool line, or a deletion).
php_shape() {
    sed -e '/^HEPTAPOD_RUST_ENGINE_CHECK_TYPES=/d' -e 's/^HEPTAPOD_FAST_CONCURRENCY=.*/HEPTAPOD_FAST_CONCURRENCY=2/' \
        -e 's/^HEPTAPOD_CRAWL_CONCURRENCY=.*/HEPTAPOD_CRAWL_CONCURRENCY=1/' -e "$1" -e "$2" with-engine.env > .env.prod
    cp .env.prod engine-before.env
}
for profile in 's/^HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=.*/HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768/|s/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT=1640m/' \
    's/^HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=.*/HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=512/|s/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT="1320m"/' \
    '/^HEPTAPOD_[A-Z]*_CONCURRENCY=/d|/^\(WORKER_MEMORY_LIMIT\|HEPTAPOD_CRAWL_MEMORY_LIMIT_MB\)=/d'; do
    php_shape "${profile%%|*}" "${profile#*|}"
    env -u COMPOSE_FILE ./scripts/upgrade.sh > engine-default.log 2>&1 || { cat engine-default.log >&2; exit 1; }
    settings with-engine.env > engine-expected.txt
    settings .env.prod | cmp engine-expected.txt - || { diff engine-expected.txt .env.prod >&2; exit 1; }
    [ "$(grep -c '^Rust check engine: wrote HEPTAPOD_RUST_ENGINE_CHECK_TYPES=.* To keep every check on PHP, empty it' engine-default.log)" = 1 ]
    grep -qx 'Rust check engine: set the PHP worker pools in .env.prod to HEPTAPOD_FAST_CONCURRENCY=1 HEPTAPOD_CRAWL_CONCURRENCY=0 HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=256 WORKER_MEMORY_LIMIT=560m.' engine-default.log
    # The rollback snapshot is the pre-upgrade file: rollback.sh brings the PHP pools back.
    cmp engine-before.env "$lifecycle_state/previous/.env.prod"
done
# Customised pools stay; the key is written and the release's pools are only suggested.
php_shape 's/^HEPTAPOD_FAST_CONCURRENCY=.*/HEPTAPOD_FAST_CONCURRENCY=3/' 's/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT=1800m/'
env -u COMPOSE_FILE ./scripts/upgrade.sh > engine-custom.log 2>&1 || { cat engine-custom.log >&2; exit 1; }
printf '%s\n' "$engine_line" | cat engine-before.env - | settings /dev/stdin > engine-expected.txt
settings .env.prod | cmp engine-expected.txt -
grep -qx 'Rust check engine: your PHP worker pool values in .env.prod stay. With the engine running every listed type, these are enough: HEPTAPOD_FAST_CONCURRENCY=1 HEPTAPOD_CRAWL_CONCURRENCY=0 HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=256 WORKER_MEMORY_LIMIT=560m.' engine-custom.log
# A set key, also an empty one (opt-out), is the operator's decision: the file stays byte-identical.
for decided in 'HEPTAPOD_RUST_ENGINE_CHECK_TYPES=uptime' 'HEPTAPOD_RUST_ENGINE_CHECK_TYPES='; do
    php_shape 's/^HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=.*/HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768/' 's/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT=1640m/'
    printf '%s\n' "$decided" >> .env.prod
    cp .env.prod engine-before.env
    env -u COMPOSE_FILE ./scripts/upgrade.sh > engine-decided.log 2>&1 || { cat engine-decided.log >&2; exit 1; }
    cmp engine-before.env .env.prod
    if grep -q '^Rust check engine' engine-decided.log; then echo "Upgrade changed the decided $decided" >&2; exit 1; fi
done
# Duplicate or exported definitions refuse before any change and before maintenance.
for ambiguous in 'HEPTAPOD_RUST_ENGINE_CHECK_TYPES=uptime\nHEPTAPOD_RUST_ENGINE_CHECK_TYPES=\n' 'export HEPTAPOD_RUST_ENGINE_CHECK_TYPES=uptime\n'; do
    php_shape 's/^HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=.*/HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768/' 's/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT=1640m/'
    # The format is the test's own fixed string.
    # shellcheck disable=SC2059
    printf "$ambiguous" >> .env.prod
    cp .env.prod engine-before.env
    : > docker-operations.log
    if env -u COMPOSE_FILE ./scripts/upgrade.sh > engine-ambiguous.log 2>&1; then cat engine-ambiguous.log >&2; exit 1; fi
    grep -q '^Ambiguous HEPTAPOD_RUST_ENGINE_CHECK_TYPES in .env.prod' engine-ambiguous.log
    cmp engine-before.env .env.prod
    [ "$(cat "$lifecycle_state/phase")" = committed ]
    if grep -q 'php artisan down' docker-operations.log; then exit 1; fi
done
# A refusal of the candidate preflight puts the pre-upgrade .env.prod back: the old stack keeps its pools.
php_shape 's/^HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=.*/HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768/' 's/^WORKER_MEMORY_LIMIT=.*/WORKER_MEMORY_LIMIT=1640m/'
: > docker-operations.log
if STUB_WORKER_MEMORY_FAIL=true env -u COMPOSE_FILE ./scripts/upgrade.sh > engine-refused.log 2>&1; then cat engine-refused.log >&2; exit 1; fi
grep -q '^Rust check engine: wrote' engine-refused.log && grep -q 'Upgrade aborted before maintenance; old stack untouched.' engine-refused.log
cmp engine-before.env .env.prod
if grep -q 'php artisan down' docker-operations.log; then exit 1; fi
mv with-engine.env .env.prod
printf 'PASS: an unset engine key gets the default list with one opt-out line, profile pools shrink and customised ones stay with a suggestion, a set or empty key stays byte-identical, duplicates and exports refuse, and the snapshot and an abort keep the pre-upgrade .env.prod\n'
# end case
# case legacy-inspect-failure: a failed inspection of the legacy horizon container stops the upgrade before any orphan removal.
: > docker-operations.log
if STUB_LEGACY_HORIZON=true STUB_LEGACY_INSPECT_FAIL=true env -u COMPOSE_FILE ./scripts/upgrade.sh > legacy-inspect.log 2>&1; then cat legacy-inspect.log >&2; echo 'Failed legacy inspection was ignored' >&2; exit 1; fi
if grep -q 'up -d --remove-orphans' docker-operations.log; then echo 'Orphans removed after a failed legacy inspection' >&2; exit 1; fi
grep -q 'Error: inspection failed' legacy-inspect.log
grep -q 'Upgrade aborted before any data change; old version resumed.' legacy-inspect.log
printf 'PASS: a failed legacy horizon inspection stops the upgrade before orphan removal and resumes the old stack\n'
# end case
# case legacy-two-ids: each legacy horizon container is drained on its own before the orphan removal.
: > all-operations.log
STUB_LEGACY_HORIZON=two env -u COMPOSE_FILE ./scripts/upgrade.sh > legacy-two.log 2>&1 || { cat legacy-two.log >&2; exit 1; }
awk '
    / \| stop --time 1275 legacy-a \| / { if (orphans) exit 1; a=1 }
    / \| stop --time 1275 legacy-b \| / { if (orphans) exit 1; b=1 }
    /up -d --remove-orphans/ { orphans=1 }
    END { if (!a || !b || !orphans) exit 1 }
' all-operations.log
printf 'PASS: two legacy horizon containers are stopped one by one with the drain grace before orphan removal\n'
# end case
# case readiness: a worker pool still STARTING and then FATAL fails the upgrade before release intent.
rm -f worker-status-calls
if STUB_WORKER_STATES=fatal env -u COMPOSE_FILE ./scripts/upgrade.sh > not-ready.log 2>&1; then cat not-ready.log >&2; echo 'A crash-looping worker passed the upgrade gate' >&2; exit 1; fi
grep -q '^Worker readiness failed:' not-ready.log
[ "$(cat "$lifecycle_state/phase")" = starting-writers ] && [ ! -f "$lifecycle_state/release-intent" ]
# Reset the stub instance: later cases start from a committed upgrade.
printf 'committed\n' > "$lifecycle_state/phase"
printf 'PASS: a FATAL worker pool fails the upgrade in phase starting-writers, before release intent\n'
# end case
# Horizon's leftover keys are deleted in its own namespace (REDIS_DB, HORIZON_PREFIX); a REDIS_URL is not resolved here.
cp .env.prod with-namespace.env
printf 'REDIS_DB=2\nHORIZON_PREFIX=custom_horizon:\n' >> .env.prod
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh > namespace.log 2>&1 || { cat namespace.log >&2; exit 1; }
# The Lua script spans lines in the log: the call starts on one line, its arguments end another.
grep -q 'exec -T redis redis-cli -n 2 eval ' docker-operations.log && grep -q ' 0 custom_horizon:\*$' docker-operations.log
cp with-namespace.env .env.prod
printf 'REDIS_URL=redis://redis.example.test:6379/0\n' >> .env.prod
: > docker-operations.log
env -u COMPOSE_FILE ./scripts/upgrade.sh > namespace.log 2>&1 || { cat namespace.log >&2; exit 1; }
grep -q '^WARNING: Horizon Redis cleanup skipped: REDIS_URL is set' namespace.log
if grep -q 'redis-cli' docker-operations.log; then echo 'Cleanup ran against an unresolved REDIS_URL' >&2; exit 1; fi
mv with-namespace.env .env.prod
printf 'PASS: Horizon key cleanup uses REDIS_DB and HORIZON_PREFIX, and says it skipped when REDIS_URL is set\n'
cp .env.prod failure-before.env
: > all-operations.log
: > docker-operations.log
# An undersized worker cap refuses with the candidate image before maintenance, backup or migrations.
if STUB_WORKER_MEMORY_FAIL=true env -u COMPOSE_FILE ./scripts/upgrade.sh > worker-memory.log 2>&1; then cat worker-memory.log >&2; exit 1; fi
grep -q 'WORKER_MEMORY_LIMIT is 832m' worker-memory.log
grep -q 'Worker memory preflight did not pass' worker-memory.log
grep -q 'heptapod:worker-memory' docker-operations.log
if grep -q 'php artisan down\|backup:run\|RUN_MIGRATIONS=1' docker-operations.log; then echo 'Worker memory refusal reached maintenance' >&2; exit 1; fi
cmp failure-before.env .env.prod
[ ! -f "$lifecycle_state/phase" ]
printf 'PASS: undersized WORKER_MEMORY_LIMIT refuses before php artisan down, backup and migrations\n'
# Configured caps above host RAM minus the reserve refuse before maintenance too. MemTotal is faked; the real host is not read.
printf 'MemTotal:        3145728 kB\n' > small-host.meminfo
: > all-operations.log
: > docker-operations.log
if HEPTAPOD_HOST_MEMINFO="$PWD/small-host.meminfo" env -u COMPOSE_FILE ./scripts/upgrade.sh > host-memory.log 2>&1; then cat host-memory.log >&2; exit 1; fi
grep -q "Memory preflight failed: the enabled services' caps total [0-9]* MiB, but this host has 3072 MiB RAM minus a 512 MiB host reserve (2560 MiB)" host-memory.log
if grep -q 'php artisan down\|backup:run\|RUN_MIGRATIONS=1' docker-operations.log; then echo 'Host memory refusal reached maintenance' >&2; exit 1; fi
cmp failure-before.env .env.prod
[ ! -f "$lifecycle_state/phase" ]
printf 'PASS: caps above host RAM minus reserve refuse before php artisan down, backup and migrations\n'
: > all-operations.log
: > docker-operations.log
if FAIL_PULL=true env -u COMPOSE_FILE ./scripts/upgrade.sh > failed-pull.log 2>&1; then exit 1; fi
cat failed-pull.log
grep -q 'Cannot pull' failed-pull.log
if grep -q 'php artisan down\|backup:run' docker-operations.log; then echo 'Failed pull interrupted the old stack' >&2; exit 1; fi
cmp failure-before.env .env.prod
[ ! -f "$lifecycle_state/phase" ]
: > docker-operations.log
if STUB_BAD_REVISION=true env -u COMPOSE_FILE ./scripts/upgrade.sh > bad-revision.log 2>&1; then exit 1; fi
grep -q 'Revision label mismatch' bad-revision.log
if grep -q 'php artisan down\|backup:run' docker-operations.log; then exit 1; fi
cmp failure-before.env .env.prod
: > docker-operations.log
# case disk-rule: a release image missing from the local store keeps the pull allowance (12 GiB minimum + 2 x the
# database); with every release image present only the backup share counts (6 GiB minimum + 2 x the database).
rm -f stub-pulled-*
: > all-operations.log
release_commit=$(printf '%040d' 1)
if STUB_MISSING_IMAGE=lighthouse STUB_FREE_KB=12582913 env -u COMPOSE_FILE ./scripts/upgrade.sh > restore-headroom.log 2>&1; then exit 1; fi
grep -qx "Disk preflight: reserving 6 GiB for the image pull and 6 GiB backup headroom plus 2 x the database size (the release images for $release_commit are not all present locally)." restore-headroom.log
grep -q 'require 12582914 KiB (minimum 12 GiB: 6 GiB image pull/unpack' restore-headroom.log
if grep -q 'php artisan down\|backup:run' docker-operations.log || grep -q '| pull ' all-operations.log; then exit 1; fi
cmp failure-before.env .env.prod
: > docker-operations.log
: > all-operations.log
if STUB_FREE_KB=6291457 env -u COMPOSE_FILE ./scripts/upgrade.sh > present-headroom.log 2>&1; then exit 1; fi
grep -qx "Disk preflight: the release images for $release_commit are already present locally; reserving 6 GiB backup headroom plus 2 x the database size, no image pull space." present-headroom.log
grep -q 'require 6291458 KiB (minimum 6 GiB backup headroom; the release images are already present locally)' present-headroom.log
if grep -q 'php artisan down\|backup:run' docker-operations.log || grep -q '| pull ' all-operations.log; then exit 1; fi
cmp failure-before.env .env.prod
STUB_FREE_KB=6291458 env -u COMPOSE_FILE ./scripts/upgrade.sh > present-upgrade.log 2>&1 || { cat present-upgrade.log >&2; exit 1; }
[ "$(cat "$lifecycle_state/phase")" = committed ]
cp failure-before.env .env.prod
cat bad-revision.log restore-headroom.log present-headroom.log
printf 'PASS: a missing release image keeps the 12 GiB pull and backup rule; present release images need 6 GiB plus 2 x the database, and the preflight names the rule\n'
# end case
: > all-operations.log
if FAIL_BACKUP=true env -u COMPOSE_FILE ./scripts/upgrade.sh > failed-backup.log 2>&1; then exit 1; fi
grep -q 'Upgrade aborted before any data change; old version resumed' failed-backup.log
grep -q 'php artisan up | phase=resumed |' all-operations.log
[ ! -f "$lifecycle_state/phase" ]
cmp failure-before.env .env.prod
cat failed-backup.log
: > docker-operations.log
if APP_IMAGE='' env -u COMPOSE_FILE ./scripts/upgrade.sh > empty-export.log 2>&1; then exit 1; fi
grep -q 'Unset exported APP_IMAGE' empty-export.log
if LIGHTHOUSE_IMAGE='' env -u COMPOSE_FILE ./scripts/upgrade.sh > empty-lighthouse-export.log 2>&1; then exit 1; fi
grep -q 'Unset exported LIGHTHOUSE_IMAGE' empty-lighthouse-export.log
if grep -q 'php artisan down\|backup:run' docker-operations.log; then exit 1; fi
cmp failure-before.env .env.prod
if STUB_DIRTY=true env -u COMPOSE_FILE ./scripts/upgrade.sh > dirty.log 2>&1; then exit 1; fi
grep -q 'Dirty checkout has no published image; inspect git diff' dirty.log
# All lifecycle entry points share the lock.
flock "$fresh/$lifecycle_dir/lifecycle.lock" sh -c 'touch lock-held; sleep 5' &
lock_pid=$!
while [ ! -f lock-held ]; do sleep 0.1; done
if env -u COMPOSE_FILE ./scripts/upgrade.sh > locked.log 2>&1; then exit 1; fi
grep -q 'Another install/upgrade/rollback is running' locked.log
if env -u COMPOSE_FILE ./scripts/install.sh --domain extra.example.com > locked.log 2>&1; then exit 1; fi
grep -q 'Another install/upgrade/rollback is running' locked.log
if env -u COMPOSE_FILE ./scripts/rollback.sh > locked.log 2>&1; then exit 1; fi
grep -q 'Another install/upgrade/rollback is running' locked.log
cat locked.log
wait "$lock_pid"
printf 'PASS: image failure never freezes; immutable pins, one-shot preparation, writer ordering and lifecycle lock\n'
: > docker-operations.log
if env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-git.log 2>&1; then exit 1; fi
grep -Fq 'This is a Git checkout: run git fetch --tags && git checkout <tag> first' bundle-git.log
[ ! -s docker-operations.log ]
# A bundle install: the instance root keeps .env.prod, .heptapod and the operator's compose.rc.yaml; each release
# is releases/<tag>, current names one, and every top-level bundle entry is the root symlink current/<entry>.
# Each fake release's upgrade.sh records every open and, after its canonical-path rerun, its start; its helpers
# record which release's script sourced them, and its operations.md carries a marker line. The stub images carry revision 000...001; STUB_RUNNING_REVISION is the
# running app's label.
bundle_revision=$(printf '%040d' 1)
installed_revision=$(printf '%040d' 9)
# build_bundle TAG REVISION [SHELL]: the branch's bundle with those markers; SHELL changes it before packing.
build_bundle() {
    sh "$root/scripts/build-release-bundle.sh" "$1" "$2" "$fresh/build" > /dev/null
    tar -xzf "$fresh/build/heptapod-$1.tar.gz" -C "$fresh/build"
    bundle_dir=$fresh/build/heptapod-$1
    sed -i "/^release_dir=/a printf 'bundle upgrade.sh %s %s\\\\n' '$1' \"\$*\" >> '$fresh/reexec.log'" "$bundle_dir/scripts/upgrade.sh"
    sed -i "2i printf 'opened upgrade.sh %s\\\\n' '$1' >> '$fresh/opened.log'" "$bundle_dir/scripts/upgrade.sh"
    for helper in lifecycle-lock.sh release-image.sh; do
        sed -i "2i printf '%s of %s from %s\\\\n' '$helper' '$1' \"\${release_dir##*/}\" >> '$fresh/sourced.log'" "$bundle_dir/scripts/$helper"
    done
    printf '\nfake %s\n' "$1" >> "$bundle_dir/docs/deploy/operations.md"
    if [ -n "${3:-}" ]; then (cd "$bundle_dir" && eval "$3"); fi
    mkdir -p "$fresh/release/$1"
    tar -C "$fresh/build" -czf "$fresh/release/$1/heptapod-$1.tar.gz" "heptapod-$1"
    (cd "$fresh/release/$1" && sha256sum "heptapod-$1.tar.gz" > "heptapod-$1.tar.gz.sha256")
}
# Rewrites the MANIFEST so that it lists every file in the bundle directory, REVISION last.
relist() {
    { find . -type f ! -name REVISION | LC_ALL=C sort; echo ./REVISION; } > ../MANIFEST.new
    mv ../MANIFEST.new MANIFEST
}
root_entries() { sed 's|^\./||; s|/.*||' "$1/MANIFEST" | LC_ALL=C sort -u; }
build_bundle v9.9.8 "$installed_revision"
build_bundle v9.9.9 "$bundle_revision"
build_bundle v9.9.10 "$bundle_revision"
build_bundle v9.9.20 "$bundle_revision"
build_bundle v9.9.21 "$bundle_revision"
build_bundle v9.9.22 "$bundle_revision"
# v9.9.30 and v9.9.31 drop LICENSE and the docker directory and ship a new top-level entry; v9.9.40 restores them.
for discontinuing in v9.9.30 v9.9.31; do
    build_bundle "$discontinuing" "$bundle_revision" 'rm -r LICENSE docker && printf new > NEW_ENTRY && relist'
done
build_bundle v9.9.40 "$bundle_revision"
build_bundle v9.9.41 "$bundle_revision"
mkdir -p "$fresh/api/releases" git-layout
printf '{"tag_name": "v9.9.9"}' > "$fresh/api/releases/latest"
export HEPTAPOD_RELEASE_API="file://$fresh/api" HEPTAPOD_RELEASE_DOWNLOAD="file://$fresh/release"
mv scripts compose.prod.yaml compose.proxy.yaml .env.prod.example git-layout/
mkdir releases
mv "$fresh/build/heptapod-v9.9.8" releases/v9.9.8
ln -s releases/v9.9.8 current
for entry in $(root_entries current); do ln -s "current/$entry" "$entry"; done
# An older release folder that pruning removes; v9.9.8 is the deployed release, as an earlier upgrade recorded it.
cp -pR releases/v9.9.8 releases/v9.9.7
mkdir -p "$lifecycle_state"
printf 'v9.9.8\n' > "$lifecycle_state/deployed-release"
cp .env.prod bundle-before.env
cp compose.rc.yaml compose.rc.before
installed_entries=$(root_entries current)
: > reexec.log
: > sourced.log
: > opened.log
# The installed release is unchanged: current, every root symlink, the release folders, configuration and the override.
installed_unchanged() {
    [ "$(readlink current)" = releases/v9.9.8 ]
    [ "$(cat RELEASE)" = v9.9.8 ]
    [ "$(cat REVISION)" = "$installed_revision" ]
    for entry in $installed_entries; do [ "$(readlink "$entry")" = "current/$entry" ]; done
    [ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.7 v9.9.8 ' ]
    [ ! -e .current.tmp ]
    cmp bundle-before.env .env.prod
    cmp compose.rc.before compose.rc.yaml
    if grep -v '^bundle upgrade.sh v9.9.8 ' reexec.log; then echo 'Another release ran' >&2; exit 1; fi
}
# Compose's project identity from the instance root: name, project directory (build context), volume names and
# the env_file .env.prod. Unchanged by a current swap.
compose_identity() {
    env -u COMPOSE_PROJECT_NAME "$REAL_DOCKER" compose --env-file .env.prod config --format json |
        jq -c '{name, context: .services.app.build.context, volumes: [.volumes[].name] | sort, app_key: .services.app.environment.APP_KEY}'
}
identity_before=$(compose_identity)
printf '%s\n' "$identity_before" | jq -e --arg root "$fresh" --arg key "$(sed -n 's/^APP_KEY=//p' .env.prod)" \
    '.name == "heptapod" and .context == $root and .app_key == $key and (.volumes | index("heptapod_postgres") != null)' > /dev/null
: > docker-operations.log
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --staged "$bundle_revision" > bundle-staged.log 2>&1; then exit 1; fi
grep -Fq "does not match REVISION $installed_revision" bundle-staged.log
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --build > bundle-build.log 2>&1; then exit 1; fi
grep -Fq -- '--build needs a Git checkout' bundle-build.log
cp "$fresh/release/v9.9.9/heptapod-v9.9.9.tar.gz.sha256" bundle.sha256
printf '%064d  heptapod-v9.9.9.tar.gz\n' 0 > "$fresh/release/v9.9.9/heptapod-v9.9.9.tar.gz.sha256"
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-mismatch.log 2>&1; then exit 1; fi
grep -Fq 'Checksum mismatch for heptapod-v9.9.9.tar.gz' bundle-mismatch.log
mv bundle.sha256 "$fresh/release/v9.9.9/heptapod-v9.9.9.tar.gz.sha256"
installed_unchanged
# Checksum-valid hostile bundles: an unlisted or listed .env.prod, a listed .heptapod, current or releases path,
# an unterminated MANIFEST, an unlisted symlink, and a new top-level entry that an operator file at the root
# already uses.
build_bundle v9.9.11 "$bundle_revision" "printf 'APP_KEY=planted\\n' > .env.prod"
build_bundle v9.9.12 "$bundle_revision" "printf 'APP_KEY=planted\\n' > .env.prod && relist"
build_bundle v9.9.13 "$bundle_revision" 'mkdir .heptapod && printf planted > .heptapod/lifecycle.lock && relist'
build_bundle v9.9.14 "$bundle_revision" 'truncate -s -1 MANIFEST'
build_bundle v9.9.15 "$bundle_revision" 'mkdir current && printf planted > current/x && relist'
build_bundle v9.9.16 "$bundle_revision" 'mkdir -p releases/v9.9.8 && printf planted > releases/v9.9.8/x && relist'
build_bundle v9.9.17 "$bundle_revision" 'printf new > notes.txt && relist'
build_bundle v9.9.18 "$bundle_revision" 'ln -s /etc/passwd scripts/passwd'
# The fixtures are what they claim.
grep -Fxq ./.env.prod "$fresh/build/heptapod-v9.9.12/MANIFEST"
grep -Fxq ./.heptapod/lifecycle.lock "$fresh/build/heptapod-v9.9.13/MANIFEST"
[ -n "$(tail -c 1 "$fresh/build/heptapod-v9.9.14/MANIFEST")" ]
grep -Fxq ./current/x "$fresh/build/heptapod-v9.9.15/MANIFEST"
grep -Fxq ./releases/v9.9.8/x "$fresh/build/heptapod-v9.9.16/MANIFEST"
[ -L "$fresh/build/heptapod-v9.9.18/scripts/passwd" ]
for hostile in v9.9.11 v9.9.12 v9.9.13 v9.9.14 v9.9.15 v9.9.16 v9.9.18; do
    if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to "$hostile" > bundle-manifest.log 2>&1; then exit 1; fi
    grep -Fq "heptapod-$hostile.tar.gz does not match its MANIFEST. Nothing was changed." bundle-manifest.log
    installed_unchanged
    [ "$(cat "$lifecycle_dir/lifecycle.lock")" = '' ]
done
printf 'operator notes\n' > notes.txt
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.17 > bundle-entry.log 2>&1; then exit 1; fi
grep -Fq "Refusing $fresh/notes.txt: expected a symlink to current/notes.txt owned by root or you. current is unchanged." bundle-entry.log
[ "$(cat notes.txt)" = 'operator notes' ]
rm notes.txt
installed_unchanged
[ ! -s docker-operations.log ]
printf 'PASS: a stale --staged, --build, a checksum mismatch, a state or reserved path, an unterminated MANIFEST, an unlisted symlink and a conflicting root entry refuse before current or a service changes\n'
# Only vX.Y.Z releases exist; fields compare as numbers. The fixture has no older bundle: refusals precede any download.
for invalid in v9.9.10-rc.1 v1.0.0-alpha10 v1.0.0-alpha2; do
    if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to "$invalid" > bundle-tag.log 2>&1; then exit 1; fi
    grep -Fq "Invalid release tag: $invalid. Heptapod publishes only vX.Y.Z release tags" bundle-tag.log
done
printf '{"tag_name": "v9.9.11-rc.1"}' > "$fresh/api/releases/latest"
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh > bundle-tag.log 2>&1; then exit 1; fi
grep -Fq 'Invalid release tag: v9.9.11-rc.1. Heptapod publishes only vX.Y.Z release tags' bundle-tag.log
printf '{"tag_name": "v9.9.9"}' > "$fresh/api/releases/latest"
for older in v9.9.7 v0.9.99; do
    if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to "$older" > bundle-downgrade.log 2>&1; then cat bundle-downgrade.log >&2; exit 1; fi
    grep -Fq "Refusing to downgrade from v9.9.8 to $older. Returning to an older release means restoring a backup taken with it" bundle-downgrade.log
done
# The installed tag is read from RELEASE: compare v0.10.0 and v0.9.0 without another release folder.
printf 'v0.10.0\n' > releases/v9.9.8/RELEASE
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v0.9.0 > bundle-downgrade.log 2>&1; then exit 1; fi
grep -Fq 'Refusing to downgrade from v0.10.0 to v0.9.0' bundle-downgrade.log
printf 'v0.9.0\n' > releases/v9.9.8/RELEASE
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v0.10.0 > bundle-newer.log 2>&1; then exit 1; fi
grep -Fq "Cannot download file://$fresh/release/v0.10.0/heptapod-v0.10.0.tar.gz" bundle-newer.log
if grep -q Refusing bundle-newer.log; then exit 1; fi
printf 'v9.9.8\n' > releases/v9.9.8/RELEASE
STUB_RUNNING_REVISION=$installed_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.8 > bundle-same.log
grep -Fxq 'Release v9.9.8 is already deployed; nothing to upgrade.' bundle-same.log
installed_unchanged
[ ! -s docker-operations.log ]
printf 'PASS: pre-release tags are refused, v0.10.0 is newer than v0.9.0, older targets are refused and the deployed release is a no-op\n'
# Seams: STUB_KILL_MV_TO stops the host (SIGKILL of the upgrade's process group) just before mv -T onto that
# path; STUB_FOREIGN_PATH reports another owner for that one path; STUB_SWAP_BEFORE_LOCK points current there
# just before this run takes the lock, as another lifecycle run would after this run's first check;
# STUB_SWAP_ON_RESOLVE points current there once, just before a script resolves its own path.
REAL_MV=$(command -v mv)
REAL_STAT=$(command -v stat)
REAL_FLOCK=$(command -v flock)
REAL_READLINK=$(command -v readlink)
export REAL_MV REAL_STAT REAL_FLOCK REAL_READLINK
cat > "$fresh/bin/mv" <<'SH'
#!/bin/sh
if [ -n "${STUB_KILL_MV_TO:-}" ] && [ "$1" = -T ] && [ "$3" = "$STUB_KILL_MV_TO" ]; then kill -KILL 0; fi
exec "$REAL_MV" "$@"
SH
cat > "$fresh/bin/stat" <<'SH'
#!/bin/sh
if [ "$1 $2" = '-c %u' ] && [ "$3" = "${STUB_FOREIGN_PATH:-}" ]; then echo 1234; else exec "$REAL_STAT" "$@"; fi
SH
cat > "$fresh/bin/flock" <<'SH'
#!/bin/sh
if [ -n "${STUB_SWAP_BEFORE_LOCK:-}" ]; then ln -sfn "$STUB_SWAP_BEFORE_LOCK" current; fi
exec "$REAL_FLOCK" "$@"
SH
cat > "$fresh/bin/readlink" <<'SH'
#!/bin/sh
if [ -n "${STUB_SWAP_ON_RESOLVE:-}" ] && [ "$1" = -f ] && [ ! -e resolve-swapped ]; then : > resolve-swapped; ln -sfn "$STUB_SWAP_ON_RESOLVE" current; fi
exec "$REAL_READLINK" "$@"
SH
chmod +x "$fresh/bin/mv" "$fresh/bin/stat" "$fresh/bin/flock" "$fresh/bin/readlink"
# A symlinked lock file, lifecycle state, current or root entry owned by another user, current naming another
# release, a root entry that is no symlink, a symlinked releases/ and a Git checkout beside current: refused. The
# run targets the deployed release, so without its guard it would succeed as a no-op.
unsafe_refused() {
    if STUB_RUNNING_REVISION=$installed_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.8 > bundle-state.log 2>&1; then cat bundle-state.log >&2; exit 1; fi
    grep -Fq "$1" bundle-state.log || { cat bundle-state.log >&2; exit 1; }
}
mkdir -p "$fresh/outside"
printf 'keep\n' > "$fresh/outside/lifecycle.lock"
chmod 644 "$fresh/outside/lifecycle.lock"
rm "$lifecycle_dir/lifecycle.lock"
ln -s "$fresh/outside/lifecycle.lock" "$lifecycle_dir/lifecycle.lock"
unsafe_refused "Refusing $fresh/.heptapod/lifecycle.lock: it is a symlink or owned by another user. Nothing was changed."
[ "$(cat "$fresh/outside/lifecycle.lock")" = keep ]
[ "$(stat -c %a "$fresh/outside/lifecycle.lock")" = 644 ]
rm "$lifecycle_dir/lifecycle.lock"
STUB_FOREIGN_PATH=.heptapod unsafe_refused "Refusing $fresh/.heptapod: it is a symlink or owned by another user. Nothing was changed."
STUB_FOREIGN_PATH=releases unsafe_refused "Refusing $fresh/releases: it is a symlink or owned by another user. Nothing was changed."
STUB_FOREIGN_PATH=current unsafe_refused "Refusing $fresh/current: expected a symlink to releases/v9.9.8, the release of this script, owned by root or you."
STUB_FOREIGN_PATH=scripts unsafe_refused "Refusing $fresh/scripts: expected a symlink to current/scripts owned by root or you. Nothing was changed."
ln -sfn releases/v9.9.7 current
if STUB_RUNNING_REVISION=$installed_revision STUB_NO_GIT=true env -u COMPOSE_FILE releases/v9.9.8/scripts/upgrade.sh --to v9.9.8 > bundle-state.log 2>&1; then exit 1; fi
grep -Fq "Refusing $fresh/current: expected a symlink to releases/v9.9.8, the release of this script" bundle-state.log
ln -sfn releases/v9.9.8 current
STUB_SWAP_BEFORE_LOCK=releases/v9.9.7 unsafe_refused "Refusing $fresh/current: expected a symlink to releases/v9.9.8, the release of this script"
ln -sfn releases/v9.9.8 current
mv compose.proxy.yaml compose.proxy.link
cp current/compose.proxy.yaml compose.proxy.yaml
unsafe_refused "Refusing $fresh/compose.proxy.yaml: expected a symlink to current/compose.proxy.yaml owned by root or you. Nothing was changed."
mv compose.proxy.link compose.proxy.yaml
mv releases moved-releases
ln -s moved-releases releases
unsafe_refused "Refusing $fresh/moved-releases/v9.9.8: a release bundle runs from releases/<tag> below its installation directory"
[ ! -e moved-releases/v9.9.8/.heptapod ]
rm releases
mv moved-releases releases
mkdir .git
unsafe_refused "Refusing $fresh: it holds both a Git checkout (.git) and a release folder link (current)."
rmdir .git
installed_unchanged
[ ! -s docker-operations.log ]
printf 'PASS: symlinked or foreign-owned state, current or root entries, another release in current (also swapped just before the lock), a moved releases/ and .git beside current refuse before any change\n'
# The host stops just before the release folder is published, then just before current is swapped: neither run
# changes current, a service or .env.prod; the second run deletes the first run's unpacked .tmp folder.
for kill_at in releases/v9.9.9 current; do
    if STUB_KILL_MV_TO=$kill_at STUB_NO_GIT=true setsid -w env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-killed.log 2>&1; then exit 1; fi
    [ "$(readlink current)" = releases/v9.9.8 ]
    cmp bundle-before.env .env.prod
    [ ! -s docker-operations.log ]
    if grep -q 'upgrade.sh v9.9.9' reexec.log; then exit 1; fi
    case "$kill_at" in
        releases/v9.9.9) [ -d releases/.v9.9.9.tmp/heptapod-v9.9.9 ]; [ ! -e releases/v9.9.9 ] ;;
        current) [ ! -e releases/.v9.9.9.tmp/heptapod-v9.9.9 ]; [ -d releases/v9.9.9 ]; [ "$(readlink .current.tmp)" = releases/v9.9.9 ] ;;
    esac
done
# A changed file in the unswapped release folder: the next run unpacks the verified archive again.
printf 'tampered\n' >> releases/v9.9.9/docs/deploy/operations.md
[ "$identity_before" = "$(compose_identity)" ]
printf 'PASS: an upgrade killed before publishing or before the current swap leaves current, the stack and .env.prod unchanged\n'
# Then the image pull fails after the swap: the old stack keeps serving, current names v9.9.9, and a retry of the
# same target continues with the published revision instead of reporting it as deployed.
: > all-operations.log
if FAIL_PULL=true STUB_RUNNING_REVISION=$installed_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-pull-failed.log 2>&1; then exit 1; fi
grep -Fq 'Cannot pull' bundle-pull-failed.log
grep -Fq "Published v9.9.9 ($bundle_revision) as releases/v9.9.9; continuing with its upgrade.sh." bundle-pull-failed.log
[ "$(readlink current)" = releases/v9.9.9 ]
[ "$(cat RELEASE)" = v9.9.9 ]
[ ! -e .current.tmp ]
diff -r "$fresh/build/heptapod-v9.9.9" releases/v9.9.9
if grep -q 'php artisan down' all-operations.log; then exit 1; fi
cmp bundle-before.env .env.prod
[ "$identity_before" = "$(compose_identity)" ]
STUB_RUNNING_REVISION=$installed_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-upgrade.log
grep -Fq "Release v9.9.9 is in place but not deployed (running revision $installed_revision); continuing its upgrade." bundle-upgrade.log
[ "$(grep -c '^bundle upgrade.sh v9.9.9 --staged' reexec.log)" = 2 ]
grep -q "| pull ghcr.io/heptapodwatch/heptapod-app:$bundle_revision |" all-operations.log
[ "$(cat "$lifecycle_state/phase")" = committed ]
# The pin adds only the release tag as the version the app reports, overriding the main image's sha-<short>.
printf 'HEPTAPOD_VERSION=v9.9.9\n' | cat bundle-before.env - | cmp - .env.prod
env -u COMPOSE_PROJECT_NAME "$REAL_DOCKER" compose --env-file .env.prod config --format json | jq -e '.services.app.environment.HEPTAPOD_VERSION == "v9.9.9"' > /dev/null
cmp compose.rc.before compose.rc.yaml
# The commit records v9.9.9 as deployed and v9.9.8 as previous; pruning keeps those two only.
[ "$(cat "$lifecycle_state/deployed-release")" = v9.9.9 ]
[ "$(cat "$lifecycle_state/previous-release")" = v9.9.8 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.8 v9.9.9 ' ]
grep -Fxq 'fake v9.9.9' docs/deploy/operations.md
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-same.log
grep -Fxq 'Release v9.9.9 is already deployed; nothing to upgrade.' bundle-same.log
printf 'PASS: --to publishes releases/v9.9.9 from the verified archive and pins its tag as HEPTAPOD_VERSION in .env.prod; after a failed image pull the same target continues to commit and prunes to current and previous, then is a no-op\n'
# A run opened through the root path while another run swaps current before the path is resolved: the opened
# v9.9.9 body only reruns the file its path names now, so v9.9.8's body runs with v9.9.8's helpers. A swap after
# resolution is refused under the lock (above).
: > opened.log
STUB_SWAP_ON_RESOLVE=releases/v9.9.8 STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --help > bundle-swap-on-resolve.log
rm resolve-swapped
[ "$(cat opened.log)" = "$(printf 'opened upgrade.sh v9.9.9\nopened upgrade.sh v9.9.8')" ]
[ "$(tail -n 1 reexec.log)" = 'bundle upgrade.sh v9.9.8 --help' ]
[ "$(tail -n 2 sourced.log)" = "$(printf 'lifecycle-lock.sh of v9.9.8 from v9.9.8\nrelease-image.sh of v9.9.8 from v9.9.8')" ]
ln -sfn releases/v9.9.9 current
printf 'PASS: a run whose current is swapped before it resolves its own path runs one release entirely\n'
# The publication of v9.9.10 stops before its swap, then v9.9.20 is the target: pruning keeps the previously
# deployed v9.9.9, not the never-deployed v9.9.10 that directory order would pick.
if STUB_KILL_MV_TO=current STUB_NO_GIT=true setsid -w env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.10 > bundle-killed.log 2>&1; then exit 1; fi
[ -d releases/v9.9.10 ]
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.20 > bundle-prune.log 2>&1
[ "$(readlink current)" = releases/v9.9.20 ]
[ "$(cat "$lifecycle_state/previous-release")" = v9.9.9 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.20 v9.9.9 ' ]
# The image pull of v9.9.21 fails after its swap, then v9.9.22 is the target: pruning keeps v9.9.20, not v9.9.21.
if FAIL_PULL=true STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.21 > bundle-pull-failed.log 2>&1; then exit 1; fi
[ "$(readlink current)" = releases/v9.9.21 ]
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.22 > bundle-prune.log 2>&1
[ "$(cat "$lifecycle_state/previous-release")" = v9.9.20 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.20 v9.9.22 ' ]
printf 'PASS: pruning keeps the previously deployed release after an interrupted publication or a failed pull of a release in between\n'
# Without arguments: the latest release, v9.9.30, which discontinues LICENSE and docker. A running container
# bind-mounts docker/prod, resolved into v9.9.22 when it was created: across two upgrades, also once the docker
# root link is gone, no release folder is removed.
printf '{"tag_name": "v9.9.30"}' > "$fresh/api/releases/latest"
STUB_BIND_SOURCE=$fresh/docker/prod STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh > bundle-latest.log 2>&1
grep -Fq "Published v9.9.30 ($bundle_revision) as releases/v9.9.30" bundle-latest.log
grep -Fq "WARNING: a running container bind-mounts $fresh/docker/prod from the installation directory, possibly from a release folder; no release folder was removed." bundle-latest.log
[ "$(tail -n 1 reexec.log)" = "bundle upgrade.sh v9.9.30 --staged $bundle_revision" ]
[ "$(cat RELEASE)" = v9.9.30 ]
[ "$(cat "$lifecycle_state/phase")" = committed ]
[ "$(readlink NEW_ENTRY)" = current/NEW_ENTRY ]
for discontinued in LICENSE docker; do [ ! -e "$discontinued" ]; [ ! -L "$discontinued" ]; done
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.20 v9.9.22 v9.9.30 ' ]
[ "$identity_before" = "$(compose_identity)" ]
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh > bundle-latest-again.log
grep -Fxq 'Release v9.9.30 is already deployed; nothing to upgrade.' bundle-latest-again.log
# An upgrade inside a script piped to sh leaves the rest of that script to sh (ssh host sh -s < script).
printf 'STUB_RUNNING_REVISION=%s STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.31 > bundle-bound.log 2>&1\necho after-upgrade > piped-tail.log\n' "$bundle_revision" | STUB_BIND_SOURCE=$fresh/docker/prod sh -s
[ "$(cat piped-tail.log)" = after-upgrade ]
rm piped-tail.log
grep -Fq 'Upgrade committed.' bundle-bound.log
grep -Fq "WARNING: a running container bind-mounts $fresh/docker/prod" bundle-bound.log
[ "$(cat "$lifecycle_state/previous-release")" = v9.9.30 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.20 v9.9.22 v9.9.30 v9.9.31 ' ]
# The same running revision after an aborted upgrade that resumed the old stack is not a completed deployment;
# its commit, with the container gone, prunes to current and the recorded previous release.
printf 'resumed\n' > "$lifecycle_state/phase"
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.31 > bundle-resumed.log 2>&1
grep -Fq 'Release v9.9.31 is in place but not deployed' bundle-resumed.log
[ "$(cat "$lifecycle_state/phase")" = committed ]
[ "$(cat "$lifecycle_state/previous-release")" = v9.9.30 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.30 v9.9.31 ' ]
if STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.9 > bundle-downgrade.log 2>&1; then exit 1; fi
grep -Fq 'Refusing to downgrade from v9.9.31 to v9.9.9' bundle-downgrade.log
# The previous release's own scripts no longer run: current names v9.9.31.
if STUB_NO_GIT=true env -u COMPOSE_FILE releases/v9.9.30/scripts/upgrade.sh > bundle-previous.log 2>&1; then exit 1; fi
grep -Fq "Refusing $fresh/current: expected a symlink to releases/v9.9.30, the release of this script" bundle-previous.log
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.40 > bundle-prune.log 2>&1
[ "$(readlink current)" = releases/v9.9.40 ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.31 v9.9.40 ' ]
[ "$(readlink LICENSE)" = current/LICENSE ]
[ "$(readlink docker)" = current/docker ]
[ ! -L NEW_ENTRY ]
# Altered history: a deployed-release that names no release must not become the previous release, and nothing is pruned
# until two committed upgrades have rebuilt the history.
printf 'garbage\n' > "$lifecycle_state/deployed-release"
STUB_RUNNING_REVISION=$bundle_revision STUB_NO_GIT=true env -u COMPOSE_FILE ./scripts/upgrade.sh --to v9.9.41 > bundle-bad-history.log 2>&1
[ "$(cat "$lifecycle_state/deployed-release")" = v9.9.41 ]
[ ! -e "$lifecycle_state/previous-release" ]
[ "$(LC_ALL=C ls -A releases | tr '\n' ' ')" = 'v9.9.31 v9.9.40 v9.9.41 ' ]
printf 'PASS: without arguments a bundle install upgrades to the latest release, then is a no-op; root entries follow the release; a container bind-mounting from the installation directory blocks pruning across two upgrades, also through a discontinued entry\n'
# No run mixed releases: every helper was sourced by a script of its own release, also right after a swap.
grep -Fxq 'lifecycle-lock.sh of v9.9.9 from v9.9.9' sourced.log
grep -Fxq 'release-image.sh of v9.9.20 from v9.9.20' sourced.log
awk '$3 != $5 { print "mixed generation: " $0; bad=1 } END { exit bad }' sourced.log
[ "$(grep -c '^bundle upgrade.sh v9.9.8 --to v9.9.9$' reexec.log)" -ge 1 ]
printf 'PASS: each run sources only its own release'"'"'s helpers; compose name, project directory, volumes and env_file stay the same across swaps\n'
for entry in $(root_entries current); do rm "$entry"; done
rm current compose.rc.before
rm -r releases reexec.log sourced.log opened.log
mv git-layout/* git-layout/.env.prod.example .
rmdir git-layout
rm "$fresh/bin/mv" "$fresh/bin/stat" "$fresh/bin/flock" "$fresh/bin/readlink"
: > all-operations.log
STUB_DIRTY=true env -u COMPOSE_FILE ./scripts/upgrade.sh --build
awk '
    / pull postgres redis [|]/ { if (down) exit 1; official=1 }
    /build --pull app lighthouse/ { if (down) exit 1; built=1 }
    /php artisan down/ { if (!official || !built) exit 1; down=1 }
    /builder prune -f --keep-storage 5GB/ { pruned=1 }
    END { if (!down || !pruned) exit 1 }
' all-operations.log
grep -Eq "^APP_IMAGE=$local_repository/app:[a-f0-9]{40}-dirty$" .env.prod
grep -Eq "^LIGHTHOUSE_IMAGE=$local_repository/lighthouse:[a-f0-9]{40}-dirty$" .env.prod
printf 'PASS: explicit dirty source build and official pulls precede maintenance; local pins and build-cache retention preserved\n'
STUB_TAGS=v9.9.7 env -u COMPOSE_FILE ./scripts/upgrade.sh
[ "$(grep '^HEPTAPOD_VERSION=' .env.prod)" = HEPTAPOD_VERSION=v9.9.7 ]
STUB_TAGS=v9.9.7 env -u COMPOSE_FILE ./scripts/upgrade.sh --build
if grep -q HEPTAPOD_VERSION .env.prod; then echo 'Source build on a release tag pinned it over git describe' >&2; exit 1; fi
model | jq -e '.services.app.environment | has("HEPTAPOD_VERSION") | not' > /dev/null
printf 'PASS: a pulled Git upgrade on release tag v9.9.7 pins it; a --build upgrade on the same tag keeps the baked git describe\n'
# Resume has already acquired images/archive. A stopped app and less than 12 GiB must not block the remaining DB work.
# The candidate was recorded on v9.9.7; HEAD moved to v9.9.9 before the resume.
sed 's/^RELEASE_VERSION=.*/RELEASE_VERSION=v9.9.7/' "$lifecycle_state/current.env" > "$lifecycle_state/candidate.env"
printf 'preparing\n' > "$lifecycle_state/phase"
rm "$lifecycle_state/release-intent"
: > all-operations.log
STUB_TAGS=v9.9.9 STUB_RUNNING=false STUB_FREE_KB=2 env -u COMPOSE_FILE ./scripts/upgrade.sh --resume
[ "$(cat "$lifecycle_state/phase")" = committed ]
grep -qx 'HEPTAPOD_VERSION=v9.9.7' .env.prod || { echo 'Resume pinned the live HEAD tag instead of the recorded version' >&2; exit 1; }
grep -q 'RUN_MIGRATIONS=0.*--name.*--entrypoint sh app' all-operations.log
if grep -q 'exec -T app php artisan down' all-operations.log; then echo 'Resume depended on a running app' >&2; exit 1; fi
cp "$lifecycle_state/current.env" "$lifecycle_state/candidate.env"
printf 'preparing\n' > "$lifecycle_state/phase"
rm "$lifecycle_state/release-intent"
: > all-operations.log
if STUB_MISSING_BACKUP=true STUB_RUNNING=false STUB_FREE_KB=1 env -u COMPOSE_FILE ./scripts/upgrade.sh --resume > missing-resume-backup.log 2>&1; then exit 1; fi
grep -q 'Cannot resume: cannot verify recorded lifecycle archive' missing-resume-backup.log
if grep -q 'RUN_MIGRATIONS=1' all-operations.log; then echo 'Resume ran preparation without its archive' >&2; exit 1; fi
cat missing-resume-backup.log
printf 'PASS: resume pins the recorded version, uses only DB headroom, works without the app, and refuses a missing archive before preparation\n'
