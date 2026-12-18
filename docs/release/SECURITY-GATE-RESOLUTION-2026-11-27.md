# Security gate resolution — 2026-11-27

Status: **READ-ONLY DIAGNOSTICS DONE, NO CHANGE MADE.** Nothing was committed, pushed or deployed; no GitHub, Vercel, server or CPA setting was
changed; CPA permissions and existing services were not touched. The only file edit is the **prepared** one-line C0 change in
`frontend/vercel.json` (working tree, uncommitted, section 1). Scope: blockers B1-B10, N1, N5 of `SECURITY-GATE.md` and
`STAGING-RELEASE-PLAN-2026-11-27.md`, plus two findings of this pass that change how B1/B2 are solved (N6, N7).
Every step below that changes something needs the named owner's written approval first. Do the steps in batch order.

## 0. What the read-only diagnostics showed (evidence, 2026-11-27)

| Source | Finding |
|---|---|
| `gh api repos/eazisol/talimi-code` | `private: false`, `visibility: public`. An unauthenticated `curl` of the repository and of `raw.githubusercontent.com/.../backend/.env.example` returns **HTTP 200**. `SECURITY-GATE.md` (2026-11-16) assumed a **private** repository |
| rulesets / branch protection | `staging` and `main`: **no ruleset, no branch protection** (404 "Branch not protected") |
| Actions settings | all actions allowed, SHA pinning not required, default token `read`, fork-PR approval policy `first_time_contributors` |
| Environment `staging` | exists since 2026-11-16 but has only a deployment-branch policy (`staging`); **no required reviewers**, `can_admins_bypass: true` |
| Secrets / variables | repository secrets `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID`, `VERCEL_TOKEN` (created 2026-11-19; **not** in the environment); variable `DEPLOY_ALLOWED_ACTORS=AhmadAkramDev`; **no** `PRODUCTION_ENABLED`, `QA_*`, `NOTIFY_*` |
| Collaborators | 4: `asadalvi` (admin), `aqkhan070` (admin), `AhmadAkramDev` (admin), `miyas-na` (read). No hooks, deploy keys, forks or self-hosted runners |
| GitHub security features | secret scanning, push protection and Dependabot alerts are **disabled** (free for public repositories) |
| History scan (values never printed) | `backend/.env.example` in the **first commit (2026-09-25)** carries a real-looking `TALIMI_EMAIL_API_KEY` (the WebXceed/CRM key); no longer in HEAD (0 matches in `origin/staging`) but still in the public history on `main` and `staging`. Other hits were placeholders/test constants |
| Vercel (CLI, read-only) | project `eazisols-projects/talimi-staging`, root `frontend/`, framework TanStack Start. Latest `staging` head `74825a0` has a **Vercel commit status `success`** and Production deployments 3 days old: the Git integration **is connected and does deploy**. A Preview deployment also exists |
| CI on `staging` head | check **`Dependency audit` = failure** (run 45405821353): the project's own `deploy/scripts/security-regression.mjs` reports `FAIL Vercel Git deployments are disabled in frontend/vercel.json` (1 failed, 110 passed) |
| Local, after the prepared C0 edit | `node deploy/scripts/security-regression.mjs` -> **all checks passed (111 passed)** |
| Workflows registered | `Checks`, `Staging Deploy` (only the registration stub is on `main`; the real files are on `staging`) |

Not measurable from this PC (it is not the VPS): B4, B5, B6, B7, B9, B10 — they need the server administrator's read-only output (Batch D/E).

## 1. Blocker table (priority order)

| # | Blocker | State today | Owner | Batch |
|---|---|---|---|---|
| **N1** | Vercel Git integration deploys `staging` pushes | **Confirmed live**; fix prepared locally; also the cause of the failing `Dependency audit` check (N7) | Vercel project admin + repo admin | A |
| **N6** (new) | Repository is **public**; real WebXceed key in history; no secret scanning; weak fork-PR policy; infrastructure docs are world-readable | Confirmed | Org owner | B |
| **B1** | No protection on `staging`/`main` | Confirmed; on a **public** repo, rulesets are available on the Free plan | Repo admin | C |
| **B2** | Vercel token/secrets exposed to any writer's workflow; environment has no reviewers | Confirmed | Repo admin + Vercel team owner | C |
| **B3** | Secrets/variable/allow-list set-up | Secrets + variable exist; server files unverified | Repo + server admin | C, E |
| **B9** | `IIS_IUSRS` Full control on the CPA folder | Unverified from here (server) | CPA owner | D |
| **B4** | CPA `web.config` readable by `BUILTIN\Users` | Unverified from here | CPA owner | D |
| **B10** | Talimi pool `identityType`/`manualGroupMembership` not measured | Needs read-only audit | Server admin | D |
| **B5** | Server set-up not applied | Not started | Server admin | E |
| **B6** | Artifact `digest` never seen | Needs the first plan-only run | Repo + server admin | F |
| **B7** | Pipeline, Windows scripts, Vercel prebuilt flow never executed | Needs dry run | All | F |
| **N5** | `Install-BackgroundServices.ps1 -Enable` also starts the Scheduler | Script behaviour confirmed by reading it | Server admin + owner | F |
| **B8** | Production infrastructure unspecified | **PASS as designed**: no `PRODUCTION_ENABLED` variable exists, `production-deploy.yml` fails closed | Owner | — (keep) |

---

## Batch A — Vercel deployment sequencing (N1, N7)

**Issue.** `frontend/vercel.json` has `git.deploymentEnabled.staging = true` (commit `95d6c23`, on `origin/staging`) and the Vercel GitHub app is connected. A push to `staging` starts an ungated Production build of the frontend before the backend, its 19 migrations and the manual gate. The project's own security regression already fails on it (N7), so the required check `Dependency audit` is red on the current head.
**Impact.** Frontend/back-end version skew on staging.talimi.co (new UI against old API), bypass of the migration-review gate, and a deploy that no allow-listed actor approved.
**Mandatory resolution.** (1) switch the integration off in the repository **and** in Vercel; (2) land that change **alone and first**; (3) release the frontend only through *Staging Deploy*.

**Step A1 — read-only inspection (done for the CLI part; repeat in the dashboard).**
```powershell
vercel project inspect talimi-staging --scope eazisols-projects      # done: root frontend/, TanStack Start
vercel ls talimi-staging --scope eazisols-projects                   # done: Production deployments by aqkhan070, 3 days old
```
Dashboard (Vercel > team *eazisols-projects* > talimi-staging > **Settings > Git**): note the connected repository (`eazisol/talimi-code`), the **Production Branch**, whether "Ignored Build Step" is set; **Settings > Environment Variables**: list names and the scopes of `VITE_API_BASE_URL`, `VITE_REVERB_*` (Production / Preview / Development) — a Preview build must not point at a real API; **Settings > Security**: note who may deploy.
*PASS:* a short written record of those four items attached to the release record.

**Step A2 — belt and braces in Vercel (owner approval: Vercel team owner).** Settings > Git > **Ignored Build Step** > *Run my Bash command*: `exit 0` (= always skip Git-triggered builds). Releases keep working because the workflow deploys with `vercel deploy --prebuilt` through the CLI, which does not use the Ignored Build Step. Also, if Preview builds are not wanted: Settings > Git > disable "Preview Deployments" for non-production branches, or keep them with **Preview-scoped** `VITE_API_BASE_URL` pointing at a non-production address.
*PASS:* push a throw-away branch and see **no** Production deployment and no Preview you did not allow.

**Step A3 — land C0 alone (owner approval: repo admin).** The change is already in the working tree: `"staging": true` -> `"staging": false` in `frontend/vercel.json` (the file then equals `{"staging": false, "main": false}`, exactly what the gate expects). Do not mix it with anything else:
```powershell
git checkout -b release/c0-vercel-git-off origin/staging
git add -p frontend/vercel.json        # stage ONLY this hunk; nothing else
git commit -m "ops: turn Vercel Git auto-deploy off for staging"
git push -u origin release/c0-vercel-git-off      # then open a pull request to staging
```
*PASS:* PR checks green (the `Dependency audit` check is now green because the security regression passes 111/111); after merge the Vercel deployments list shows **no new deployment** for the merge commit (`vercel ls talimi-staging --scope eazisols-projects` unchanged); `GET https://staging.talimi.co/version.json` still shows the previous SHA. If a deployment appears anyway, stop: A2 was not applied correctly.
*Rollback:* revert the one-line commit (frontend only; no data involved).

---

## Batch B — repository exposure first (N6), because it decides how B1/B2 are solved

**Issue.** The repository is **public** although the gate was written for a private one. World-readable: `docs/release/SECURITY-GATE.md`, `SERVER-SECURITY.md`, `ACTIVATION-RUNBOOK.md`, `deploy/windows/*` (Windows account names such as `svc-talimi-deploy`, folder layout `C:\Talimi-Staging`, the CPA path `C:\inetpub\wwwroot\NOA`, the deploy allow-list name), and a **real WebXceed key in the first commit**. Secret scanning and push protection are off; fork-PR approval is `first_time_contributors`.
**Impact.** Reconnaissance material for the exact server and application the gate is trying to protect (B9 becomes more dangerous when the folder name and writable-group fact are public), a leaked provider key, and a larger attack surface for workflow abuse.
**Mandatory resolution.** Rotate the key regardless; then the owner chooses **one** visibility option (below).

**Step B1 — rotate the leaked WebXceed key (owner approval: provider account owner).** In the WebXceed portal create a new key and revoke the old one (the value is in commit `40d7cba`; do not paste it anywhere). Enter the new key only in **Admin > Integrations > WebXceed** after the release (or the server `.env`), never in git/chat. Confirm the old key now fails by sending a test mail with it from a throw-away script *only if the provider offers a test endpoint*; otherwise the provider's "key revoked" status is the evidence.
*PASS:* provider shows the old key revoked; `php artisan talimi:test-email <test address>` (or the Admin > Integrations test) succeeds with the new key.

**Step B2 — decide visibility (owner approval: organisation owner).**

| Option | Effect | Cost / consequence |
|---|---|---|
| **B2-a (recommended): make private + GitHub Team** | removes the public exposure; rulesets, required reviewers and environment protection are available on Team for private repos | paid plan; the history still contains the key (rotated in B1) |
| B2-b: stay public on the Free plan | rulesets + environment reviewers + secret scanning + push protection are available **now** at no cost | every document and script stays world-readable; sanitise the three release/security docs first and accept that history cannot be unpublished |
| B2-c: private on Free | **no** rulesets/environment protection (verified 403 in the earlier gate run) | B1/B2 stay unsolvable; not acceptable |

Commands for B2-a (after approval; read the confirmation prompt):
```powershell
gh repo edit eazisol/talimi-code --visibility private --accept-visibility-change-consequences
# Organisation settings > Billing > upgrade to Team BEFORE this step if rulesets are needed immediately
```
*PASS (B2-a):* `curl -s -o NUL -w "%{http_code}" https://github.com/eazisol/talimi-code` returns **404** while logged out. *PASS (B2-b):* owner's written acceptance + the sanitised docs merged.

**Step B3 — turn on GitHub's scanners and tighten fork PRs (owner approval: repo admin; applies to both options, push protection needs a public repo or GitHub Advanced Security).**
```powershell
gh api -X PATCH repos/eazisol/talimi-code -f "security_and_analysis[secret_scanning][status]=enabled" -f "security_and_analysis[secret_scanning_push_protection][status]=enabled"
gh api -X PUT   repos/eazisol/talimi-code/vulnerability-alerts
gh api -X PUT   repos/eazisol/talimi-code/actions/permissions/fork-pr-contributor-approval -f approval_policy=all_outside_collaborators
gh api repos/eazisol/talimi-code/secret-scanning/alerts --jq '[.[]|{number,secret_type,state}]'   # read-only: review every alert, resolve as "revoked"
```
*PASS:* `gh api repos/eazisol/talimi-code --jq .security_and_analysis` shows `enabled`; fork-PR policy reads `all_outside_collaborators`; every secret-scanning alert is closed as revoked/false positive with a note.

---

## Batch C — GitHub release protection (B1, B2, B3)

**Issue.** Anyone with write access can push to `staging` (the branch that deploys), force-push it, or change a workflow that reads `VERCEL_TOKEN`. The `staging` environment protects nothing (no reviewers, admins may bypass) and the three Vercel secrets are repository-level, so **any** workflow run by any writer can read them. Three admins exist.
**Impact.** A single compromised or careless writer account can ship code to staging or exfiltrate a Vercel token that can touch **every** project in the Vercel team (Vercel tokens cannot be limited to one project).
**Mandatory resolution.** ruleset on `staging` and `main`; environment with required reviewers and the secrets moved into it; fewer admins; token rotated with an expiry. Requires B2-a or B2-b first (rulesets need a public repo or a paid plan).

**Step C1 — ruleset (owner approval: repo admin). Read first, then create.**
```powershell
gh api repos/eazisol/talimi-code/rulesets                                   # read-only: currently []
@'
{ "name": "protect-staging-and-main", "target": "branch", "enforcement": "active",
  "conditions": { "ref_name": { "include": ["refs/heads/staging", "refs/heads/main"], "exclude": [] } },
  "bypass_actors": [],
  "rules": [
    { "type": "deletion" }, { "type": "non_fast_forward" },
    { "type": "pull_request", "parameters": { "required_approving_review_count": 1, "dismiss_stale_reviews_on_push": true,
        "require_code_owner_review": false, "require_last_push_approval": true, "required_review_thread_resolution": true } },
    { "type": "required_status_checks", "parameters": { "strict_required_status_checks_policy": true, "required_status_checks": [
        { "context": "Frontend typecheck + build" }, { "context": "Backend tests (PHPUnit)" },
        { "context": "Dependency audit" }, { "context": "Detect migration changes" } ] } }
  ] }
'@ | gh api -X POST repos/eazisol/talimi-code/rulesets --input -
```
Do **Batch A3 before** this step: with the ruleset active, `Dependency audit` must be green for any PR, and it only is once C0 is in. The empty `bypass_actors` list means even admins go through a pull request with one review from a **different** person (`require_last_push_approval`); with only one active developer, name the second reviewer first (`asadalvi` or `aqkhan070`).
*PASS:* `gh api repos/eazisol/talimi-code/rulesets --jq '.[].name'` lists the ruleset; a direct `git push origin HEAD:staging` from an admin is **rejected**; a PR without review or with a red check cannot be merged; `git push --force` is rejected.

**Step C2 — environment with reviewers and the Vercel secrets inside it (owner approval: repo admin + Vercel team owner).**
```powershell
$a = gh api users/asadalvi --jq .id ; $b = gh api users/aqkhan070 --jq .id
@"
{ "wait_timer": 0, "prevent_self_review": true,
  "reviewers": [ {"type":"User","id":$a}, {"type":"User","id":$b} ],
  "deployment_branch_policy": { "protected_branches": false, "custom_branch_policies": true } }
"@ | gh api -X PUT repos/eazisol/talimi-code/environments/staging --input -
gh api repos/eazisol/talimi-code/environments/staging/deployment-branch-policies --jq '[.branch_policies[].name]'   # must stay ["staging"]
# 1) rotate in Vercel: Account Settings > Tokens > create a NEW token with an EXPIRY (created by a member of the team), revoke the old one
gh secret set VERCEL_TOKEN      --env staging     # paste the new token at the prompt
gh secret set VERCEL_ORG_ID     --env staging
gh secret set VERCEL_PROJECT_ID --env staging
gh secret delete VERCEL_TOKEN ; gh secret delete VERCEL_ORG_ID ; gh secret delete VERCEL_PROJECT_ID    # remove the repository-level copies
```
The workflows currently do **not** declare `environment: staging` (removed because protection was unavailable); the deploy jobs must get it back or they will not see the secrets. That is a small workflow change, for the release commit group 5, with its own approval: add `environment: staging` to the `frontend` job of `_deploy-staging.yml` (and the rollback workflow); keep the `guard` job unchanged.
*PASS:* `gh secret list` shows **no** repository `VERCEL_*`; `gh secret list --env staging` shows the three; a **plan_only** run waits for a reviewer's approval before the frontend job reads the token; the old Vercel token returns 401 (`curl -H "Authorization: Bearer <old>" https://api.vercel.com/v2/user`).

**Step C3 — people and allow-lists (B3; owner approval: org owner).**
```powershell
gh api "repos/eazisol/talimi-code/collaborators?affiliation=all" --jq '[.[]|{login,role:.role_name}]'   # read-only audit
gh api -X PUT repos/eazisol/talimi-code/collaborators/<login> -f permission=write                      # demote admins that do not need admin
gh variable set DEPLOY_ALLOWED_ACTORS --body "AhmadAkramDev,asadalvi"                                    # only people who may start a deploy
```
Server side (administrator): put the **same** logins in `C:\Talimi-Admin\allowed-actors.txt` and create the fine-grained token file `C:\Talimi-Admin\secrets\github-deploy.token` (Contents/Metadata/Actions read, Commit statuses read+write, this repository only, with an expiry; never in git or chat).
*PASS:* at most 1-2 admins; `DEPLOY_ALLOWED_ACTORS` equals `allowed-actors.txt`; a deploy started by a login not on the list is refused by the guard job (`provenance:` message).

---

## Batch D — Talimi isolation from the CPA application (B9, B4, B10) — read-only first

**Issue.** (B9) `BUILTIN\IIS_IUSRS` has **Full control** on `C:\inetpub\wwwroot\NOA`; IIS adds `IIS_IUSRS` to every app-pool worker token by default, so PHP running in `Talimi-Staging` can probably **modify CPA code and configuration**. (B4) CPA's `web.config` grants `BUILTIN\Users` read, which every Talimi identity holds, so Talimi PHP can read CPA secrets (SQL Server connection strings, API keys). (B10) the real `Talimi-Staging` `identityType`/`manualGroupMembership` have not been measured.
**Impact.** Any bug that gives an attacker code execution or file access inside Talimi (user uploads, AI/file processing, a vulnerable dependency, a bad commit) becomes **write access to a production tax application and its credentials**. This is the critical blocker; it overrides every other item.
**Mandatory resolution.** exactly one of (a) CPA owner fixes the ACLs, (b) Talimi moves to its own VM, (c) a signed written acceptance of the exposure by both owners (not recommended). **This project must not change CPA permissions.**

**Step D1 — read-only diagnostics (server administrator, elevated PowerShell on the VPS; changes nothing).**
```powershell
cd <repo>\deploy\windows
.\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config' -OtherPools '<cpa pool name>'    # exit 0 none / 1 read / 2 write
icacls C:\inetpub\wwwroot\NOA                                 # read-only listing; save the output
icacls C:\inetpub\wwwroot\NOA\web.config
Get-LocalGroupMember IIS_IUSRS | Format-Table Name, ObjectClass
& "$env:windir\system32\inetsrv\appcmd.exe" list apppool "Talimi-Staging" /text:processModel.identityType
& "$env:windir\system32\inetsrv\appcmd.exe" list apppool "Talimi-Staging" /text:processModel.manualGroupMembership
.\Invoke-AdminValidation.ps1 -InstallPortableNode            # Step V of the activation runbook: read-only validation
```
*PASS for D1 (information only):* the outputs are attached to the approval request. Expected today: Audit exit 2 (write exposure) and `IIS_IUSRS` Full control — recorded as the baseline.

**Step D2 — owner decision (CPA owner + Talimi owner, written).** Record which of (a)/(b)/(c) applies and who executes. Recommendation: **(b) a separate VM/host for Talimi staging**; if the host cannot be separated, **(a)**. Option (c) leaves B9 open and the gate stays NO-GO unless both owners sign a named-risk acceptance.

**Step D3 — execution of the chosen option (the CPA owner or infrastructure owner, never this project).**
* (a) CPA owner follows `SECURITY-GATE.md` 6.4 exactly: identify the CPA pool identity, `icacls ... /save` backup to an owner-controlled folder, **add** the CPA pool identity with only the rights CPA needs, test CPA, **only then** remove `BUILTIN\IIS_IUSRS` and `BUILTIN\Users` from that path (`icacls C:\inetpub\wwwroot\NOA /remove "BUILTIN\IIS_IUSRS"`), restrict `web.config`/secret files, smoke-test CPA, keep the saved ACL file as the rollback.
* (b) provision the new VM, then Batch E on it; this host stays CPA-only.
*PASS:* re-run D1: `Audit-Isolation.ps1` exit **0** for **every** Talimi identity on **every** CPA path (no READ, no WRITE); CPA smoke test passes; a written approval from the CPA owner is stored with the release record. For (b): the CPA path does not exist on the Talimi host (`Test-Path C:\inetpub\wwwroot\NOA` is False).

---

## Batch E — remaining Windows VPS configuration (B5, B10 measured values, B3 server files)

**Issue.** None of the server hardening has been applied: 41 of 50 objects under Talimi were writable through inherited `BUILTIN\Users` in the real preflight, the pool still uses default group membership, and `Pull-Deploy`, the service accounts and the allow-list/token files do not exist.
**Impact.** A compromised pool identity can modify the application code, the deployer's inputs and logs; the deployer cannot trust its own files.
**Mandatory resolution.** apply the documented sequence once D3 passed, each step behind its own preflight and automatic rollback.

**Step E1 — offline tests and dry runs (no change).**
```powershell
cd <repo>\deploy\windows
.\Test-AclRollback.ps1 ; .\Harden-TalimiPool.ps1 -SelfTest        # offline, temp folders only
.\Setup-Server.ps1                                                # DRY RUN: accounts kept/created, links, owner count, icacls list
.\Harden-TalimiPool.ps1 -AnonymousOnly                            # preflight (read-only)
```
*PASS:* all exit 0 (or the documented expected preflight exit 3 with the printed ACE list); the dry-run output reviewed and signed off by the server owner.

**Step E2 — apply in the documented order (server owner approval per step; quiet window; only Talimi objects change).**
```powershell
.\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle   # 1: IUSR -> pool identity (health + static file + php owner validated, auto-rollback)
.\Setup-Server.ps1 -Apply                                          # 2: DACL+owner backup first, then ACL fixes (RESUMES if interrupted)
.\Audit-Isolation.ps1                                              # read-only
.\Harden-TalimiPool.ps1                                            # preflight must exit 0
.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle                  # 3: manualGroupMembership = true
# rollbacks: Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle   |   Restore-TalimiAcl.ps1 -Apply
```
*PASS:* after each step `https://api-staging.talimi.co/up` returns 200 and `/api/v1/plans` returns data; `Audit-Isolation.ps1` exit 0; `Harden-TalimiPool.ps1` preflight exit 0; the pool can **not** modify `backend\app` (no WRITE for the pool identity); `C:\Talimi-Staging\acl-backup\original` exists and is never touched.

**Step E3 — deployer prerequisites.** Install `mysqldump.exe`; do one restore drill (`docs/release/RESTORE-DRILL.md`, `Invoke-RestoreDrill.ps1`) into a scratch database; add `open_basedir` (`C:\Talimi-Staging;<php temp>`) and `disable_functions` for process execution in the **Talimi** PHP handler only (`IIS-PHP-TEMP.md`); create `allowed-actors.txt` and the token file (C3).
*PASS:* the restore drill finishes with "Dump completed" and a restorable scratch database; `php -i | findstr open_basedir` for the Talimi handler shows the limited path; the pool still serves `/up`.

---

## Batch F — first dry run (B6, B7), background services (N5), production stays closed (B8)

**Issue.** (B6) the pull deployer accepts an artifact only if GitHub reports its `digest`; this has never been observed. (B7) the workflows, the Windows scripts and the Vercel prebuilt flow have never run end to end. (N5) `Install-BackgroundServices.ps1 -Enable` starts **every** task under `\Talimi\` including the Scheduler.
**Impact.** An unproven pipeline can fail half-way (B6/B7); enabling the Scheduler contradicts the owner's rule and starts reminder/health jobs nobody approved (N5).
**Mandatory resolution.** enable the poller only after Batches A-E; run **plan-only** first; enable the Queue-Worker alone and by hand.

**Step F1 — enable the poller and run a plan-only deploy (owner approval; Batches A-E all PASS).**
```powershell
Enable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'          # pause any time: Disable-ScheduledTask ...
gh workflow run staging-deploy.yml --ref staging -f plan_only=true         # first release also: -f bootstrap_baseline_sha=<sha from FIRST-RELEASE-BOOTSTRAP.md>
gh run watch                                                               # then read the "Migration review" summary
```
*PASS:* the run is green; the summary lists **exactly** the 19 files of the release (or the count since the verified baseline) with `Destructive operations found = false`; the guard job accepted the actor; the server log `C:\Talimi-Staging\deploy-logs\pull-deploy.log` shows the artifact was found and the digest accepted (B6). **Nothing was deployed** (plan only). Reviewer approval for the `staging` environment was requested (C2).

**Step F2 — prove the Vercel prebuilt flow without releasing the SPA.** The first real deploy (not part of this batch) runs `vercel pull/build/deploy --prebuilt`; to prove B7 earlier, run the same commands locally against a **Preview** target only (`vercel deploy --prebuilt` without `--prod` after `vercel build`), with Preview-scoped environment variables (A1). *PASS:* the Preview URL serves the build, `/version.json` carries the commit, and `staging.talimi.co` is unchanged.

**Step F3 — background services (N5; separate owner approval; Scheduler stays OFF).**
```powershell
cd <repo>\deploy\windows
.\Install-BackgroundServices.ps1 -WorkerPassword (Read-Host -AsSecureString)      # NO -Enable: registers the tasks disabled
Get-ScheduledTask -TaskPath '\Talimi\' | Select-Object TaskName, State           # expect everything Disabled
Start-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Queue-Worker'                # only the worker, by hand
Get-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Scheduler' | Select-Object State
```
Create `C:\Talimi-Staging\services.enabled` only if the deployer should `queue:restart` after each release. Dispatch one test job first and read `C:\Talimi-Staging\logs\queue.log`.
*PASS:* `Queue-Worker` is Running/Ready, **`Scheduler` is Disabled**, a test job completes, and `schedule:run` has not been invoked (`C:\Talimi-Staging\logs` shows no scheduler lines). Recommended code change (not built): a `-QueueOnly` switch so `-Enable` cannot start the Scheduler.

**B8 — production stays closed.** *PASS today (read-only evidence):* `gh variable list` shows no `PRODUCTION_ENABLED`; `production-deploy.yml` fails closed and requires a `staging-*` tag. Keep it that way: production needs its own project, domain, server, database and credentials, which do not exist.

---

## 2. Gate decision after each batch

| After batch | Gate state |
|---|---|
| A | N1/N7 closed; frontend can no longer deploy by a push |
| B | N6 closed (key rotated, visibility decided, scanners on) |
| C | B1, B2, B3 closed |
| D | B9, B4, B10 closed (the critical blocker) |
| E | B5 closed |
| F | B6, B7, N5 closed; B8 unchanged |
| **All** | **GO for one controlled staging deployment** per `STAGING-RELEASE-PLAN-2026-11-27.md` section 11 (plan-only first). Production remains out of scope |

The MySQL verification is complete and is **not** a blocker any more (`audit/remediation/mysql-verification-2026-11-27.md`).
