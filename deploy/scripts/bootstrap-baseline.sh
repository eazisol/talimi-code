#!/usr/bin/env bash
# First-release bootstrap helper. READ-ONLY: touches no server and no database; it only reads git history and a text file.
#
#   bash deploy/scripts/bootstrap-baseline.sh <target-sha> <ran-migrations.txt>
#
# <ran-migrations.txt> = the migration names recorded in the staging database (one per line, with or without .php), produced by
# deploy/windows/Get-StagingMigrationEvidence.ps1 on the server. The script finds the baseline commit whose migration files are
# EXACTLY the ones already applied, then prints the two values to enter in the "Run workflow" form:
#   bootstrap_baseline_sha, approved_migration_count
# Fails (exit 1) when the database and the repository cannot be reconciled - for example a migration recorded in the database that
# the target commit does not contain, or no commit in the history that matches what the database has.
set -euo pipefail
target_in="${1:-}"; ran_file="${2:-}"
die() { echo "ERROR: $*" >&2; exit 1; }
[[ -n "$target_in" && -n "$ran_file" ]] || die "usage: bootstrap-baseline.sh <target-sha> <ran-migrations.txt>"
[[ -f "$ran_file" ]] || die "ran-migrations file not found: $ran_file"
target="$(git rev-parse --verify "${target_in}^{commit}" 2>/dev/null)" || die "unknown target commit $target_in"

norm() { sed -e 's/\r$//' -e 's#^.*/##' -e 's/\.php$//' | grep -E '^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+$' | LC_ALL=C sort -u; }
files_at() { git ls-tree -r --name-only "$1" -- backend/database/migrations 2>/dev/null | norm; }

ran="$(norm < "$ran_file" || true)"
[[ -n "$ran" ]] || die "no valid migration names in $ran_file (expected lines like 2024_01_01_000000_create_users_table)"
[[ "$(grep -vcE '^[[:space:]]*$' "$ran_file")" -eq "$(printf '%s\n' "$ran" | grep -c .)" ]] || echo "note: lines in $ran_file that are not migration names were ignored (or duplicates merged)" >&2

at_target="$(files_at "$target")"
unknown="$(comm -23 <(printf '%s\n' "$ran") <(printf '%s\n' "$at_target") || true)"
[[ -z "$unknown" ]] || { echo "ERROR: the database records migrations that the target commit does not contain:" >&2; echo "$unknown" >&2; exit 1; }

pending="$(comm -13 <(printf '%s\n' "$ran") <(printf '%s\n' "$at_target") || true)"
count=0; [[ -n "$pending" ]] && count="$(printf '%s\n' "$pending" | grep -c .)"

# walk the first-parent history from the target; the baseline is the OLDEST commit of the newest run of commits whose migration set equals the database
baseline=""; in_run=0; n=0
while read -r c; do
  n=$((n + 1)); [[ $n -le 2000 ]] || break
  if [[ "$(files_at "$c")" == "$ran" ]]; then baseline="$c"; in_run=1
  elif [[ $in_run -eq 1 ]]; then break; fi
done < <(git rev-list --first-parent "$target")
[[ -n "$baseline" ]] || die "no commit in the first 2000 first-parent commits has exactly the migrations the database has. The database and the repository cannot be reconciled automatically; do not deploy until this is understood."

echo "Target:    $target"
echo "Baseline:  $baseline  ($(git log -1 --format=%s "$baseline"))"
echo "Applied in database: $(printf '%s\n' "$ran" | grep -c .)   Pending for the target: $count"
if [[ $count -gt 0 ]]; then echo "Pending migrations (must all be reviewed before approving):"; printf '  %s\n' $pending; fi
echo
echo "Enter in 'Staging Deploy' > Run workflow (first run with plan_only=true):"
echo "  bootstrap_baseline_sha = $baseline"
echo "  approved_migration_count = $count   (type it only after reviewing the list above)"
