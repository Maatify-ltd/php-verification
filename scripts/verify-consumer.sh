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

    # Artifact copy: what `git archive` would ship for the current working tree (tracked and new files, uncommitted
    # edits included; export-ignore and .gitignore honoured), so the consumer installs the real artifact content.
    mkdir "$work/artifact" "$work/consumer"
    "$root/scripts/build-artifact-tree.sh" "$root" "$work/artifact"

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
    cp "$root/tests/Consumer/verify-child.php" "$work/consumer/verify-child.php"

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
    php_without_redis consumer.php

    # A shipped example, run from where Composer installed it: it must find this project's autoloader.
    export VERIFICATION_EXAMPLE_DSN="${VERIFICATION_INTEGRATION_DB_DSN:?}"
    export VERIFICATION_EXAMPLE_DB_USER="${VERIFICATION_INTEGRATION_DB_USER:?}"
    export VERIFICATION_EXAMPLE_DB_PASSWORD="${VERIFICATION_INTEGRATION_DB_PASSWORD:-}"
    php_without_redis vendor/maatify/php-verification/examples/01-issue-and-verify.php
}

# The consumer must work with NEITHER ext-redis NOR Predis (the layer is optional). Predis is a dev dependency and the
# install above is --no-dev, so it is absent. ext-redis may be loaded in the PHP running this gate (CI loads it for
# the real-client tests), so the harness runs PHP from a scan directory that leaves it out, and consumer.php asserts
# that the extension really is unloaded and that no Redis client class exists, failing closed otherwise.
php_without_redis() {
    local scan filtered file status=0 grep_status
    # PHP 8.5 and later print the paths of `php --ini` in double quotes; older versions print them bare.
    scan="$(php --ini | sed -n 's/^Scan for additional .ini files in: *//p' | tr -d '"')"
    filtered="$(mktemp -d "${TMPDIR:-/tmp}/maatify-php-verification-ini.XXXXXX")"
    if [ -n "$scan" ] && [ "$scan" != "(none)" ] && [ -d "$scan" ]; then
        for file in "$scan"/*.ini; do
            [ -e "$file" ] || continue
            # Content, not file name: only the line that loads redis is dropped, so a file that loads other
            # extensions too (PDO, ...) keeps them.
            # grep -v exits 1 when it kept no line (a file that only loaded redis): that is fine; 2 or more is a failure.
            grep_status=0
            grep -viE '^[[:space:]]*(zend_)?extension[[:space:]]*=[[:space:]]*"?([^"[:space:];]*/)?redis(\.so|\.dll)?"?[[:space:]]*(;.*)?$' "$file" > "$filtered/$(basename "$file")" || grep_status=$?
            if [ "$grep_status" -gt 1 ]; then
                echo "Could not filter $file (grep exit status $grep_status)." >&2
                rm -rf "$filtered"
                return 1
            fi
        done
    fi
    if [ "${VERIFICATION_CONSUMER_DEBUG_INI:-}" = 1 ] || ! PHP_INI_SCAN_DIR="$filtered" php -r 'exit(extension_loaded("pdo") ? 0 : 1);'; then
        echo "ini scan dir: ${scan:-none}; filtered copy holds: $(ls "$filtered" | tr '\n' ' ')" >&2
    fi
    PHP_INI_SCAN_DIR="$filtered" VERIFICATION_CONSUMER_NO_REDIS_CLIENTS=1 php "$@" || status=$?
    rm -rf "$filtered"
    return "$status"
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
