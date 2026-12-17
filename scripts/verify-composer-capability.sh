#!/usr/bin/env bash
# The dependency-policy gate (config.policy: advisories, malware, abandoned)
# needs a Composer release with the 2.10 policy model; an older Composer would
# ignore the policy silently. Fail closed instead (CI_WORKFLOW_STANDARD 5.1).
set -euo pipefail

raw_version="$(composer --version)"
composer_version="$(printf '%s\n' "$raw_version" | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"

if [ -z "$composer_version" ]; then
    echo "Unable to determine Composer version from: ${raw_version}" >&2
    exit 1
fi

echo "${raw_version}"

if [ "$(printf '%s\n' 2.10.0 "$composer_version" | sort -V | head -1)" != "2.10.0" ]; then
    echo "Composer 2.10.0 or newer is required for the dependency-policy gate (found ${composer_version})." >&2
    exit 1
fi
