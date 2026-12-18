#!/usr/bin/env bash
# Lists migration files added/changed between BASE_SHA and HEAD_SHA and writes
# changed=true|false and files=<newline list> to $GITHUB_OUTPUT (stdout when run locally).
#
# REQUIRE_BASE=1 (used for staging deploys): BASE_SHA must be a valid commit that is an ancestor of HEAD_SHA, otherwise this FAILS.
# There is no HEAD~1 fallback in that mode (it hid migrations from earlier undeployed commits), and removed migration files
# are an error. Without REQUIRE_BASE (push / pull-request validation) the old behaviour is kept.
set -euo pipefail
HEAD_SHA="${HEAD_SHA:-HEAD}"
BASE_SHA="${BASE_SHA:-}"
if [[ "${REQUIRE_BASE:-}" == "1" ]]; then
  [[ -n "$BASE_SHA" && ! "$BASE_SHA" =~ ^0+$ ]] || { echo "::error::No trusted deployment baseline (BASE_SHA empty). Failing closed."; exit 1; }
  git cat-file -e "${BASE_SHA}^{commit}" 2>/dev/null || { echo "::error::Baseline ${BASE_SHA} is not a commit in this clone. Failing closed."; exit 1; }
  git merge-base --is-ancestor "$BASE_SHA" "$HEAD_SHA" || { echo "::error::Baseline ${BASE_SHA:0:7} is not an ancestor of ${HEAD_SHA:0:7}. Failing closed."; exit 1; }
  removed="$(git diff --name-only --diff-filter=D "$BASE_SHA" "$HEAD_SHA" -- backend/database/migrations || true)"
  [[ -z "$removed" ]] || { echo "::error::Migration files were removed since the baseline (an applied migration must never disappear):"; echo "$removed"; exit 1; }
elif [[ -z "$BASE_SHA" || "$BASE_SHA" =~ ^0+$ ]] || ! git cat-file -e "${BASE_SHA}^{commit}" 2>/dev/null; then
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
