#!/usr/bin/env bash
# Minimal assert helpers for the CI script tests. Source this file.

SCRIPTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.github/scripts" && pwd)"
FIXTURES_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/fixtures" && pwd)"
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
FAILURES=0
OUTPUT=""
STATUS=0

# run <cmd...>: runs the command, capturing combined output in $OUTPUT and exit status in $STATUS.
run() {
    OUTPUT="$("$@" 2>&1)"
    STATUS=$?
}

fail() {
    echo "  FAIL: $1"
    FAILURES=$((FAILURES + 1))
}

# assert_exit <expected> <cmd...>
assert_exit() {
    local expected="$1"
    shift
    run "$@"
    if [ "$STATUS" -ne "$expected" ]; then
        fail "expected exit $expected, got $STATUS from: $*"
        printf '%s\n' "$OUTPUT" | sed 's/^/    | /'
    fi
}

# assert_contains <haystack> <needle>
assert_contains() {
    case "$1" in
        *"$2"*) ;;
        *) fail "expected output to contain: $2"; printf '%s\n' "$1" | sed 's/^/    | /' ;;
    esac
}

# assert_not_contains <haystack> <needle>
assert_not_contains() {
    case "$1" in
        *"$2"*) fail "expected output not to contain: $2"; printf '%s\n' "$1" | sed 's/^/    | /' ;;
        *) ;;
    esac
}

finish() {
    if [ "$FAILURES" -gt 0 ]; then
        echo "$FAILURES assertion(s) failed"
        exit 1
    fi
}
