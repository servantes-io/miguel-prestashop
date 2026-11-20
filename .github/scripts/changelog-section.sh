#!/usr/bin/env bash
# Prints the body of the "## vX.Y.Z" section of a changelog (default: CHANGELOG.md).
# Usage: changelog-section.sh <X.Y.Z> [changelog]

version="$1"
changelog="${2:-CHANGELOG.md}"

if [ -z "$version" ] || [ ! -f "$changelog" ]; then
    echo "Usage: $0 <X.Y.Z> [changelog]  (changelog not found: $changelog)" >&2
    exit 1
fi

section="$(awk -v header="## v$version" '
    { sub(/\r$/, "") }
    $0 == header { found = 1; next }
    found && /^## / { exit }
    found { lines[++n] = $0 }
    END {
        first = 1; while (first <= n && lines[first] ~ /^[[:space:]]*$/) first++
        last = n;  while (last >= first && lines[last] ~ /^[[:space:]]*$/) last--
        for (i = first; i <= last; i++) print lines[i]
    }
' "$changelog")"

if [ -z "$section" ]; then
    echo "No CHANGELOG section for v$version in $changelog" >&2
    exit 1
fi

printf '%s\n' "$section"
