#!/usr/bin/env bash
# Builds the public demo from this checkout: seeds the fictional agency on the local dev stack, records every page in every
# language into demo/dist and checks the result. Resets the stack's database, like scripts/dev-up.sh.
# Usage: demo/build.sh        then: npm --prefix demo run dev | deploy
set -euo pipefail
cd "$(dirname "$0")/.."

[ -d demo/node_modules ] || npm ci --prefix demo
npm --prefix demo exec playwright install chromium

scripts/dev-up.sh agency
# The agent reports the machine this runs on. PublicDemoSeeder replaces what it already sent.
docker compose stop host-agent
# System shows the background processes, so they run. Every check is seeded as due tomorrow: nothing is requested.
docker compose up -d worker
APT_SNAPSHOT_DATE=$(date -u +%F) docker compose --profile browser up -d --build --wait lighthouse
artisan() { docker compose exec -T app php artisan "$@" --no-interaction; }
artisan db:seed --class=PublicDemoSeeder
artisan schedule:test --name=servers:roll-up-days
artisan heptapod:maintain-check-data
# The dev scheduler has no backup volume, which System would report as a problem of the demo instance.
# Restarted first: seeding can hold up its heartbeat, and a stale one would be recorded as a system problem.
docker compose restart scheduler
until docker compose exec -T app php artisan heptapod:system-health | jq -e '.scheduler.status == "ok"' >/dev/null; do sleep 5; done
docker compose exec -T scheduler mkdir -p /backups
docker compose exec -T scheduler php artisan heptapod:evaluate-system-issues --no-interaction

origin="http://localhost:$(sed -n 's/^APP_PORT=//p' .env)"
for locale in en de; do node demo/record.mjs "$origin" "$locale"; done
node demo/check.mjs
