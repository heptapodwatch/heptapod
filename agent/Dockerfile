FROM rust:1.100.1-alpine@sha256:18f976945a72e7862f00f6aa3b3c96e4abb0db4316dbb098498b0eb1b936c915

# hadolint ignore=DL3018
RUN apk add --no-cache musl-dev cargo-auditable cargo-zigbuild zig qemu-aarch64 file binutils \
    && rustup component add rustfmt clippy \
    && rustup target add x86_64-unknown-linux-musl aarch64-unknown-linux-musl

WORKDIR /src
