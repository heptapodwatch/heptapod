#!/bin/sh
# The optional host agent (System → Server) never rides along with the core stack: with the real Compose, a plain
# `up -d --wait` leaves it out of the shipped compose.prod.yaml, and works while the agent's recursive bind is rejected;
# start_host_agent then reports that rejection, or a hung step, as one warning line and returns 0.
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
fresh=$(mktemp -d)
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-host-agent-start-test}"
unset COMPOSE_FILE COMPOSE_PROFILES
cd "$fresh"
cleanup() {
    status=$?
    docker compose --profile host-agent down -v --remove-orphans >/dev/null 2>&1 || true
    cd /
    rm -rf "$fresh"
    exit "$status"
}
trap cleanup EXIT HUP INT TERM

# The shipped file: the agent and its token run are only in the host-agent profile.
cp "$root/compose.prod.yaml" prod.yaml
: > .env.prod
core=$(SERVER_NAME=monitor.example.com DB_PASSWORD=x docker compose -f prod.yaml config --services)
if printf '%s\n' "$core" | grep -q '^host-agent'; then echo 'A plain compose.prod.yaml up includes the host agent' >&2; exit 1; fi
[ "$(SERVER_NAME=monitor.example.com DB_PASSWORD=x docker compose -f prod.yaml --profile host-agent config --services | grep -c '^host-agent')" = 2 ]
echo 'PASS: compose.prod.yaml keeps host-agent and host-agent-token in the host-agent profile only'

# The same shape on a stand-in stack whose agent bind is rejected, as Docker rejects the host's / when it is not a shared
# mount: its source does not exist and cannot be created (procfs refuses new entries, also to root), on Docker and Podman.
cat > compose.yaml <<'YAML'
services:
    app:
        image: alpine:3
        command: ['sleep', '300']
        healthcheck:
            test: ['CMD', 'true']
            interval: 1s
            start_period: 1s
    host-agent:
        profiles: [host-agent]
        image: alpine:3
        command: ['sleep', '300']
        volumes:
            - type: bind
              source: /proc/heptapod-missing-host-root
              target: /host
              read_only: true
              bind:
                  propagation: rslave
                  create_host_path: false
    host-agent-token:
        profiles: [host-agent]
        image: alpine:3
        command: ['sh', '-c', 'sleep "${TOKEN_SECONDS:-0}"']
YAML
docker compose up -d --wait --wait-timeout 60
[ "$(docker compose ps -a --format '{{.Service}}')" = app ]
echo 'PASS: a plain up --wait starts and waits for the core services only, with the agent bind rejected'

# shellcheck source=scripts/lifecycle-lock.sh
. "$root/scripts/lifecycle-lock.sh"
start_host_agent docker compose 2> start.log || { echo 'start_host_agent failed the caller' >&2; exit 1; }
cat start.log
if [ "$(wc -l < start.log)" != 1 ]; then
    echo "Expected one warning line for the rejected agent bind; got $(wc -l < start.log) lines and these containers:" >&2
    docker compose --profile host-agent ps -a >&2
    exit 1
fi
grep -q '^WARNING: the host agent (System → Server) did not start; Heptapod runs without it and shows "No report" there: .' start.log
[ "$(docker compose ps --format '{{.Service}}' --status running)" = app ]
echo 'PASS: a rejected agent start is one warning line, the caller goes on and the core keeps running'

host_agent_timeout_seconds=3
started=$(date +%s)
TOKEN_SECONDS=120 start_host_agent docker compose 2> timeout.log || { echo 'start_host_agent failed the caller' >&2; exit 1; }
elapsed=$(($(date +%s) - started))
cat timeout.log
[ "$(cat timeout.log)" = 'WARNING: the host agent (System → Server) did not start; Heptapod runs without it and shows "No report" there: no result within 3 s' ]
[ "$elapsed" -lt 20 ]
echo "PASS: a hung token run ends after the step's time limit (${elapsed} s) with one warning line"
