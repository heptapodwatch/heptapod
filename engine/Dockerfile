FROM docker.io/library/rust:1-slim AS builder

WORKDIR /src/engine

COPY config/outbound-metadata.json /src/config/outbound-metadata.json
COPY config/credential-parameters.json /src/config/credential-parameters.json
COPY resources/public_suffix_list.dat /src/resources/public_suffix_list.dat
COPY addons/dns/config/cloudflare-proxy-ranges.json /src/addons/dns/config/cloudflare-proxy-ranges.json
COPY docker/lighthouse/audit-budget.json /src/docker/lighthouse/audit-budget.json
COPY docker/lighthouse/proxy/policy-cases.json /src/docker/lighthouse/proxy/policy-cases.json
COPY engine/Cargo.toml engine/Cargo.lock ./
COPY engine/crates ./crates

RUN cargo build --release --locked --bin heptapod-engine

FROM docker.io/library/debian:trixie-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /src/engine/target/release/heptapod-engine /usr/local/bin/heptapod-engine

ENTRYPOINT ["/usr/local/bin/heptapod-engine"]
CMD ["run"]
