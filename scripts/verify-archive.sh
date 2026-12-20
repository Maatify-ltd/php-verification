#!/usr/bin/env bash
# Builds the archive tree the way `git archive` would ship it, checks its content, then installs it with development
# dependencies and runs the Unit suite inside it. A test that reads a file the archive leaves out fails here.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir "$work/artifact"
"$root/scripts/build-artifact-tree.sh" "$root" "$work/artifact"
php "$root/scripts/check-archive-content.php" "$work/artifact"

cd "$work/artifact"
composer install --no-interaction --no-progress --quiet
vendor/bin/phpunit --testsuite Unit
