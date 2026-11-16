#!/usr/bin/env bash
# Static safety checks.
#  1. Deploy tooling must never call migrate:fresh / migrate:reset / db:wipe / general db:seed.  (BLOCKS)
#  2. Migrations touched in this change that contain destructive operations are reported
#     as destructive=true so the pipeline can demand explicit approval.             (GATES)
set -euo pipefail
fail=0
# Scan executable tooling only (not docs). Comment lines are ignored; this file is excluded.
hits="$(grep -rnE 'migrate:(fresh|reset|refresh)|db:wipe|db:seed' deploy .github --include='*.ps1' --include='*.sh' --include='*.yml' --include='*.mjs' 2>/dev/null   | grep -v 'lint-migrations.sh' | grep -vE '^[^:]+:[0-9]+:[[:space:]]*(#|//)' | grep -v -- '--class' || true)"
if [[ -n "$hits" ]]; then
  echo "$hits"; echo "::error::Deploy tooling references a forbidden database command"; fail=1
fi
files="$(git diff --name-only --diff-filter=AMR "${BASE_SHA:-HEAD~1}" "${HEAD_SHA:-HEAD}" -- backend/database/migrations 2>/dev/null || true)"
destructive=false
for f in $files; do
  [[ -f "$f" ]] || continue
  if grep -nE 'dropColumn|dropIfExists|Schema::drop|->drop(Foreign|Index|Unique|Primary)?\(|truncate|DB::table\([^)]*\)->(delete|truncate)|DB::statement\(.*(DROP|DELETE|TRUNCATE)' "$f" >/tmp/mig-hits.txt; then
    echo "::warning file=$f::Potentially destructive schema operation (needs approval to deploy):"; cat /tmp/mig-hits.txt
    destructive=true
  fi
done
echo "destructive=$destructive" >> "${GITHUB_OUTPUT:-/dev/stdout}"
exit $fail
