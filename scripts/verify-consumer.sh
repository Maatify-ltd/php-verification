#!/usr/bin/env bash
# Consumer Verification Harness for maatify/php-verification.
#
# Builds a clean, independent consumer project OUTSIDE the repository, installs
# the package artifact root through Composer (path repository, copied,
# production dependencies only, authoritative classmap, independent
# dependency-policy config), verifies actual platform requirements and audits
# the no-dev graph, and runs a realistic workflow through the public API
# against the real database. It never requires src/ directly and never uses the
# package's autoload-dev or test bootstrap.
#
# Expects the VERIFICATION_INTEGRATION_DB_* variables from scripts/with-integration-db.sh.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# A caller may supply a lock resolved from this exact consumer manifest.
resolve_lock=""
if [ "${1:-}" = "--resolve-lock" ] && [ "$#" -eq 2 ] && [[ $2 == /* ]]; then
    resolve_lock="$2"
elif [ "$#" -ne 0 ]; then
    echo "Usage: $0 [--resolve-lock /absolute/output.lock]" >&2
    exit 64
fi

"$root/scripts/verify-composer-capability.sh"

consumer_run() {
    local work="$1"

    # Artifact copy: package content only (no vendor, lock, caches).
    mkdir "$work/artifact" "$work/consumer"
    (cd "$root" && tar --exclude=./vendor --exclude=./composer.lock --exclude=./.phpunit.cache --exclude=./.php-cs-fixer.cache -cf - .) \
        | (cd "$work/artifact" && tar -xf -)

    cat > "$work/consumer/composer.json" <<JSON
{
    "name": "example/verification-consumer",
    "type": "project",
    "repositories": [
        { "type": "path", "url": "../artifact", "options": { "symlink": false } }
    ],
    "require": { "maatify/php-verification": "*@dev" },
    "minimum-stability": "stable",
    "prefer-stable": true,
    "config": {
        "classmap-authoritative": true,
        "allow-plugins": false,
        "policy": {
            "advisories": {
                "block": true,
                "audit": "fail"
            },
            "malware": {
                "block": true,
                "block-scope": "all",
                "audit": "fail"
            },
            "abandoned": {
                "block": false,
                "audit": "fail"
            }
        }
    }
}
JSON
    cp "$root/tests/Consumer/consumer.php" "$work/consumer/consumer.php"

    cd "$work/consumer"
    if [ -n "$resolve_lock" ]; then
        composer update --no-dev --no-install --no-scripts --no-interaction --no-progress
        cp composer.lock "$resolve_lock"
        return
    fi
    if [ -n "${VERIFICATION_CONSUMER_LOCK:-}" ]; then
        cp "$VERIFICATION_CONSUMER_LOCK" composer.lock
        composer validate --check-lock --no-check-publish
    fi
    composer install --no-dev --no-interaction --no-progress --prefer-dist
    composer check-platform-reqs --no-dev
    composer audit --no-dev --no-interaction --abandoned=fail
    php consumer.php
}

run_once() {
    local work
    work="$(mktemp -d "${TMPDIR:-/tmp}/maatify-php-verification-consumer.XXXXXX")"
    # Each run starts from its own clean, independent consumer project.
    (
        trap 'rm -rf "$work"' EXIT
        consumer_run "$work"
    )
}

# Repeatability (TESTING_STANDARD section 3.4): two runs, each from its own clean state.
run_once
if [ -n "$resolve_lock" ]; then
    exit 0
fi
run_once
echo "Consumer harness repeated from two independent clean states."
