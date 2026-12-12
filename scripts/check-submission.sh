#!/usr/bin/env bash
set -euo pipefail

echo "==> Checking worklog length and hygiene"
WORKLOG=".worklog/README.md"
if [[ ! -f "$WORKLOG" ]]; then
  echo "ERROR: $WORKLOG is missing" >&2
  exit 1
fi

LINES=$(wc -l < "$WORKLOG" | tr -d ' ')
echo "    $WORKLOG line count: $LINES / 200"
if (( LINES >= 200 )); then
  echo "ERROR: $WORKLOG must stay under 200 lines" >&2
  exit 1
fi

if grep -q "Delete this example before you submit" "$WORKLOG"; then
  echo "ERROR: Remove the template example from $WORKLOG" >&2
  exit 1
fi

echo "==> Checking Decision trailers in git history"
COMMIT_COUNT=$(git rev-list --count HEAD 2>/dev/null || echo 0)
if (( COMMIT_COUNT == 0 )); then
  echo "ERROR: No commits found yet" >&2
  exit 1
fi

MISSING_TRAILER=0
while IFS= read -r sha; do
  # Skip pure merge commits that do not carry direct changes if needed, or verify all commits
  MSG=$(git log -1 --pretty=%B "$sha")
  if ! echo "$MSG" | grep -Eq '^Decision: D[0-9]+$'; then
    echo "WARN: Commit $sha is missing a 'Decision: D<n>' trailer"
    MISSING_TRAILER=1
  fi
done < <(git rev-list --no-merges HEAD)

if (( MISSING_TRAILER != 0 )); then
  echo "ERROR: One or more non-merge commits are missing a Decision trailer" >&2
  exit 1
fi

echo "==> Checking worklog commit history growth"
git log --oneline -- "$WORKLOG"

echo "==> Checking for accidentally tracked secrets or local paths"
if git ls-files --error-unmatch .env >/dev/null 2>&1; then
  echo "ERROR: .env is tracked in git!" >&2
  exit 1
fi

if git grep -nE '(/Users/|/home/[a-zA-Z0-9_-]+/|sk-[A-Za-z0-9]{20,}|AIza[0-9A-Za-z_-]{20,})' -- . ':!scripts/check-submission.sh' ':!scripts/sanitize-agent-logs.sh'; then
  echo "ERROR: Potential local path or secret found in tracked files!" >&2
  exit 1
fi

echo "==> Running PHP quality gates (composer check)"
composer check

echo "ALL SUBMISSION CHECKS PASSED."
