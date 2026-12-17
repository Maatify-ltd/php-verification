#!/usr/bin/env bash
# Workflow lint (CI_WORKFLOW_STANDARD 10): actionlint at a pinned version, installed
# with an integrity check, linting every workflow file of the given directories.
#
#   scripts/lint-workflows.sh <workflows-dir>...
set -euo pipefail

version="1.7.12"

if [ "$#" -eq 0 ]; then
    echo "usage: $0 <workflows-dir>..." >&2
    exit 64
fi

case "$(uname -s)-$(uname -m)" in
    Linux-x86_64)  asset="linux_amd64";  sha256="8aca8db96f1b94770f1b0d72b6dddcb1ebb8123cb3712530b08cc387b349a3d8" ;;
    Linux-aarch64) asset="linux_arm64";  sha256="325e971b6ba9bfa504672e29be93c24981eeb1c07576d730e9f7c8805afff0c6" ;;
    Darwin-arm64)  asset="darwin_arm64"; sha256="aba9ced2dee8d27fecca3dc7feb1a7f9a52caefa1eb46f3271ea66b6e0e6953f" ;;
    Darwin-x86_64) asset="darwin_amd64"; sha256="5b44c3bc2255115c9b69e30efc0fecdf498fdb63c5d58e17084fd5f16324c644" ;;
    *) echo "No pinned actionlint build for $(uname -s)-$(uname -m)" >&2; exit 1 ;;
esac

work="$(mktemp -d "${TMPDIR:-/tmp}/actionlint.XXXXXX")"
trap 'rm -rf "$work"' EXIT

archive="$work/actionlint.tar.gz"
curl -fsSL -o "$archive" "https://github.com/rhysd/actionlint/releases/download/v${version}/actionlint_${version}_${asset}.tar.gz"

if command -v sha256sum >/dev/null 2>&1; then
    actual="$(sha256sum "$archive" | cut -d' ' -f1)"
else
    actual="$(shasum -a 256 "$archive" | cut -d' ' -f1)"
fi
if [ "$actual" != "$sha256" ]; then
    echo "actionlint ${version} (${asset}) failed its integrity check" >&2
    exit 1
fi

tar -xzf "$archive" -C "$work" actionlint

# The repository's actionlint configuration (for example custom self-hosted runner
# labels) lives next to the workflows directory (.github/actionlint.yaml). actionlint
# only finds it on its own inside a Git work tree, so pass it explicitly: the same
# result in a Host checkout, in the extracted repository and in a plain snapshot copy.
status=0
checked=0
for dir in "$@"; do
    files=()
    for file in "$dir"/*.yml "$dir"/*.yaml; do
        [ -e "$file" ] && files+=("$file")
    done
    if [ "${#files[@]}" -eq 0 ]; then
        echo "No workflow files found in: $dir" >&2
        exit 1
    fi

    config=()
    for candidate in "$dir/../actionlint.yaml" "$dir/../actionlint.yml"; do
        if [ -f "$candidate" ]; then
            config=(-config-file "$candidate")
            break
        fi
    done

    "$work/actionlint" -color ${config[@]+"${config[@]}"} "${files[@]}" || status=1
    checked=$((checked + ${#files[@]}))
done

echo "actionlint ${version}: ${checked} workflow file(s) checked"
exit "$status"
