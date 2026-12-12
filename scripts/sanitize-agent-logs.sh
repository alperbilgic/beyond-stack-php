#!/usr/bin/env bash
set -euo pipefail

# Sanitizes exported coding-agent session logs before committing them under agent-logs/.
# Usage: ./scripts/sanitize-agent-logs.sh <input-file> <output-file>

if [[ $# -ne 2 ]]; then
  echo "Usage: $0 <input-file> <output-file>" >&2
  exit 1
fi

INPUT="$1"
OUTPUT="$2"

mkdir -p "$(dirname "$OUTPUT")"

# Strip local home paths, email addresses, common API keys/tokens, and obvious account IDs.
sed -E \
  -e 's#/Users/[^/"'"'"'[:space:]]+#<HOME>#g' \
  -e 's#/home/[^/"'"'"'[:space:]]+#<HOME>#g' \
  -e 's#[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}#<EMAIL>#g' \
  -e 's#(sk-[A-Za-z0-9_-]{16,}|AIza[0-9A-Za-z_-]{20,}|ghp_[A-Za-z0-9]{20,}|Bearer [A-Za-z0-9._-]{16,})#<REDACTED_SECRET>#g' \
  "$INPUT" > "$OUTPUT"

echo "Sanitized log written to $OUTPUT"
echo "Review $OUTPUT manually before committing to ensure no account IDs or sensitive data remain."
