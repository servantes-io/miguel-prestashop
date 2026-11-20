#!/usr/bin/env bash
. "$(dirname "$0")/lib.sh"

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# make_zip <name> <version> <changelog-version>
make_zip() {
    local dir="$tmp/$1"
    mkdir -p "$dir/miguel"
    printf "<?php\nclass Miguel {\n    public function __construct()\n    {\n        \$this->version = '%s';\n    }\n}\n" "$2" > "$dir/miguel/miguel.php"
    printf '# CHANGELOG\n\n## v%s\n\nNotes for %s.\n' "$3" "$3" > "$dir/miguel/CHANGELOG.md"
    (cd "$dir" && zip -qr "$tmp/$1.zip" miguel)
}

make_zip good 1.5.0 1.5.0
make_zip nochangelog 1.5.0 1.4.0

assert_exit 0 bash "$SCRIPTS_DIR/check-release.sh" "$tmp/good.zip" v1.5.0
[ "$OUTPUT" = "version=1.5.0" ] || fail "expected stdout 'version=1.5.0', got: $OUTPUT"

assert_exit 1 bash "$SCRIPTS_DIR/check-release.sh" "$tmp/good.zip" v1.5.1
assert_contains "$OUTPUT" "1.5.1"
assert_contains "$OUTPUT" "1.5.0"

assert_exit 1 bash "$SCRIPTS_DIR/check-release.sh" "$tmp/good.zip" 1.5.0
assert_contains "$OUTPUT" "1.5.0"

assert_exit 1 bash "$SCRIPTS_DIR/check-release.sh" "$tmp/nochangelog.zip" v1.5.0
assert_contains "$OUTPUT" "No CHANGELOG section for v1.5.0"

assert_exit 1 bash "$SCRIPTS_DIR/check-release.sh" "$tmp/missing.zip" v1.5.0

finish
