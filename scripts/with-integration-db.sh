#!/usr/bin/env bash
# Canonical Integration orchestration for maatify/php-verification.
#
#   scripts/with-integration-db.sh <command> [args...]
#
# validate prerequisites -> start the database -> wait for health ->
# run <command> with the Integration environment -> tear everything down
# (containers and volumes) on success AND failure.
#
# A caller that owns and serializes a disposable project can set
# VERIFICATION_INTEGRATION_COMPOSE_PROJECT to reuse its name across steps.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [ "$#" -eq 0 ]; then
    echo "usage: $0 <command> [args...]" >&2
    exit 64
fi

for tool in docker openssl; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "Missing prerequisite: $tool" >&2
        exit 69
    fi
done
# Managed callers can bound the Docker client in the EXIT trap, including
# diagnostics after a failed test. The timeout tool is required only when set.
teardown_timeout=${VERIFICATION_INTEGRATION_TEARDOWN_TIMEOUT:-}
if [ -n "$teardown_timeout" ]; then
    if [[ ! $teardown_timeout =~ ^[1-9][0-9]*$ ]]; then
        echo "Invalid VERIFICATION_INTEGRATION_TEARDOWN_TIMEOUT (expected positive seconds)" >&2
        exit 64
    fi
    if ! command -v timeout >/dev/null 2>&1; then
        echo "Missing prerequisite for bounded integration teardown: timeout" >&2
        exit 69
    fi
fi
if ! docker compose version >/dev/null 2>&1; then
    echo "Missing prerequisite: the Docker Compose plugin (docker compose)" >&2
    exit 69
fi
if ! docker info >/dev/null 2>&1; then
    echo "Missing prerequisite: a reachable Docker daemon" >&2
    exit 69
fi

project="${VERIFICATION_INTEGRATION_COMPOSE_PROJECT:-maatify-php-verification-it-$$-$(date +%s)}"
if [ -n "${VERIFICATION_INTEGRATION_COMPOSE_PROJECT:-}" ]; then
    if [[ ! "$project" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
        echo "Invalid VERIFICATION_INTEGRATION_COMPOSE_PROJECT" >&2
        exit 64
    fi
    if ! containers=$(docker ps --all --quiet --filter "label=com.docker.compose.project=$project") || [ -n "$containers" ]; then
        echo "Cannot start disposable Compose project '$project': Docker did not confirm it is empty" >&2
        exit 70
    fi
fi
compose=(docker compose --project-name "$project" --file "$root/compose.integration.yaml")
# A package CI container can host the disposable database in its own network namespace.
# The caller can supply a running container marked with the disposable project's
# org.maatify.ci.integration-project label. The port stays inside that namespace.
compose_override=""
if [ -n "${VERIFICATION_INTEGRATION_NETWORK_CONTAINER:-}" ]; then
    if [ -z "${VERIFICATION_INTEGRATION_COMPOSE_PROJECT:-}" ]; then
        echo 'A private integration network requires a project name.' >&2
        exit 64
    fi
    target=$VERIFICATION_INTEGRATION_NETWORK_CONTAINER
    if [[ ! $target =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]] ||
       ! identity=$(docker container inspect --format '{{.Id}} {{.State.Running}} {{.HostConfig.NetworkMode}} {{index .Config.Labels "org.maatify.ci.integration-project"}}' "$target"); then
        echo 'Cannot inspect the package integration network container.' >&2
        exit 70
    fi
    read -r container_id running network_mode owner <<< "$identity"
    if [[ ! $container_id =~ ^[a-f0-9]{64}$ || $running != true || $owner != "$project" ||
          $network_mode == host || $network_mode == none || $network_mode == container:* ]]; then
        echo 'Cannot prove ownership of the package integration network.' >&2
        exit 70
    fi
    compose_override=$(mktemp)
    printf 'services:\n  database:\n    network_mode: "container:%s"\n    ports: !reset []\n  redis:\n    network_mode: "container:%s"\n    ports: !reset []\n' "$container_id" "$container_id" > "$compose_override"
    compose+=(--file "$compose_override")
fi

# Temporary, non-production, run-scoped credential and disposable-run token.
VERIFICATION_INTEGRATION_DB_PASSWORD="$(openssl rand -hex 16)"
VERIFICATION_INTEGRATION_RUN_TOKEN="$(openssl rand -hex 8)"
export VERIFICATION_INTEGRATION_DB_PASSWORD VERIFICATION_INTEGRATION_RUN_TOKEN
export VERIFICATION_INTEGRATION_DB_USER="verification_it"

teardown_compose() {
    local seconds=$1
    shift
    if [ -n "$teardown_timeout" ]; then
        timeout --kill-after=3s "${seconds}s" "${compose[@]}" "$@"
    else
        "${compose[@]}" "$@"
    fi
}

# Fail the gate if removal cannot be confirmed. The managed caller still
# verifies ownership and Docker state before it releases the reservation.
teardown() {
    local status=$? cleanup_status=0
    trap - EXIT
    if [ "$status" -ne 0 ]; then
        teardown_compose 15 logs --no-color database >&2 || echo "warning: could not capture database logs" >&2
    fi
    teardown_compose "$teardown_timeout" down --volumes --remove-orphans >/dev/null || cleanup_status=$?
    if [ "$cleanup_status" -ne 0 ]; then
        echo "Teardown failed: disposable Compose project '$project' may still hold resources (exit $cleanup_status)" >&2
        if [ "$status" -eq 0 ]; then
            status=70
        fi
    fi
    [ -z "$compose_override" ] || rm -f -- "$compose_override"
    exit "$status"
}
trap teardown EXIT

"${compose[@]}" up --detach --wait >/dev/null

# Prove-by-marker: a database named with this run's token exists only in this
# disposable instance. The tests refuse to touch any database without it.
"${compose[@]}" exec -T -e MYSQL_PWD="$VERIFICATION_INTEGRATION_DB_PASSWORD" database \
    mariadb --user=root \
    --execute "CREATE DATABASE \`maatify_it_${VERIFICATION_INTEGRATION_RUN_TOKEN}\`; GRANT SELECT ON \`maatify_it_${VERIFICATION_INTEGRATION_RUN_TOKEN}\`.* TO 'verification_it'@'%'; FLUSH PRIVILEGES;" >/dev/null

if [ -n "$compose_override" ]; then
    endpoint=127.0.0.1:3306
else
    endpoint="$("${compose[@]}" port database 3306)"
fi
host="${endpoint%:*}"
port="${endpoint##*:}"
export VERIFICATION_INTEGRATION_DB_DSN="mysql:host=${host};port=${port};dbname=verification_integration;charset=utf8mb4"

# The disposable Redis shares the run: same project, same teardown, same loopback or private namespace.
if [ -n "$compose_override" ]; then
    redis_endpoint=127.0.0.1:6379
else
    redis_endpoint="$("${compose[@]}" port redis 6379)"
fi
export VERIFICATION_INTEGRATION_REDIS_HOST="${redis_endpoint%:*}"
export VERIFICATION_INTEGRATION_REDIS_PORT="${redis_endpoint##*:}"

cd "$root"
"$@"
