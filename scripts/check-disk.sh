#!/bin/sh
# Docker images and the default named backup volume share the daemon's data filesystem.
# Run on the daemon host: a remote data-root path cannot be measured safely here.
# Arguments: the required KiB, and the minimum (default 12 GiB: 6 GiB for image download/unpacking and 6 GiB for a
# backup; upgrade.sh passes 6 GiB when the release images are already in the local store).
require_deployment_disk() {
    minimum_kb=${2:-12582912}
    required_kb=${1:-$minimum_kb}
    [ "$required_kb" -ge "$minimum_kb" ] || required_kb=$minimum_kb
    if [ "$minimum_kb" -ge 12582912 ]; then
        disk_rule='minimum 12 GiB: 6 GiB image pull/unpack + 6 GiB backup headroom; source builds also require 2 x expected build size'
    else
        disk_rule='minimum 6 GiB backup headroom; the release images are already present locally'
    fi
    docker_root=$(docker info --format '{{.DockerRootDir}}')
    [ -n "$docker_root" ] || { echo 'Cannot locate Docker data root; deployment refused. Check that docker info works, then run the command again: https://heptapod.watch/docs/getting-started/install/#server-size' >&2; exit 1; }
    disk_usage=$(df -Pk "$docker_root")
    free_kb=$(printf '%s\n' "$disk_usage" | awk 'END { print $4 }')
    case "$free_kb" in
        ''|*[!0-9]*) echo "Cannot measure free disk space on Docker data root: $docker_root; deployment refused. Check df -Pk $docker_root, then run the command again: https://heptapod.watch/docs/getting-started/install/#server-size" >&2; exit 1 ;;
    esac
    if ! awk -v free="$free_kb" -v required="$required_kb" 'BEGIN { exit !(free >= required) }'; then
        echo "Insufficient disk space on Docker data root $docker_root: ${free_kb} KiB free; require ${required_kb} KiB (${disk_rule}). Free disk space (docker system df shows what Docker uses); deployment refused before service changes. Sizes: https://heptapod.watch/docs/getting-started/install/#server-size" >&2
        exit 1
    fi
}

# Candidate images and the archive already exist during resume; reserve only the remaining DB headroom.
require_resume_disk() {
    remaining_kb=$1
    docker_root=$(docker info --format '{{.DockerRootDir}}')
    [ -n "$docker_root" ] || { echo 'Cannot locate Docker data root; resume refused.' >&2; exit 1; }
    disk_usage=$(df -Pk "$docker_root")
    free_kb=$(printf '%s\n' "$disk_usage" | awk 'END { print $4 }')
    case "$free_kb" in ''|*[!0-9]*) echo 'Cannot measure remaining resume disk space.' >&2; exit 1 ;; esac
    if ! awk -v free="$free_kb" -v required="$remaining_kb" 'BEGIN { exit !(free >= required) }'; then
        echo "Insufficient remaining resume disk space on $docker_root: $free_kb KiB free; require $remaining_kb KiB (2 x current database size; images and verified archive are already present)." >&2
        exit 1
    fi
}
