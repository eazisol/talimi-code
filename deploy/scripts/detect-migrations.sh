#!/usr/bin/env bash
# Lists migration files added/changed between BASE_SHA and HEAD_SHA and writes
# changed=true|false and files=<newline list> to $GITHUB_OUTPUT (stdout when run locally).
set -euo pipefail
HEAD_SHA="${HEAD_SHA:-HEAD}"
BASE_SHA="${BASE_SHA:-}"
if [[ -z "$BASE_SHA" || "$BASE_SHA" =~ ^0+$ ]] || ! git cat-file -e "${BASE_SHA}^{commit}" 2>/dev/null; then
  BASE_SHA="$(git rev-parse "${HEAD_SHA}~1" 2>/dev/null || true)"
fi
if [[ -z "$BASE_SHA" ]]; then files=""; else
  files="$(git diff --name-only --diff-filter=AMR "$BASE_SHA" "$HEAD_SHA" -- backend/database/migrations || true)"
fi
changed=false; [[ -n "$files" ]] && changed=true
out="${GITHUB_OUTPUT:-/dev/stdout}"
{
  echo "changed=$changed"
  echo "files<<EOF_MIG"; echo "$files"; echo "EOF_MIG"
} >> "$out"
echo "Migration changes ($BASE_SHA..$HEAD_SHA): $changed"; [[ -n "$files" ]] && echo "$files" || true
