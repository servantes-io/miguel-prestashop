#!/usr/bin/env bash
# Runs every tests/ci/test-*.sh; exits non-zero if any of them fails.

cd "$(dirname "$0")" || exit 1
failed=0
for t in test-*.sh; do
    echo "== $t"
    if bash "$t"; then
        echo "   ok"
    else
        failed=$((failed + 1))
    fi
done
if [ "$failed" -gt 0 ]; then
    echo "$failed test file(s) failed"
    exit 1
fi
echo "All CI script tests passed"
