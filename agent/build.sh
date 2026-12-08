#!/bin/sh
# Builds the static release assets and their SHA256SUMS. CI and the release workflow both use it.
# Usage: agent/build.sh <version without v> <output dir>
set -eu
[ $# -eq 2 ] || {
    echo "usage: $0 <version> <output dir>" >&2
    exit 2
}
version=$1
mkdir -p "$2"
out=$(cd "$2" && pwd)
cd "$(dirname "$0")"

target_dir=${CARGO_TARGET_DIR:-target}

run_cargo() {
    if command -v cargo-auditable > /dev/null 2>&1; then
        cargo auditable "$@"
    else
        cargo "$@"
    fi
}

subcmd=build
if command -v cargo-zigbuild > /dev/null 2>&1 && command -v zig > /dev/null 2>&1; then
    subcmd=zigbuild
fi

build_target() {
    arch=$1
    target=$2
    HEPTAPOD_AGENT_VERSION="$version" \
        RUSTFLAGS="${RUSTFLAGS:-} -C target-feature=+crt-static" \
        run_cargo "$subcmd" --locked --release --target "$target"
    cp "$target_dir/$target/release/heptapod-agent" "$out/heptapod-agent-linux-$arch"
}

build_target amd64 x86_64-unknown-linux-musl
build_target arm64 aarch64-unknown-linux-musl

cp install.sh "$out/install.sh"
(cd "$out" && sha256sum heptapod-agent-linux-amd64 heptapod-agent-linux-arm64 install.sh > SHA256SUMS)
