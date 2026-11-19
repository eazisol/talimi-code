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
  # Scan everything EXCEPT the body of down(): rolling back a table that THIS migration creates (dropIfExists in down) is not a deploy-time
  # data-loss risk, but up() and any helper method are scanned with the unchanged patterns. Fail-safe: the whole file is scanned when down()
  # cannot be isolated reliably (unbalanced braces, down() declared before up(), no up()).
  scan="$(mktemp)"; cp "$f" "$scan"
  up_line="$(grep -nE 'function[[:space:]]+up[[:space:]]*\(' "$f" | head -1 | cut -d: -f1 || true)"; down_line="$(grep -nE 'function[[:space:]]+down[[:space:]]*\(' "$f" | head -1 | cut -d: -f1 || true)"
  if [[ -n "$up_line" && -n "$down_line" && "$up_line" -lt "$down_line" ]]; then
    awk 'BEGIN{skip=0;depth=0;started=0} { line=$0; if(!skip && line ~ /function[ \t]+down[ \t]*\(/){skip=1;depth=0;started=0} if(skip){ n=gsub(/\{/,"{",line); m=gsub(/\}/,"}",line); depth+=n-m; if(n>0)started=1; if(started && depth<=0){skip=0} next } print $0 } END{ if(skip) exit 3 }' "$f" > "$scan.new" && mv "$scan.new" "$scan" || { cp "$f" "$scan"; rm -f "$scan.new"; }
  fi
  if grep -nE 'dropColumn|dropIfExists|Schema::drop|->drop(Foreign|Index|Unique|Primary)?\(|truncate|DB::table\([^)]*\)[^;]*->(delete|truncate)|->(delete|forceDelete)\(|DB::statement\(.*(DROP|DELETE|TRUNCATE)' "$scan" >/tmp/mig-hits.txt; then
    echo "::warning file=$f::Potentially destructive schema operation (needs approval to deploy):"; cat /tmp/mig-hits.txt
    destructive=true
  fi
  rm -f "$scan" "$scan.new"
done
echo "destructive=$destructive" >> "${GITHUB_OUTPUT:-/dev/stdout}"
exit $fail
