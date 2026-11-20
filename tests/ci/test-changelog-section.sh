#!/usr/bin/env bash
. "$(dirname "$0")/lib.sh"

# exact match: v1.5.1 must not pick up v1.5.10
assert_exit 0 bash "$SCRIPTS_DIR/changelog-section.sh" 1.5.1 "$FIXTURES_DIR/CHANGELOG.md"
assert_contains "$OUTPUT" "One release notes."
assert_not_contains "$OUTPUT" "Ten release notes."
assert_not_contains "$OUTPUT" "Zero release notes."
assert_not_contains "$OUTPUT" "## v"

# last section in the file, no following header
assert_exit 0 bash "$SCRIPTS_DIR/changelog-section.sh" 1.0.0 "$FIXTURES_DIR/CHANGELOG.md"
[ "$OUTPUT" = "Init version." ] || fail "expected exactly 'Init version.', got: $OUTPUT"

# missing version
assert_exit 1 bash "$SCRIPTS_DIR/changelog-section.sh" 9.9.9 "$FIXTURES_DIR/CHANGELOG.md"
assert_contains "$OUTPUT" "No CHANGELOG section for v9.9.9"

# empty section
tmp="$(mktemp)"
printf '## v2.0.0\n\n\n## v1.0.0\n\nx\n' > "$tmp"
assert_exit 1 bash "$SCRIPTS_DIR/changelog-section.sh" 2.0.0 "$tmp"
assert_contains "$OUTPUT" "No CHANGELOG section for v2.0.0"
rm -f "$tmp"

# the repo's real changelog, default path relative to cwd
cd "$REPO_ROOT" || exit 1
assert_exit 0 bash "$SCRIPTS_DIR/changelog-section.sh" 1.5.0
case "$OUTPUT" in Added:*) ;; *) fail "expected real v1.5.0 section to start with 'Added:', got: ${OUTPUT%%$'\n'*}" ;; esac

finish
