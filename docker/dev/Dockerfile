FROM node:26-bookworm-slim@sha256:7aca44a7e957ff8170d0ea1fcfdc4c5828cd31927abd829007d4e5b668ad207e AS node
FROM composer:2@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS composer
FROM dunglas/frankenphp:1.14.2-php8.5.14@sha256:b4d48156eddb8f24b56b27f19d046745d2b27c7a576f2d762c31d02937361e93

COPY docker/php-extensions.txt /usr/local/etc/php/extensions.txt

# Dev packages track distro security updates; exact apt pins go stale in Debian archives.
# hadolint ignore=DL3008
RUN apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends aspell aspell-en curl dnsutils git postgresql-client supervisor unzip \
    && rm -rf /var/lib/apt/lists/* \
    && awk 'NF && $1 !~ /^#/ { print ($2 ~ /^[0-9]/ ? $1 "-" $2 : $1) }' /usr/local/etc/php/extensions.txt > /tmp/php-extensions \
    && xargs install-php-extensions < /tmp/php-extensions \
    && rm /tmp/php-extensions

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/ /usr/local/

# Pest uses Playwright's protocol, not the separate browser service's CDP endpoint.
ENV PLAYWRIGHT_BROWSERS_PATH=/opt/playwright
WORKDIR /tmp/browser-tools
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts \
    && npx playwright install --with-deps --only-shell chromium \
    && npm cache clean --force \
    && rm -rf /tmp/browser-tools /var/lib/apt/lists/*

WORKDIR /workspace
COPY docker/dev/Caddyfile /etc/caddy/Caddyfile
COPY docker/dev/php.ini /usr/local/etc/php/conf.d/dev.ini
COPY docker/dev/entrypoint.sh /usr/local/bin/dev-entrypoint
RUN chmod +x /usr/local/bin/dev-entrypoint

ENV COMPOSER_ALLOW_SUPERUSER=1
ENTRYPOINT ["dev-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]

# Read by scripts/dev-up.sh to refuse an image built from older inputs. Last, so a new hash rebuilds only this layer.
ARG DEV_IMAGE_INPUT_HASH=
LABEL heptapod.dev-input-hash="$DEV_IMAGE_INPUT_HASH"
