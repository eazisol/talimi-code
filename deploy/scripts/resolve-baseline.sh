#!/usr/bin/env bash
# Resolves the TRUSTED deployment baseline that migration detection must diff against. Fails closed.
#
# Why: a manual staging deploy has no "previous push" (github.event.before is empty), and the old fallback HEAD~1 only saw the
# newest commit, so migrations added by earlier undeployed commits were never detected, linted or approved.
#
# Baseline = the commit of the LATEST verified staging release tag. Those annotated tags (staging-<date>-<time>-<sha7>, message
# "Staging release verified by run <id>") are created only by the release job after the live verification succeeded.
#   * the latest verified tag must be an ancestor of (or equal to) the commit being deployed, otherwise the deploy would
#     skip or reorder migrations -> error (use the rollback workflow for older commits);
#   * no verified tag at all (the very first release) -> only an explicit BOOTSTRAP_BASELINE_SHA is accepted. It is an operator
#     attestation, checked for shape and ancestry, and the Windows deployer additionally accepts it only while the server has no
#     releases\current.json. See docs/release/FIRST-RELEASE-BOOTSTRAP.md for how to derive it from the real database.
# Never falls back to HEAD~1 or to the latest push.
#
# Env: HEAD_SHA (required), BOOTSTRAP_BASELINE_SHA (optional). Output: base_sha=, baseline_source= (to $GITHUB_OUTPUT or stdout).
set -euo pipefail
out="${GITHUB_OUTPUT:-/dev/stdout}"
die() { echo "::error::$*"; exit 1; }

head_sha="$(git rev-parse --verify "${HEAD_SHA:-}^{commit}" 2>/dev/null)" || die "Cannot resolve the commit to deploy (HEAD_SHA='${HEAD_SHA:-}')."
bootstrap="${BOOTSTRAP_BASELINE_SHA:-}"

# newest valid verified-release tag (creation order). Format: <tag> <objecttype> <tagged commit> <subject>
verified_tag=""; verified_commit=""
while IFS='|' read -r tag otype commit subject; do
  [[ -n "$tag" ]] || continue
  [[ "$tag" =~ ^staging-[0-9]{8}-[0-9]{6}-([0-9a-f]{7})$ ]] || continue
  sha7="${BASH_REMATCH[1]}"
  [[ "$otype" == "tag" ]] || continue                                   # lightweight tags are not release records
  [[ "$subject" == "Staging release verified by run "* ]] || continue
  [[ "$commit" =~ ^[0-9a-f]{40}$ && "${commit:0:7}" == "$sha7" ]] || continue
  verified_tag="$tag"; verified_commit="$commit"; break
done < <(git for-each-ref --sort=-creatordate --format='%(refname:short)|%(objecttype)|%(*objectname)|%(contents:subject)' 'refs/tags/staging-*')

if [[ -n "$verified_tag" ]]; then
  git cat-file -e "${verified_commit}^{commit}" 2>/dev/null || die "Verified release tag $verified_tag points at a commit that is not in this clone."
  if ! git merge-base --is-ancestor "$verified_commit" "$head_sha"; then
    die "The latest verified staging release ($verified_tag, ${verified_commit:0:7}) is not an ancestor of ${head_sha:0:7}. Deploying it would skip or reorder migrations. Merge it into the commit being deployed, or use the rollback workflow."
  fi
  [[ -z "$bootstrap" ]] || echo "::warning::bootstrap_baseline_sha ignored: a verified release tag exists ($verified_tag)."
  { echo "base_sha=$verified_commit"; echo "baseline_source=verified-tag:$verified_tag"; } >> "$out"
  echo "Baseline: verified release $verified_tag (${verified_commit:0:7})"
  exit 0
fi

# first release: explicit, validated operator attestation
[[ -n "$bootstrap" ]] || die "No verified staging release exists yet (no annotated staging-* tag created by a successful verified deploy) and no bootstrap_baseline_sha was given. Failing closed: the deploy would not know which migrations are new. Follow docs/release/FIRST-RELEASE-BOOTSTRAP.md."
[[ "$bootstrap" =~ ^[0-9a-f]{40}$ ]] || die "bootstrap_baseline_sha must be a full 40-character lowercase commit SHA."
git cat-file -e "${bootstrap}^{commit}" 2>/dev/null || die "bootstrap_baseline_sha ${bootstrap:0:7} is not a commit in this repository."
git merge-base --is-ancestor "$bootstrap" "$head_sha" || die "bootstrap_baseline_sha ${bootstrap:0:7} is not an ancestor of the commit being deployed (${head_sha:0:7})."
{ echo "base_sha=$bootstrap"; echo "baseline_source=bootstrap-attested"; } >> "$out"
echo "Baseline: bootstrap attestation ${bootstrap:0:7} (first release only; the Windows deployer re-checks that releases\\current.json does not exist)"
