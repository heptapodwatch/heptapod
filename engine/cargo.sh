#!/usr/bin/env bash
# Runs cargo inside rust:1-slim using persistent host caches under ~/.cache/rust-engine/.
# Usage: engine/cargo.sh [--net] [--target-suffix <name>] <cargo args...>
set -euo pipefail

export DOCKER_HOST="${DOCKER_HOST:-unix:///run/user/1000/podman/podman.sock}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CACHE="${HOME}/.cache/rust-engine"
NET_ARGS=()
TARGET_SUFFIX=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --net)
            NET_ARGS=(--network rust-engine_default)
            shift
            ;;
        --target-suffix)
            TARGET_SUFFIX="-$2"
            shift 2
            ;;
        *)
            break
            ;;
    esac
done

mkdir -p "$CACHE/cargo-registry" "$CACHE/cargo-git" "$CACHE/target${TARGET_SUFFIX}"

exec docker run --rm \
    "${NET_ARGS[@]}" \
    -v "$ROOT:/workspace:z" \
    -v "$CACHE/cargo-registry:/usr/local/cargo/registry:z" \
    -v "$CACHE/cargo-git:/usr/local/cargo/git:z" \
    -v "$CACHE/target${TARGET_SUFFIX}:/target:z" \
    -e CARGO_TARGET_DIR=/target \
    -w /workspace/engine \
    heptapod-rust-dev:local \
    cargo "$@"
