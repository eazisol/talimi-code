# Talimi release guide (staging CI/CD)

Plain-language runbook. Technical details are in the workflow files under `.github/workflows/` and `deploy/`.

## 1. How a release works

```
push/merge to `staging`
  -> Checks (frontend typecheck + build, backend PHPUnit, dependency audit, secret scan, migration scan)
  -> Gate (stops if a migration deletes data and nobody approved it)
  -> Backend artifact built on GitHub, PULLED and applied by the VPS deployer (no runner on the VPS)
  -> Frontend deploy to Vercel "talimi-staging" -> https://staging.talimi.co
  -> Live verification of both URLs (same commit on both sides)
  -> Release tag staging-<date>-<sha> + summary   (failure => GitHub issue + optional chat message)
```

* Only one staging deployment runs at a time (`concurrency: talimi-staging-deploy`); newer pushes wait.
* The backend goes first. If it fails, the frontend is NOT deployed, so both stay on the previous release.
* If the backend succeeds but the frontend fails, the run is marked **PARTIAL (VERSION MISMATCH)**, never green.
* **CORRECTION 2026-11-27:** `frontend/vercel.json` currently has `git.deploymentEnabled.staging = true` (commit `95d6c23`, already on `origin/staging`), so a push to `staging` can start an ungated Vercel build. Turn it off in its own first commit before pushing release work (see `STAGING-RELEASE-PLAN-2026-11-27.md` section 6). The sentence below describes the intended state, not the current file.
* Vercel's own Git integration is switched off for `staging` and `main` (`frontend/vercel.json` → `git.deploymentEnabled` both `false`), so a push to GitHub never auto-deploys the SPA. Staging frontend releases are **manual-controlled**: GitHub Actions → Staging Deploy (workflow_dispatch) → `vercel deploy --prebuilt`. The commit author's Vercel membership does not matter.
* The full browser regression (`full-regression.yml`) is NOT part of every push. It runs weekly and on demand; run it before any Production promotion.

| Workflow | Trigger |
|---|---|
| `checks.yml` | pull requests to staging/main; reused by deploy |
| `staging-deploy.yml` | **manual only** ("Run workflow"); automatic push trigger disabled 2026-11-19 until the release is reviewed and approved |
| `staging-rollback.yml` | manual only |
| `full-regression.yml` | weekly + manual |
| `production-deploy.yml` | manual; **fails closed, not active** |

## 2. One-time setup (the only manual work)

### GitHub (repo admin) - Free private repo, see SECURITY-GATE.md
Repo `eazisol/talimi-code` > Settings > Secrets and variables > Actions. Environment secrets are **not** used (environment protection is not available/provable on this plan), so create **repository secrets**:

| Secret | Value | Required |
|---|---|---|
| `VERCEL_TOKEN` | Token from vercel.com > Account Settings > Tokens, created by a member of team *eazisols-projects*, with an expiry | yes |
| `VERCEL_ORG_ID` | `team_D6KMYEzxuWzeaQCLBXkJL2o5` | yes |
| `VERCEL_PROJECT_ID` | `prj_o8VMEIL8l227xffVisQv2lrPIuQR` (workflow refuses any project not named `talimi-staging`) | yes |
| `QA_EMAIL`, `QA_PASSWORD` | Dedicated staging QA account (no admin rights) | recommended |
| `NOTIFY_WEBHOOK_URL` | Slack/Teams incoming webhook | optional |

Repository **variable** `DEPLOY_ALLOWED_ACTORS` = comma-separated GitHub logins allowed to deploy (empty = deploys blocked). The same logins go into `C:\Talimi-Admin\allowed-actors.txt` on the server.

Branch protection and environment reviewers are **not available** on this plan (verified); after a GitHub Team upgrade enable them as listed in SECURITY-GATE.md section 4.

### Server (Windows admin, once)
No GitHub runner is installed on the VPS (a local account cannot be kept away from files that `BUILTIN\Users` can read, so workflow code never runs there). Follow **`docs/release/SERVER-SECURITY.md`**: dry-run `Setup-Server.ps1`, review, `-Apply`, create the read-only server token, enable the `Pull-Deploy` task. Nothing for CPA is created, changed or granted.

## 3. What the backend deploy does (`deploy/windows/Deploy-Backend.ps1`)

`Invoke-PullDeploy.ps1` (every minute, as `svc-talimi-deploy`) deploys only an in-progress run of the staging workflow on `staging`, started by an actor in the server-side allowlist, whose run-bound artifact matches GitHub's digest and whose CI jobs succeeded (details: SECURITY-GATE.md section 2). It then runs the admin-owned `Deploy-Backend.ps1`: locks out parallel runs; saves the previous release; syncs the built artifact over the backend (vendor already installed on GitHub; `.env`, `web.config`, `storage`, `bootstrap/cache` excluded); if migrations are pending: verified `mysqldump` backup, maintenance mode, `migrate --force`; `config:cache`/`route:cache`; writes `public/version.json`; recycles only `Talimi-Staging`; checks `/up`, `/api/v1/plans` (MySQL) and the deployed SHA; scans `laravel.log` (counts only) for CRITICAL entries; appends to `C:\Talimi-Staging\deploy-logs\history.jsonl`.

Never run: `migrate:fresh`, `migrate:reset`, `db:wipe`, general `db:seed` (CI fails if scripts mention them). `.env`, `public\web.config`, `storage\`, uploads and logs are never touched. Passwords/keys from `.env` are masked in all output.

If anything fails after the file switch, the **previous release files** are restored automatically. The database is never rolled back; if migrations had already run, the log says so.

Releases are kept in `C:\Talimi-Staging\releases` (last 5 + `baseline`). The IIS physical path is not changed; files are synced in place with automatic restore.

## 4. If a release fails (for the project manager)

1. Open GitHub > Actions > the red run. The top summary says what failed and which side is on which commit. An issue titled "Staging deploy failed" is also created.
2. **Checks failed** (red before "Deploy"): nothing was deployed. Ask the developer to fix and push again.
3. **Backend failed**: the server restored the previous code on its own; frontend untouched. Developer fixes forward, or do step 5.
4. **PARTIAL / version mismatch**: re-run the workflow (Actions > Staging Deploy > Run workflow, leave SHA blank). If it fails again, do step 5.
5. **Roll back**: Actions > **Staging Rollback** > Run workflow (leave target blank = the release before the latest good one, or paste a SHA from the tag list `staging-*`). Choose `both`. It redeploys old code only and runs the same live checks.
6. **Never** ask anyone to restore a database backup or undo migrations without the engineering owner's explicit approval. Backups are in `C:\Talimi-Staging\backups` (last 10 kept).
7. Server not picking up releases: the backend job times out after 30 min with that message; ask the server admin to check the `\Talimi\Pull-Deploy` scheduled task and `C:\Talimi-Staging\deploy-logs\pull-deploy.log`.

## 5. Queue, scheduler, Reverb (Windows, prepared but NOT enabled)

No background processing runs today (deliberately). `deploy/windows/Install-BackgroundServices.ps1` registers tasks under `\Talimi\`:

* **Scheduler**: `schedule:run` every minute.
* **Queue-Worker**: supervisor loop around `queue:work database --timeout=1800 --tries=3 --max-time=3600`. PCNTL does not exist on Windows, so `--timeout` is not enforced by Laravel; the supervisor hard-kills a worker after 5600 s and `retry_after=2000` releases the job. Waits while migrations are pending. Single instance via lock + `IgnoreNew`.
* **Reverb** (optional): bound to 127.0.0.1:8081; wss must be proxied by IIS. Enabling is refused unless `REVERB_ALLOWED_ORIGINS` lists explicit origins (no `*`) and the Reverb keys exist.
* Runs as `svc-talimi-worker` (Modify only on `storage`, `bootstrap/cache`, Talimi logs).
* Install registers everything **disabled**. `-Enable` refuses if migrations are pending, `QUEUE_CONNECTION` is not `database`, or AI/email provider keys are set without `-ApprovePaidProviders` (lectures would start calling paid providers).
* After enabling, each deploy runs `queue:restart`. Stop everything: create `C:\Talimi-Staging\services.stop`.
* **Before enabling**: dispatch one test job on a throw-away record and watch `C:\Talimi-Staging\logs\queue.log`; this has not been verified on the server yet.

## 6. Production (designed, not active)

`Development -> CI -> Staging deploy -> Staging QA -> Approval -> Production deploy -> Production smoke`

* `production-deploy.yml` is manual only, requires a SHA that carries a `staging-*` tag (the exact tested commit), and fails closed until `PRODUCTION_ENABLED=true`.
* Needs, none of which exist/are verified yet: separate Vercel project and domain, separate server/IIS site, **separate database and credentials**, its own GitHub Environment `production` with required reviewers (approval audit trail), backup + migration dry-run job, production smoke script (`post-deploy-verify.mjs` is hard-wired to staging hosts on purpose).
* Production secrets must live only in the `production` environment; the staging server deployer, its token and accounts must never be reused for it.

## 7. Known open items

* `/study/due` intermittent HTTP 500: unresolved; the verifier reports it as KNOWN-OPEN (never as pass) and does not block releases.
* Logo/hero images hosted at `/__l5e/...` return 404 off the original host; the UI fallback renders. Reported as KNOWN-OPEN.
* Queue/scheduler/Reverb health cannot be checked from outside; reported SKIPPED.
