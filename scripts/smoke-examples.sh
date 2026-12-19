#!/usr/bin/env bash
# Runs every example in examples/ against the disposable integration database (see with-integration-db.sh).
#   scripts/with-integration-db.sh scripts/smoke-examples.sh
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${VERIFICATION_INTEGRATION_DB_DSN:?run through scripts/with-integration-db.sh}"

export VERIFICATION_EXAMPLE_DSN="$VERIFICATION_INTEGRATION_DB_DSN"
export VERIFICATION_EXAMPLE_DB_USER="${VERIFICATION_INTEGRATION_DB_USER:?}"
export VERIFICATION_EXAMPLE_DB_PASSWORD="${VERIFICATION_INTEGRATION_DB_PASSWORD:-}"
export VERIFICATION_EXAMPLE_REDIS_HOST="${VERIFICATION_INTEGRATION_REDIS_HOST:-}"
export VERIFICATION_EXAMPLE_REDIS_PORT="${VERIFICATION_INTEGRATION_REDIS_PORT:-}"

for example in "$root"/examples/[0-9]*.php; do
    echo "== $(basename "$example")"
    php "$example"
done
echo "All examples ran."
