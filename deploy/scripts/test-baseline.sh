#!/usr/bin/env bash
# Regression tests for resolve-baseline.sh, detect-migrations.sh (REQUIRE_BASE) and bootstrap-baseline.sh.
# Everything runs in throw-away git repositories under a temp directory; no network, no server, no database.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
pass=0; failn=0
ok() { pass=$((pass + 1)); echo "PASS  $1"; }
no() { failn=$((failn + 1)); echo "FAIL  $1 ${2:+-> $2}"; }
check() { local name="$1"; shift; if "$@"; then ok "$name"; else no "$name"; fi; }

new_repo() { local d="$tmp/$1"; rm -rf "$d"; mkdir -p "$d/backend/database/migrations"; git -C "$d" init -q -b staging; git -C "$d" config commit.gpgsign false; git -C "$d" config core.autocrlf false; echo "$d"; }
mig() { # repo name   (adds a migration file in its own commit)
  printf '<?php\n// %s\n' "$2" > "$1/backend/database/migrations/$2.php"; git -C "$1" add -A; git -C "$1" commit -q -m "add $2"; }
sha() { git -C "$1" rev-parse "${2:-HEAD}"; }
vtag() { # repo commit [subject] [name]  -> annotated verified tag
  local c; c="$(sha "$1" "$2")"; local name="${4:-staging-20261101-120000-${c:0:7}}"
  git -C "$1" tag -a "$name" "$c" -m "${3:-Staging release verified by run 123}"; echo "$name"; }
resolve() { ( cd "$1" && HEAD_SHA="$2" BOOTSTRAP_BASELINE_SHA="${3:-}" GITHUB_OUTPUT="$tmp/out.txt" bash "$here/resolve-baseline.sh" >"$tmp/res.log" 2>&1 ); }
outv() { sed -n "s/^$1=//p" "$tmp/out.txt" | tail -1; }
detect() { : > "$tmp/det.txt"; ( cd "$1" && BASE_SHA="$2" HEAD_SHA="$3" REQUIRE_BASE="${4:-}" GITHUB_OUTPUT="$tmp/det.txt" bash "$here/detect-migrations.sh" >"$tmp/det.log" 2>&1 ); }

# ---------- resolve-baseline.sh ----------
r="$(new_repo r1)"; mig "$r" 2024_01_01_000000_a; mig "$r" 2024_01_02_000000_b
: > "$tmp/out.txt"
resolve "$r" "$(sha "$r")" ""; rc=$?
check "no verified tag, no bootstrap -> exit 1" test $rc -ne 0
check "failure message explains the bootstrap procedure" grep -q "FIRST-RELEASE-BOOTSTRAP" "$tmp/res.log"
check "nothing is written to the output when failing" test ! -s "$tmp/out.txt"

git -C "$r" tag light "$(sha "$r" HEAD~1)"; git -C "$r" tag staging-20261101-120000-$(sha "$r" HEAD~1 | cut -c1-7) "$(sha "$r" HEAD~1)"
resolve "$r" "$(sha "$r")" ""; rc=$?
check "lightweight staging-* tag is not a release record" test $rc -ne 0
vtag "$r" HEAD~1 "Some other message" staging-20261101-130000-$(sha "$r" HEAD~1 | cut -c1-7) >/dev/null
resolve "$r" "$(sha "$r")" ""; rc=$?
check "annotated tag with the wrong message is ignored" test $rc -ne 0
git -C "$r" tag -a staging-20261101-140000-abcdef0 "$(sha "$r" HEAD~1)" -m "Staging release verified by run 9"
resolve "$r" "$(sha "$r")" ""; rc=$?
check "tag whose sha7 does not match its commit is ignored" test $rc -ne 0

r="$(new_repo r2)"; mig "$r" 2024_01_01_000000_a; vtag "$r" HEAD >/dev/null
base="$(sha "$r")"
mig "$r" 2024_02_01_000000_b; mig "$r" 2024_02_02_000000_c; mig "$r" 2024_02_03_000000_d; mig "$r" 2024_02_04_000000_e
resolve "$r" "$(sha "$r")" ""; rc=$?
check "verified tag -> baseline is the tagged commit" test $rc -eq 0 -a "$(outv base_sha)" = "$base"
check "baseline_source names the tag" test "$(outv baseline_source)" = "verified-tag:staging-20261101-120000-${base:0:7}"
detect "$r" "$base" "$(sha "$r")" 1; rc=$?
check "REQUIRE_BASE: all FOUR migrations from four commits are detected" test $rc -eq 0 -a "$(grep -c '^backend/database/migrations/2024_02' "$tmp/det.txt")" -eq 4
detect "$r" "" "$(sha "$r")" ""; rc=$?
check "legacy HEAD~1 diff (old behaviour) would have seen only ONE of them" test "$(grep -c '^backend/database/migrations/' "$tmp/det.txt")" -eq 1
check "bootstrap value is ignored (with a warning) once a verified tag exists" bash -c "cd '$r' && HEAD_SHA=$(sha "$r") BOOTSTRAP_BASELINE_SHA=$(sha "$r" HEAD~2) GITHUB_OUTPUT='$tmp/o2.txt' bash '$here/resolve-baseline.sh' 2>&1 | grep -q 'ignored' && grep -q 'verified-tag' '$tmp/o2.txt'"

# newest verified tag wins; and it must be an ancestor
vtag "$r" HEAD~1 "Staging release verified by run 124" staging-20261102-120000-$(sha "$r" HEAD~1 | cut -c1-7) >/dev/null
sleep 1; resolve "$r" "$(sha "$r")" ""
check "newest verified tag (by creation) is chosen" test "$(outv base_sha)" = "$(sha "$r" HEAD~1)"
git -C "$r" checkout -q -b side "$base"; mig "$r" 2024_03_01_000000_side; side="$(sha "$r")"
resolve "$r" "$side" ""; rc=$?
check "latest verified release not contained in the target -> exit 1" test $rc -ne 0
check "message says it would skip/reorder migrations" grep -q "skip or reorder" "$tmp/res.log"
git -C "$r" checkout -q staging

# bootstrap
r="$(new_repo r3)"; mig "$r" 2024_01_01_000000_a; mig "$r" 2024_01_02_000000_b; b="$(sha "$r")"; mig "$r" 2024_02_01_000000_c; mig "$r" 2024_02_02_000000_d; mig "$r" 2024_02_03_000000_e; mig "$r" 2024_02_04_000000_f
head="$(sha "$r")"
resolve "$r" "$head" "$b"; rc=$?
check "first release: valid bootstrap attestation accepted" test $rc -eq 0 -a "$(outv base_sha)" = "$b" -a "$(outv baseline_source)" = "bootstrap-attested"
detect "$r" "$b" "$head" 1
check "first release: all four pending migrations detected from the bootstrap baseline" test "$(grep -c '^backend/database/migrations/2024_02' "$tmp/det.txt")" -eq 4
resolve "$r" "$head" "abc123"; check "bootstrap: short sha rejected" test $? -ne 0
resolve "$r" "$head" "$(printf 'a%.0s' {1..40})"; check "bootstrap: unknown commit rejected" test $? -ne 0
resolve "$r" "$head" "$(echo $b | tr a-f A-F)"; check "bootstrap: uppercase/odd value rejected" test $? -ne 0
git -C "$r" checkout -q -b other "$b"; mig "$r" 2024_09_01_000000_x; o="$(sha "$r")"; git -C "$r" checkout -q staging
resolve "$r" "$head" "$o"; check "bootstrap: commit that is not an ancestor rejected" test $? -ne 0
resolve "$r" "$head" "$head"; check "bootstrap equal to the target is accepted (nothing pending)" test $? -eq 0

# ---------- deterministic selection: release tags created in the SAME SECOND (regression: GitHub Checks #7) ----------
# git sorts equal timestamps by ref name, so "newest first" returned the OLDEST release. Selection must depend on ancestry only, whatever the
# timestamps and names are. Every tag below gets the identical committer date, and names are chosen in both orders relative to history.
SAME="2026-11-02T10:00:00+00:00"
tagat() { GIT_COMMITTER_DATE="$SAME" git -C "$1" tag -a "$3" "$(sha "$1" "$2")" -m "Staging release verified by run ${4:-1}"; }
tn() { local c; c="$(sha "$1" "$2")"; echo "staging-$3-${c:0:7}"; }   # tag name for repo/commit with a date stamp like 20261105-120000

r="$(new_repo r5)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; c2="$(sha "$r")"; mig "$r" 2024_03_01_000000_c; c3="$(sha "$r")"; mig "$r" 2024_04_01_000000_d; head5="$(sha "$r")"

tagat "$r" "$c1" "$(tn "$r" "$c1" 20261105-120000)"; tagat "$r" "$c2" "$(tn "$r" "$c2" 20261101-120000)" 2
resolve "$r" "$head5" ""; rc=$?
check "same second, OLDER release has the LATER-sorting name -> still the descendant release wins" test $rc -eq 0 -a "$(outv base_sha)" = "$c2"

r="$(new_repo r6)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; c2="$(sha "$r")"; mig "$r" 2024_03_01_000000_c; head6="$(sha "$r")"
tagat "$r" "$c1" "$(tn "$r" "$c1" 20261101-120000)"; tagat "$r" "$c2" "$(tn "$r" "$c2" 20261105-120000)" 2
resolve "$r" "$head6" ""; rc=$?
check "same second, names ascending with history -> the descendant release wins" test $rc -eq 0 -a "$(outv base_sha)" = "$c2"

r="$(new_repo r7)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; c2="$(sha "$r")"; mig "$r" 2024_03_01_000000_c; c3="$(sha "$r")"; mig "$r" 2024_04_01_000000_d; head7="$(sha "$r")"
tagat "$r" "$c2" "$(tn "$r" "$c2" 20261103-120000)"; tagat "$r" "$c3" "$(tn "$r" "$c3" 20261101-120000)" 2; tagat "$r" "$c1" "$(tn "$r" "$c1" 20261107-120000)" 3
resolve "$r" "$head7" ""; rc=$?
check "three releases, shuffled names, one second -> the tip of the chain is the baseline" test $rc -eq 0 -a "$(outv base_sha)" = "$c3"
for i in 1 2 3 4 5; do resolve "$r" "$head7" ""; got="${got:-}$(outv base_sha | cut -c1-7)"; done
check "the result is identical on repeated runs (no ordering luck)" test "$got" = "$(printf "${c3:0:7}%.0s" 1 2 3 4 5)"

# a newer verified release that is NOT an ancestor of the target must ALWAYS block, in both name orders
for order in "20261105-120000 20261101-120000" "20261101-120000 20261105-120000"; do
  set -- $order
  r="$(new_repo r8)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; c2="$(sha "$r")"
  git -C "$r" checkout -q -b side8 "$c1"; mig "$r" 2024_09_01_000000_side; side8="$(sha "$r")"; git -C "$r" checkout -q staging
  tagat "$r" "$c1" "$(tn "$r" "$c1" "$1")"; tagat "$r" "$c2" "$(tn "$r" "$c2" "$2")" 2
  resolve "$r" "$side8" ""; rc=$?
  check "same second ($1 / $2): newer verified release not contained in the target -> exit 1" test $rc -ne 0
  check "same second ($1 / $2): message says it would skip/reorder migrations" grep -q "skip or reorder" "$tmp/res.log"
done

# unrelated verified releases (two tips) cannot be ordered -> fail closed
r="$(new_repo r9)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; c2="$(sha "$r")"
git -C "$r" checkout -q -b side9 "$c1"; mig "$r" 2024_09_01_000000_side; s9="$(sha "$r")"; git -C "$r" checkout -q staging
tagat "$r" "$c2" "$(tn "$r" "$c2" 20261101-120000)"; tagat "$r" "$s9" "$(tn "$r" "$s9" 20261105-120000)" 2
resolve "$r" "$c2" ""; rc=$?
check "verified releases on unrelated branches -> exit 1 (cannot tell which is deployed)" test $rc -ne 0
check "message names the problem" grep -q "do not form a single chain" "$tmp/res.log"

# two verified tags on the same commit (same commit deployed twice): deterministic greatest name
r="$(new_repo r10)"; mig "$r" 2024_01_01_000000_a; c1="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; head10="$(sha "$r")"
tagat "$r" "$c1" "$(tn "$r" "$c1" 20261105-120000)"; tagat "$r" "$c1" "$(tn "$r" "$c1" 20261101-120000)" 2
resolve "$r" "$head10" ""; rc=$?
check "two verified tags on one commit: baseline is that commit, source is the greatest tag name" test $rc -eq 0 -a "$(outv base_sha)" = "$c1" -a "$(outv baseline_source)" = "verified-tag:$(tn "$r" "$c1" 20261105-120000)"

# fail-closed / first-release behaviour unchanged with same-second noise: invalid tags never count, bootstrap still works
r="$(new_repo r11)"; mig "$r" 2024_01_01_000000_a; b11="$(sha "$r")"; mig "$r" 2024_02_01_000000_b; head11="$(sha "$r")"
GIT_COMMITTER_DATE="$SAME" git -C "$r" tag light-ish "$b11"; git -C "$r" tag "$(tn "$r" "$b11" 20261105-120000)" "$b11"
GIT_COMMITTER_DATE="$SAME" git -C "$r" tag -a "$(tn "$r" "$b11" 20261106-120000)" "$b11" -m "not a release record"
resolve "$r" "$head11" ""; check "only invalid/lightweight/mis-messaged tags and no bootstrap -> still fails closed" test $? -ne 0
resolve "$r" "$head11" "$b11"; check "only invalid tags + bootstrap attestation -> first-release path still works" test $? -eq 0 -a "$(outv baseline_source)" = "bootstrap-attested"

# ---------- detect-migrations.sh REQUIRE_BASE ----------
detect "$r" "" "$head" 1; check "REQUIRE_BASE: empty baseline fails (no HEAD~1 fallback)" test $? -ne 0
detect "$r" "0000000000000000000000000000000000000000" "$head" 1; check "REQUIRE_BASE: all-zero baseline fails" test $? -ne 0
detect "$r" "$(printf 'b%.0s' {1..40})" "$head" 1; check "REQUIRE_BASE: unknown baseline fails" test $? -ne 0
detect "$r" "$o" "$head" 1; check "REQUIRE_BASE: baseline that is not an ancestor fails" test $? -ne 0
git -C "$r" rm -q backend/database/migrations/2024_01_01_000000_a.php; git -C "$r" commit -q -m "remove a (existed at the baseline)"
detect "$r" "$b" "$(sha "$r")" 1; check "REQUIRE_BASE: a removed migration file fails" test $? -ne 0
detect "$r" "" "$(sha "$r")" ""; check "legacy mode without REQUIRE_BASE still falls back (push/PR validation unchanged)" test $? -eq 0

# ---------- bootstrap-baseline.sh (database evidence -> baseline) ----------
r="$(new_repo r4)"; mig "$r" 2024_01_01_000000_a; mig "$r" 2024_01_02_000000_b; b="$(sha "$r")"
printf '# docs\n' > "$r/README.md"; git -C "$r" add -A; git -C "$r" commit -q -m "docs only"; b2="$(sha "$r")"
mig "$r" 2024_02_01_000000_c; mig "$r" 2024_02_02_000000_d; mig "$r" 2024_02_03_000000_e; mig "$r" 2024_02_04_000000_f; head="$(sha "$r")"
printf '2024_01_01_000000_a\r\n2024_01_02_000000_b\r\n' > "$tmp/ran.txt"
( cd "$r" && bash "$here/bootstrap-baseline.sh" "$head" "$tmp/ran.txt" > "$tmp/bs.log" 2>&1 ); rc=$?
check "bootstrap helper: reconciles the database with git" test $rc -eq 0
check "bootstrap helper: picks the OLDEST commit of the matching run (conservative)" grep -q "bootstrap_baseline_sha = $b$" "$tmp/bs.log"
check "bootstrap helper: reports exactly four pending migrations" grep -q "approved_migration_count = 4" "$tmp/bs.log"
check "bootstrap helper: lists the four pending names" test "$(grep -c '^  2024_02_0' "$tmp/bs.log")" -eq 4
printf '2024_01_01_000000_a\n2024_01_02_000000_b\n2024_05_05_000000_ghost\n' > "$tmp/ran2.txt"
( cd "$r" && bash "$here/bootstrap-baseline.sh" "$head" "$tmp/ran2.txt" > "$tmp/bs2.log" 2>&1 ); check "bootstrap helper: a migration only the database has -> fails" test $? -ne 0
printf '2024_01_02_000000_b\n' > "$tmp/ran3.txt"
( cd "$r" && bash "$here/bootstrap-baseline.sh" "$head" "$tmp/ran3.txt" > "$tmp/bs3.log" 2>&1 ); check "bootstrap helper: database matches no commit -> fails" test $? -ne 0
: > "$tmp/ran4.txt"
( cd "$r" && bash "$here/bootstrap-baseline.sh" "$head" "$tmp/ran4.txt" > "$tmp/bs4.log" 2>&1 ); check "bootstrap helper: empty evidence file -> fails" test $? -ne 0
( cd "$r" && bash "$here/bootstrap-baseline.sh" "$head" "$tmp/nope.txt" > "$tmp/bs5.log" 2>&1 ); check "bootstrap helper: missing evidence file -> fails" test $? -ne 0

echo; if [[ $failn -gt 0 ]]; then echo "$failn baseline check(s) FAILED ($pass passed)"; exit 1; fi
[[ $pass -ge 45 ]] || { echo "only $pass checks ran"; exit 1; }
echo "All baseline checks passed ($pass)"
