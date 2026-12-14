# Sourced by install.sh and upgrade.sh. The worker memory preflight and the release's engine defaults.

# The PHP pool profiles of installs before the engine default (HEPTAPOD_FAST_CONCURRENCY=2, HEPTAPOD_CRAWL_CONCURRENCY=1):
# upgrade.sh moves an install that still holds one of them to the engine pools of .env.prod.example. Each pair must match
# WorkerMemoryBudget::requiredMiB() for one crawl worker (tests/Feature/WorkerMemoryBudgetTest.php pins both):
# default 768 MiB crawl limit -> 1640m, small 512 MiB -> 1320m.
php_default_crawl_memory_limit_mb=768
php_default_worker_memory_limit=1640m
php_small_crawl_memory_limit_mb=512
php_small_worker_memory_limit=1320m
# RAM the host keeps outside all container caps, estimated from its parts: kernel, page tables and slab
# (~150 MiB), dockerd plus containerd (~150 MiB), one containerd shim per container (~10 x 10 MiB), and
# sshd/journald/cron (~50 MiB), rounded up to 512 MiB for page cache under load. An estimate, not a measurement.
host_memory_reserve_mib=512

# MemTotal in MiB. HEPTAPOD_HOST_MEMINFO replaces /proc/meminfo only for deployment tests.
host_memory_mib() {
    meminfo=${HEPTAPOD_HOST_MEMINFO:-/proc/meminfo}
    total_kib=$(awk '$1 == "MemTotal:" { print $2 }' "$meminfo") || total_kib=
    case "$total_kib" in
        ''|*[!0-9]*) echo "Cannot read MemTotal from $meminfo; the memory preflight needs it. Check with: grep MemTotal $meminfo. Sizes: https://heptapod.watch/docs/getting-started/install/#server-size" >&2; exit 1 ;;
    esac
    echo $((total_kib / 1024))
}

# A value of this release's .env.prod.example, the one definition of the engine default list and its PHP pools.
release_default() {
    release_value=$(sed -n "s/^$1=//p" "${release_dir:-.}/.env.prod.example")
    [ -n "$release_value" ] || { echo "${release_dir:-.}/.env.prod.example defines no $1; the release files are incomplete." >&2; exit 1; }
    printf '%s\n' "$release_value"
}

# Refuses, before any service change, when the configured caps exceed host RAM minus the reserve, or when the
# worker cap is below the worker budget. The budget check runs in a throwaway worker container: same image,
# environment and mem_limit as the service, no dependencies started, no database access.
require_worker_memory() {
    total_mib=$(host_memory_mib)
    model=$(docker compose --env-file .env.prod config) || {
        echo 'Worker memory preflight could not read the Compose model; see the error above and check with: docker compose --env-file .env.prod config. See https://heptapod.watch/docs/running-it/configuration/' >&2
        exit 1
    }
    caps_mib=$(printf '%s\n' "$model" | awk '$1 == "mem_limit:" { value = $2; gsub(/"/, "", value); sum += value } END { printf "%d", sum / 1048576 }')
    available_mib=$((total_mib - host_memory_reserve_mib))
    if [ "$caps_mib" -gt "$available_mib" ]; then
        echo "Memory preflight failed: the enabled services' caps total ${caps_mib} MiB, but this host has ${total_mib} MiB RAM minus a ${host_memory_reserve_mib} MiB host reserve (${available_mib} MiB). Let the Rust engine run the checks with the smallest PHP pools (HEPTAPOD_RUST_ENGINE_CHECK_TYPES=$(release_default HEPTAPOD_RUST_ENGINE_CHECK_TYPES), HEPTAPOD_FAST_CONCURRENCY=$(release_default HEPTAPOD_FAST_CONCURRENCY), HEPTAPOD_CRAWL_CONCURRENCY=$(release_default HEPTAPOD_CRAWL_CONCURRENCY), WORKER_MEMORY_LIMIT=$(release_default WORKER_MEMORY_LIMIT)), disable browser services (--without-browser), or add RAM. Sizes: https://heptapod.watch/docs/getting-started/install/#server-size" >&2
        exit 1
    fi
    services=$(docker compose --env-file .env.prod config --services) || exit 1
    if ! printf '%s\n' "$services" | grep -qx worker; then
        echo 'Worker memory preflight skipped: this Compose model has no worker service.' >&2
        return 0
    fi
    # The command's verdict goes to stderr so it stays beside a refusal when callers capture stdout.
    if ! docker compose --env-file .env.prod run --rm --no-deps -T --entrypoint sh worker -ec \
        'mkdir -p "$LARAVEL_STORAGE_PATH/framework/cache"; exec php artisan heptapod:worker-memory' >&2; then
        echo 'Worker memory preflight did not pass; see the message above (an invalid .env.prod setting, or the required WORKER_MEMORY_LIMIT when the cap is too small); fix it in .env.prod and run the command again: https://heptapod.watch/docs/getting-started/install/#server-size' >&2
        exit 1
    fi
}
