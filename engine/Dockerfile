FROM rust:alpine@sha256:1906bb6dd3d6de828a5b0707f06fb35c1f1de4e79c3bceb0193df54e7caa6d32 AS builder

# hadolint ignore=DL3018
RUN apk add --no-cache musl-dev cargo-auditable

WORKDIR /src/engine

COPY --chmod=0644 config/outbound-metadata.json /src/config/outbound-metadata.json
COPY --chmod=0644 config/credential-parameters.json /src/config/credential-parameters.json
COPY --chmod=0644 resources/public_suffix_list.dat /src/resources/public_suffix_list.dat
COPY --chmod=0644 addons/dns/config/cloudflare-proxy-ranges.json /src/addons/dns/config/cloudflare-proxy-ranges.json
COPY --chmod=0644 addons/channels/resources/mail/lockup.png /src/addons/channels/resources/mail/lockup.png
COPY --chmod=0644 docker/lighthouse/audit-budget.json /src/docker/lighthouse/audit-budget.json
COPY --chmod=0644 docker/lighthouse/proxy/policy-cases.json /src/docker/lighthouse/proxy/policy-cases.json
COPY --chmod=0644 engine/Cargo.toml engine/Cargo.lock ./
COPY engine/crates ./crates

RUN chmod -R u=rwX,go=rX /src/engine \
    && cargo auditable build --release --locked --bin heptapod-engine

FROM alpine:3.25@sha256:69447917796609cfd4bc55d0e4989e311549510ca3c5ee4eb768e25dce5f78bc

# hadolint ignore=DL3018
RUN apk upgrade --no-cache \
    && apk add --no-cache ca-certificates \
    && addgroup -g 1000 -S heptapod \
    && adduser -u 1000 -S heptapod -G heptapod

ARG HEPTAPOD_VERSION=unknown
ARG OCI_SOURCE=unknown
ARG OCI_REVISION=unknown
ARG OCI_CREATED
LABEL com.heptapod.component=engine \
    org.opencontainers.image.title="Heptapod Rust Engine" \
    org.opencontainers.image.description="Rust monitoring execution engine for Heptapod" \
    org.opencontainers.image.source=$OCI_SOURCE \
    org.opencontainers.image.revision=$OCI_REVISION \
    org.opencontainers.image.version=$HEPTAPOD_VERSION \
    org.opencontainers.image.licenses="AGPL-3.0-or-later" \
    org.opencontainers.image.created=$OCI_CREATED

COPY --from=builder --chmod=0755 /src/engine/target/release/heptapod-engine /usr/local/bin/heptapod-engine

USER 1000:1000
ENTRYPOINT ["/usr/local/bin/heptapod-engine"]
CMD ["run"]
