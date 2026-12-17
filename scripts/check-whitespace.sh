#!/usr/bin/env bash
# Whitespace integrity of package files: no trailing whitespace. Scoped to the
# package root, so it behaves the same inside a Host repository, in the
# extracted repository and in a plain snapshot copy (no Git metadata).
#
# grep and git grep exit 0 when they found matches (a violation), 1 when they found
# none (clean) and 2 or more when they could not do their job. A tool failure must
# never be read as "clean": every status other than 0 and 1 fails the check.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

if git rev-parse --is-inside-work-tree >/dev/null 2>&1 && [ -n "$(git ls-files -- . | head -1)" ]; then
    git grep -nIE '[[:blank:]]+$' -- . ':!LICENSE'
    status=$?
else
    grep -rnIE '[[:blank:]]+$' . --exclude-dir=vendor --exclude-dir=.phpunit.cache --exclude=composer.lock --exclude=LICENSE --exclude=.php-cs-fixer.cache
    status=$?
fi

case "$status" in
    0)
        echo "Trailing whitespace found in the files listed above." >&2
        exit 1
        ;;
    1)
        exit 0
        ;;
    *)
        echo "Whitespace check could not run (search tool exit status ${status}); this is a failure, not a pass." >&2
        exit 1
        ;;
esac
