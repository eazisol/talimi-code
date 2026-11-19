# "Run workflow" button for Staging Deploy (default-branch registration)

**Problem:** GitHub shows the "Run workflow" button for a `workflow_dispatch` workflow only if the workflow file exists on the
**default branch** (`main`). `main` has no `.github/` directory; the Staging Deploy workflow exists only on `staging`, so the button is missing.

**Fix:** put a tiny *registration stub* with the same name and the same dispatch inputs on `main`. The complete, tested workflow stays on
`staging` and nothing else is merged into `main`.

| | `main` (stub) | `staging` (real workflow) |
|---|---|---|
| File | `.github/workflows/staging-deploy.yml` (copy of `deploy/workflow-registration/staging-deploy.main-stub.yml`) | `.github/workflows/staging-deploy.yml` |
| Trigger | `workflow_dispatch` only | `workflow_dispatch` only (manual-only deployment) |
| Inputs | identical (`sha`, `approve_destructive_migrations`, `plan_only`, `approved_migration_count`, `bootstrap_baseline_sha`) | same |
| What it does | nothing: one job that fails with an explanation. No secrets, no environment, no reusable workflow, no checkout, `contents: read` | checks, baseline + migration review, approvals, backend + frontend deploy, live verification |

## How to run a staging deploy once the stub is on `main`

Actions > **Staging Deploy** > Run workflow > **Use workflow from: `staging`** (not `main`) > fill the inputs
(first `plan_only=true`; see FIRST-RELEASE-BOOTSTRAP.md). CLI: `gh workflow run staging-deploy.yml --ref staging -f plan_only=true`.
GitHub runs the file that is on the selected branch, so choosing `staging` runs the real workflow. Choosing `main` runs the stub, which refuses.

## Why only `staging` can really deploy (independent layers)

1. The stub deploys nothing and has no access to secrets.
2. The real workflow's first job has `if: github.ref == 'refs/heads/staging'`; the reusable deploy workflow's guard re-checks repository, ref and event and requires
   the actor to be in `DEPLOY_ALLOWED_ACTORS` (empty = blocked).
3. The Windows deployer accepts only runs with `head_branch == staging`, the exact workflow path, an actor in its own server-side allow-list, a green migration gate and CI jobs,
   and an artifact bound to that run. A stub run has no artifact and no gate job, so it can never be deployed.
4. Approvals stay mandatory: `plan_only` first, `approved_migration_count` must equal the reviewed count, `approve_destructive_migrations` for destructive operations.

`deploy/scripts/security-regression.mjs` (CI) checks that the stub stays workflow_dispatch-only, secret-free, fails when run, and has inputs identical to the real workflow.
If the real inputs change, update the stub (the check fails otherwise) and push the stub to `main` again.

## Publishing the stub (needs explicit approval - nothing here has been pushed)

A local branch `main` holds one commit on top of `origin/main` that adds only that one file (no application code, no merge). After approval:
`git push origin main` (normal fast-forward). The push triggers nothing: `main` has no push-triggered workflow. The Staging Deploy workflow is already registered
(from `staging`), so GitHub starts offering the button as soon as the file is on `main`. Deployment still also needs the repository secrets, `DEPLOY_ALLOWED_ACTORS`
and the enabled `Pull-Deploy` task (separate approvals).
