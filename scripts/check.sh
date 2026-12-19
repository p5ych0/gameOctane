#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
CUID=$(id -u)
CGID=$(id -g)
INTEGRATION_RUN="$(date -u +%s)-$$-$RANDOM"
COMPOSE_PROJECT_NAME="gameoctane-${INTEGRATION_RUN}"
APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
ADA_TOKEN=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
BOHDAN_TOKEN=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
SPECTATOR_TOKEN=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
REPLACEMENT_TOKEN=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
export CUID CGID INTEGRATION_RUN COMPOSE_PROJECT_NAME APP_KEY ADA_TOKEN BOHDAN_TOKEN SPECTATOR_TOKEN REPLACEMENT_TOKEN
if [[ ${1:-} == load ]]; then
    export COMPOSE_FILE=docker-compose.yml:scripts/worker-stats.yml
fi
mkdir -p reports
report=$(mktemp -d "$PWD/reports/run-XXXXXXXX")
cleanup() {
    docker compose logs --no-color app peer worker > "$report/server.log" 2>&1 || true
    if [[ ! -s "$report/background.json" && ! -s "$report/worker-load.jsonl" ]]; then
        docker compose cp app:/workspace/Work/gameOctane/reports/. "$report/" >/dev/null 2>&1 || true
    fi
    docker compose down --volumes --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT
if [[ ${1:-} == load ]]; then
    docker compose up -d --wait app
    docker compose stop app
    docker compose run --rm --no-deps -T tests php scripts/worker-load.php current > "$report/worker-load.jsonl"
    docker compose run --rm --no-deps -T tests php scripts/worker-stream.php > "$report/worker-stream.jsonl"
    printf 'Worker measurements saved in %s\n' "$report"
    exit 0
fi
if ! docker compose up -d --wait app peer; then
    docker compose logs --no-color prepare app peer
    exit 1
fi
docker compose run --rm --no-deps -T tests
docker compose run --rm --no-deps -T tests php scripts/restart.php prepare
docker compose run --rm --no-deps -T tests php scripts/background.php prepare
docker compose restart app peer
docker compose run --rm --no-deps -T tests php scripts/restart.php verify
DEMO_PROVIDER_MODE=timeout_after_success docker compose up -d --no-deps worker
docker compose run --rm --no-deps -T tests php scripts/background.php first-pass
docker compose restart worker
docker compose run --rm --no-deps -T tests php scripts/background.php recovery
docker compose run --rm --no-deps -T tests php scripts/coverage.php
docker compose cp app:/workspace/Work/gameOctane/reports/. "$report/"
printf 'Octane HTTP reports: %s\n' "$report"
