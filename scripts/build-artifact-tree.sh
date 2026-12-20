#!/usr/bin/env bash
# Writes into <dest> what `git archive` would ship for the current working tree of <root>: every tracked file (even one
# a .gitignore pattern also matches), new files, uncommitted edits and deletions, with export-ignore honoured and
# untracked ignored files left out. Outside a Git work tree the tree is copied as it is: there is no metadata to apply.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "usage: build-artifact-tree.sh <root> <dest>" >&2
    exit 64
fi
root="$1"
dest="$2"

if git -C "$root" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    scratch="$(mktemp -d)"
    trap 'rm -rf "$scratch"' EXIT
    export GIT_INDEX_FILE="$scratch/index"
    # Start from what is committed: an empty index would treat a tracked file that matches .gitignore as ignored.
    if git -C "$root" rev-parse --verify --quiet HEAD >/dev/null; then
        git -C "$root" read-tree HEAD
    fi
    git -C "$root" add -A
    tree="$(git -C "$root" write-tree)"
    git -C "$root" archive "$tree" | tar -xf - -C "$dest"
else
    (cd "$root" && tar --exclude=./vendor --exclude=./composer.lock --exclude=./.phpunit.cache --exclude=./.php-cs-fixer.cache -cf - .) \
        | tar -xf - -C "$dest"
fi
