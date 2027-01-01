#!/usr/bin/env bash
# Quick validity check for a push that changes only docs and skill files (lint-gate.md).
# Usage: bash scripts/dev/docs-check.sh <base-commit>
set -euo pipefail

base="${1:?usage: docs-check.sh <base-commit>}"
status=0

if ! git diff --check "$base" HEAD; then
    echo "✘ docs-check: whitespace errors in the changed files."
    status=1
fi

while IFS= read -r file; do
    [ -f "$file" ] || continue
    fences=$(grep -c '^```' "$file" || true)
    if [ $((fences % 2)) -ne 0 ]; then
        echo "✘ docs-check: $file has an unclosed code fence ($fences fence lines)."
        status=1
    fi
done < <(git diff --name-only --diff-filter=ACMR "$base" HEAD -- '*.md')

if [ "$status" -eq 0 ]; then
    echo "✓ docs-check: passed."
fi
exit "$status"
