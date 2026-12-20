#!/usr/bin/env bash
# Whitespace integrity of package files: no trailing whitespace and no carriage returns (LF line endings). Scoped to the
# package root, so it behaves the same inside a Host repository, in the
# extracted repository and in a plain snapshot copy (no Git metadata).
#
# grep and git grep exit 0 when they found matches (a violation), 1 when they found
# none (clean) and 2 or more when they could not do their job. A tool failure must
# never be read as "clean": every status other than 0 and 1 fails the check.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

# scan <label> <ERE pattern>: prints offending lines; returns 0 when clean, 1 on a violation or a tool failure.
scan() {
    local label="$1" pattern="$2" status
    if git rev-parse --is-inside-work-tree >/dev/null 2>&1 && [ -n "$(git ls-files -- . | head -1)" ]; then
        git grep -nIE -e "$pattern" -- . ':!LICENSE'
        status=$?
    else
        grep -rnIE -e "$pattern" . --exclude-dir=vendor --exclude-dir=.phpunit.cache --exclude=composer.lock --exclude=LICENSE --exclude=.php-cs-fixer.cache
        status=$?
    fi

    case "$status" in
        0)
            echo "${label} found in the files listed above." >&2
            return 1
            ;;
        1)
            return 0
            ;;
        *)
            echo "Whitespace check could not run (search tool exit status ${status}); this is a failure, not a pass." >&2
            return 1
            ;;
    esac
}

result=0
scan "Trailing whitespace" '[[:blank:]]+$' || result=1
scan "Carriage return (CRLF line ending)" $'\r' || result=1
exit "$result"
