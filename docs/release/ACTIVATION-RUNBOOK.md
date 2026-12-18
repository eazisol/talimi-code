# Staging activation runbook (Windows VPS + GitHub) — NOT yet approved

Status: **NO-GO.** Nothing here has been executed on the VPS by the author. Every step needs the owner's explicit approval, one step at a time.
Scope: **staging only** (`C:\Talimi-Staging`, pool/site `Talimi-Staging`, `https://api-staging.talimi.co`, Vercel project `talimi-staging`).
Never touched by any step: the CPA site, its pool, bindings, certificate, files, database; Production; any other IIS object.
Rule for every step: if a STOP condition occurs, do not continue; run the listed rollback and send the log.

## Gate 0 — owner decisions and inputs (nothing can start without these)
| # | Needed from the owner | Why |
|---|---|---|
| G0.1 | A written decision on the **CPA exposure**: (a) the CPA owner applies the ACL correction in SECURITY-GATE.md 6.4, or (b) Talimi moves to its own VM, or (c) a signed acceptance of the `Users`-read (and `IIS_IUSRS` write) exposure. Full isolation is **not** achieved by this pipeline. | blocker B4/B9 |
| G0.2 | GitHub plan decision (branch protection / environment reviewers are not available on Free private repos) or a written acceptance; repository **secrets** `VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID` (+ optional `QA_EMAIL`, `QA_PASSWORD`, `NOTIFY_WEBHOOK_URL`); repository **variable** `DEPLOY_ALLOWED_ACTORS`; collaborator audit | B1–B3 |
| G0.3 | A fine-grained GitHub token for the server (Contents/Metadata/Actions read, Commit statuses read+write, one repository, expiry), stored by the administrator in `C:\Talimi-Admin\secrets\github-deploy.token` — never in Git, chat or tickets | pull deployer |
| G0.4 | `mysqldump.exe` installed and one restore tested into a scratch database | backup before migrations |
| G0.5 | A quiet window and an administrator on the VPS | pool recycle |
| G0.6 | `svc-talimi-worker` is created by `Setup-Server.ps1 -Apply` (random password shown once → password manager). `svc-talimi-deploy` already exists and is kept untouched | accounts |

## Step V — validation (no change; run first, always)
```powershell
cd <repo>\deploy\windows
.\Invoke-AdminValidation.ps1 -InstallPortableNode     # elevated; optional: -OtherSitePaths '<cpa web.config>' (read-only report); -RequireNode
```
STOP if the exit code is not 0 (the log path is printed). Part B is informational: a failing Harden preflight is expected until Step 2.
`-InstallPortableNode` only matters if the VPS has no Node.js: it places a SHA-256-pinned portable Node under `C:\Talimi-Staging\tools\node` (Talimi-only; no installer/PATH/registry change) so A6 really executes. Without it, check A6 (`security-regression.mjs`) is reported separately as SKIPPED there. It is **mandatory in GitHub Actions** (`checks.yml`, job *Dependency audit*) and can be enforced locally with `-RequireNode`. All ACL checks (A4) must show 0 FAIL and 0 SKIP.

## Step 1 — anonymous identity becomes the pool identity (IIS, Talimi site only)
```powershell
.\Harden-TalimiPool.ps1 -AnonymousOnly                                  # preflight, read-only
.\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle        # recycles ONLY Talimi-Staging
```
STOP: preflight exit 3 (read the printed reason), a custom (non-IUSR) anonymous account, any other application on the pool.
Rollback (also automatic when the health check fails): `.\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]` (restores the snapshot of that run, starts the Talimi pool, verifies health; exit 2 = CRITICAL, see SECURITY-GATE 12). Before any apply read SECURITY-GATE 12.5.
Why first: removing IUSR/IIS_IUSRS from the tree would otherwise break PHP and static files.

## Step 2 — Talimi file ACLs
```powershell
.\Setup-Server.ps1                    # dry run: review accounts (kept/created), the ALLOWED storage link, owner count, the ACL backup plan and any previous attempt
.\Setup-Server.ps1 -Apply             # backup of DACLs + owners first, then the changes; stops on the first error
```
STOP before `-Apply`: `link NOT ALLOWED` (any reparse point other than `public\storage -> storage\app\public`), anonymous identity not the pool, an existing service account that is an Administrator.
STOP after an error: do not re-run blindly; recover with the rollback.
**If Step 2 stopped part-way** (`SETUP INCOMPLETE`, or an invalid backup such as the 2026-11-17 `alimi-Staging` failure): see SECURITY-GATE.md 11.11. Never touch `acl-backup\original`; just re-run `.\Setup-Server.ps1 -Apply` after fixing the cause: it RESUMES (`C:\Talimi-Admin\setup-state.json`), reuses a validated baseline or creates a separate validated `recovery-<time>` one, and reports complete only when all seven phases are done. Service-account passwords are never displayed; set the one you control with `Set-LocalUser`.
Rollback: `.\Restore-TalimiAcl.ps1` (dry run) then `.\Restore-TalimiAcl.ps1 -Apply` — restores owners first, then DACLs, then verifies every object against `C:\Talimi-Admin\acl-backup\original`; links are never written.

## Step 3 — verify before the IIS hardening
```powershell
.\Audit-Isolation.ps1 -OtherSitePaths '<cpa web.config>'      # read-only; the CPA Users-read exposure stays recorded as unresolved
.\Harden-TalimiPool.ps1                                          # preflight must exit 0: the pool cannot modify code
```
STOP if the preflight exits 3: it names the ACE that lets the pool modify code, the missing required permission, or a link-policy violation.

## Step 4 — Talimi pool hardening
```powershell
.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle      # manualGroupMembership=true; validates /up, /api/v1/plans, a safe static file, PHP identity
```
STOP (automatic revert) on any health, static-file or PHP-identity failure. Manual rollback: `.\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]` (restores the snapshot of that run, starts the Talimi pool, verifies health; exit 2 = CRITICAL, see SECURITY-GATE 12). Before any apply read SECURITY-GATE 12.5.
Then: `.\Audit-Isolation.ps1` and `node deploy\scripts\post-deploy-verify.mjs`.

## Step 5 — enable the pull deployer and do ONE manual staging deploy
1. Create the repository secrets/variable (G0.2), `C:\Talimi-Admin\allowed-actors.txt` (same logins), the token file (G0.3).
2. `Enable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'`
3. GitHub → Actions → **Staging Deploy** → Run workflow (branch `staging`, leave SHA blank).
STOP conditions: the guard job fails; the server reports `provenance:` (artifact digest/actor/run problem); the backend job times out; migration gate blocks; post-deploy verification reports a SHA mismatch.
Pause everything at any time: `Disable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'`.
Rollback of a bad release: GitHub → Actions → **Staging Rollback** (code only; never touches the database). The deployer keeps the previous 5 releases + `baseline`; uploads in `storage` and the `public\storage` link are never touched (verified).

## Never in this runbook
Production deployment (the workflow fails closed), queue/scheduler/Reverb activation (separate approval; tasks stay disabled), database restore or migration rollback, any change to CPA.

## Owner actions still required (summary)
G0.1 CPA decision · G0.2 GitHub plan, secrets, variable, collaborator audit · G0.3 server token · G0.4 mysqldump + restore test · G0.5 window · Vercel token with expiry · decision whether to rotate the CRM key found in history · running `Invoke-AdminValidation.ps1` on the VPS and sending the log.
