#!/usr/bin/env bash
# Deterministic, checksum-verified Composer installer for CI and local tooling.
# Pins an exact Composer release supporting the 2.10+ dependency-policy model
# (CI_WORKFLOW_STANDARD 5.1) and verifies SHA-256 before making it executable.
set -euo pipefail

COMPOSER_VERSION="2.11.4"
COMPOSER_SHA256="564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de"
COMPOSER_URL="https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar"
TARGET="${1:-/usr/local/bin/composer}"

tmp_dir="$(mktemp -d "${TMPDIR:-/tmp}/maatify-composer-install.XXXXXX")"
trap 'rm -rf "$tmp_dir"' EXIT

phar="${tmp_dir}/composer.phar"
curl -fsSL "$COMPOSER_URL" -o "$phar"

if command -v sha256sum >/dev/null 2>&1; then
    actual_sha256="$(sha256sum "$phar" | awk '{print $1}')"
elif command -v shasum >/dev/null 2>&1; then
    actual_sha256="$(shasum -a 256 "$phar" | awk '{print $1}')"
else
    echo "Neither sha256sum nor shasum is available to verify Composer SHA-256." >&2
    exit 1
fi

if [ "$actual_sha256" != "$COMPOSER_SHA256" ]; then
    echo "Composer ${COMPOSER_VERSION} SHA-256 mismatch:" >&2
    echo "  expected: ${COMPOSER_SHA256}" >&2
    echo "  actual:   ${actual_sha256}" >&2
    exit 1
fi

chmod 0755 "$phar"
mkdir -p "$(dirname "$TARGET")"
if [ -w "$(dirname "$TARGET")" ]; then
    mv "$phar" "$TARGET"
elif command -v sudo >/dev/null 2>&1; then
    sudo mv "$phar" "$TARGET"
else
    echo "Cannot write Composer binary to ${TARGET}." >&2
    exit 1
fi

echo "Installed Composer ${COMPOSER_VERSION} to ${TARGET} (SHA-256 ${actual_sha256})"
"$TARGET" --version
