#!/usr/bin/env bash
# Builds the archive tree the way `git archive` would ship it, checks its content, then installs it with development
# dependencies, runs the static gate (every command it calls is shipped) and the Unit suite inside it. A test or a
# command that reads a file the archive leaves out fails here.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir "$work/artifact"
"$root/scripts/build-artifact-tree.sh" "$root" "$work/artifact"
php "$root/scripts/check-archive-content.php" "$work/artifact"

cd "$work/artifact"
composer install --no-interaction --no-progress --quiet
composer check:static
vendor/bin/phpunit --testsuite Unit
