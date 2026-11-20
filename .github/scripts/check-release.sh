#!/usr/bin/env bash
# Checks that a release zip matches its tag: tag vX.Y.Z, miguel/miguel.php version X.Y.Z,
# and a "## vX.Y.Z" section in miguel/CHANGELOG.md. Prints "version=X.Y.Z" on success.
# Usage: check-release.sh <zip> <tag>

zip="$1"
tag="$2"
script_dir="$(cd "$(dirname "$0")" && pwd)"

if ! printf '%s' "$tag" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$'; then
    echo "::error::Tag '$tag' is not of the form vX.Y.Z (e.g. v1.5.0)" >&2
    exit 1
fi
version="${tag#v}"

if [ ! -f "$zip" ]; then
    echo "::error::Release archive not found: $zip" >&2
    exit 1
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

if ! unzip -q "$zip" 'miguel/miguel.php' 'miguel/CHANGELOG.md' -d "$tmp" 2>/dev/null; then
    echo "::error::$zip must contain miguel/miguel.php and miguel/CHANGELOG.md" >&2
    exit 1
fi

module_version="$(sed -nE "s/^[[:space:]]*\\\$this->version[[:space:]]*=[[:space:]]*'([^']+)'.*/\1/p" "$tmp/miguel/miguel.php" | head -n 1)"
if [ "$module_version" != "$version" ]; then
    echo "::error::Tag $tag does not match the module version '${module_version:-<not found>}' in miguel/miguel.php" >&2
    exit 1
fi

if ! bash "$script_dir/changelog-section.sh" "$version" "$tmp/miguel/CHANGELOG.md" > /dev/null; then
    echo "::error::No CHANGELOG section for v$version in the release archive" >&2
    exit 1
fi

echo "version=$version"
