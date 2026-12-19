#!/usr/bin/env bash
# PHP syntax validation of every package-owned PHP path (runtime, tests,
# scripts, tool configuration). A failure of any file fails the command.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

status=0
while IFS= read -r -d '' file; do
    php -l "$file" >/dev/null || status=1
done < <(find src tests scripts examples .php-cs-fixer.php -name '*.php' -print0)

exit "$status"
