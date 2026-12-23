FROM node:26-bookworm-slim@sha256:7aca44a7e957ff8170d0ea1fcfdc4c5828cd31927abd829007d4e5b668ad207e AS node
FROM composer:2@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS composer

# The Rust check engine ships in this image (HEPTAPOD_ROLE=engine), so it always runs the revision of the PHP code it
# mirrors. Only engine inputs enter this stage, so PHP-only changes reuse its cache.
FROM rust:alpine@sha256:18f976945a72e7862f00f6aa3b3c96e4abb0db4316dbb098498b0eb1b936c915 AS engine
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

# The server agent ships in this image too: the host-agent service runs it against Heptapod's own host (System → Server).
# Built from agent/ like the release binaries (agent/build.sh): static on musl, for this image's architecture. No release
# input enters this stage (the agent reads the image's HEPTAPOD_VERSION at runtime), so it stays cached across releases.
FROM rust:alpine@sha256:18f976945a72e7862f00f6aa3b3c96e4abb0db4316dbb098498b0eb1b936c915 AS agent
# hadolint ignore=DL3018
RUN apk add --no-cache musl-dev cargo-auditable
WORKDIR /src/agent
COPY --chmod=0644 agent/Cargo.toml agent/Cargo.lock ./
COPY agent/src ./src
COPY agent/packaging ./packaging
RUN chmod -R u=rwX,go=rX /src/agent \
    && cargo auditable build --release --locked

# The agent alone, for the dev stack's host-agent service (compose.yaml); production runs it from the app image.
FROM scratch AS host-agent
COPY --from=agent /src/agent/target/release/heptapod-agent /heptapod-agent
ENTRYPOINT ["/heptapod-agent"]

FROM dunglas/frankenphp:1.14.2-php8.5.14@sha256:5dfb1f8d72fb9bc7eda424708b2cd75ea5fe8bece3db4da855c1250afd16c08c AS php

COPY --chmod=0644 docker/php-extensions.txt /usr/local/etc/php/extensions.txt

# Distro security updates must not be blocked by stale exact apt pins.
# A daily cache key makes cached builds pick up new Debian security updates (as in the Lighthouse image).
ARG APT_SNAPSHOT_DATE
# hadolint ignore=DL3008
RUN if [ -z "$APT_SNAPSHOT_DATE" ]; then echo 'APT_SNAPSHOT_DATE is required; set it to the current UTC date (YYYY-MM-DD)' >&2; exit 1; fi \
    && apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends curl dnsutils postgresql-client procps supervisor tini unzip \
    && rm -rf /var/lib/apt/lists/* \
    && awk 'NF && $1 !~ /^#/ && $1 != "pcov" { print ($2 ~ /^[0-9]/ ? $1 "-" $2 : $1) }' /usr/local/etc/php/extensions.txt > /tmp/php-extensions \
    && xargs install-php-extensions < /tmp/php-extensions \
    && rm /tmp/php-extensions
# pcov is the dev/CI coverage extension, never installed in the production stages.
WORKDIR /app

FROM php AS dependencies
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY . .
# A strict checkout umask must not make source files private inside the image.
RUN chmod -R u=rwX,go=rX /app \
    && chmod 0755 artisan docker/prod/*.sh \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Wayfinder's Vite plugin invokes PHP, so the asset builder needs the same PHP extensions.
FROM dependencies AS assets
COPY --from=node /usr/local/ /usr/local/
RUN npm ci --ignore-scripts && npm run build

FROM php AS runtime
COPY --from=engine --chmod=0755 /src/engine/target/release/heptapod-engine /usr/local/bin/heptapod-engine
COPY --from=agent --chmod=0755 /src/agent/target/release/heptapod-agent /usr/local/bin/heptapod-agent
COPY --from=dependencies --chown=www-data:www-data /app /app
COPY --from=assets --chown=www-data:www-data /app/public/build /app/public/build
COPY --chmod=0644 docker/prod/Caddyfile /etc/caddy/Caddyfile
COPY --chmod=0644 docker/prod/php.ini /usr/local/etc/php/conf.d/prod.ini
# High ports need no bind capability; inherited file caps conflict with cap_drop: ALL.
RUN mkdir -p /backups /data/caddy /config/caddy /etc/heptapod-agent storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data /backups /data /config /etc/heptapod-agent /app/storage /app/bootstrap/cache \
    && ln -s /app/storage/app/public /app/public/storage \
    && setcap -r /usr/local/bin/frankenphp
ARG HEPTAPOD_VERSION=unknown
ARG OCI_SOURCE=unknown
ARG OCI_REVISION=unknown
ARG OCI_CREATED
LABEL com.heptapod.component=app \
    org.opencontainers.image.title="Heptapod" \
    org.opencontainers.image.vendor="Heptapod contributors" \
    org.opencontainers.image.url=$OCI_SOURCE \
    org.opencontainers.image.description="Self-hosted monitoring application" \
    org.opencontainers.image.source=$OCI_SOURCE \
    org.opencontainers.image.revision=$OCI_REVISION \
    org.opencontainers.image.version=$HEPTAPOD_VERSION \
    org.opencontainers.image.licenses="AGPL-3.0-or-later" \
    org.opencontainers.image.created=$OCI_CREATED
ENV HEPTAPOD_VERSION=$HEPTAPOD_VERSION
# Image ENV also reaches administrative commands started by docker compose exec.
ENV APP_ENV=production APP_DEBUG=false SERVER_NAME=http://localhost:8080 XDG_DATA_HOME=/data XDG_CONFIG_HOME=/config \
    LARAVEL_STORAGE_PATH=/tmp/heptapod/storage \
    APP_PACKAGES_CACHE=/tmp/heptapod/packages.php \
    APP_SERVICES_CACHE=/tmp/heptapod/services.php \
    APP_CONFIG_CACHE=/tmp/heptapod/config.php \
    APP_ROUTES_CACHE=/tmp/heptapod/routes.php \
    APP_EVENTS_CACHE=/tmp/heptapod/events.php \
    APP_MAINTENANCE_DRIVER=cache APP_MAINTENANCE_STORE=redis
USER 33:33
ENTRYPOINT ["/usr/bin/tini", "-s", "--", "sh", "/app/docker/prod/entrypoint.sh"]
EXPOSE 8080 8443
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD ["sh", "/app/docker/prod/healthcheck.sh"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
