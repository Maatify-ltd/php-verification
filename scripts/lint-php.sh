#!/usr/bin/env bash
# PHP syntax validation of every package-owned PHP path (runtime, tests,
# scripts, tool configuration, governance helper). A failure of any file, a
# missing required path, a failing `find` or an empty file set fails the command.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

required=(src tests scripts examples .php-cs-fixer.php)
for path in "${required[@]}"; do
    if [ ! -e "$path" ]; then
        echo "Lint path is missing: $path" >&2
        exit 1
    fi
done

# The governance helper is excluded from the release archive, so it is linted where it exists (the repository).
paths=("${required[@]}")
[ -d .agents/helpers ] && paths+=(.agents/helpers)

# The list is produced before it is consumed: a `find` inside a process substitution cannot fail the script.
list="$(mktemp "${TMPDIR:-/tmp}/lint-php.XXXXXX")"
trap 'rm -f "$list"' EXIT
find "${paths[@]}" -name '*.php' -print0 > "$list"

if [ ! -s "$list" ]; then
    echo "No PHP files were found to lint." >&2
    exit 1
fi

status=0
while IFS= read -r -d '' file; do
    php -l "$file" >/dev/null || status=1
done < "$list"

exit "$status"
