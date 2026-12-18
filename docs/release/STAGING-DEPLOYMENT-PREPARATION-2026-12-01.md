# Staging deployment preparation, 1 December 2026 (FOR OWNER REVIEW — NOTHING HERE HAS BEEN RUN)

Status: **PREPARED. Nothing was committed, pushed, deployed, migrated or activated.** No CPA, production, Scheduler, WhatsApp or payment change.

## Addendum 2026-12-02 — Admin Integrations UX only (owner-approved final)
- **Commit:** one local consolidated UX commit (group 21) covering compact Admin Integrations UX + purpose-specific provider console labels. **Owner pushes and deploys manually**; this document does not authorize push/deploy from an agent.
- **Backend required: yes** (ProviderGuides/`console_label`, MessageCatalog AR/HE, StatusResolver next-action, SMTP/WebXceed wording). **Frontend required: yes** (compact IntegrationPanel/GuidePanel/SchemaForm/FunctionalTests + i18n). **Order: backend first, then frontend.**
- **New migrations for this delta: 0.** Existing encrypted integration credentials/versions are untouched. **New env / Vercel keys: none.** Do not activate any integration as part of this deploy.
- **If staging has not yet applied the 10 additive migrations of §3,** use the existing `Deploy-Backend.ps1` + approved-migrations file for those 10 when deploying the larger release; the UX commit alone still needs **no** migrate step.
- Evidence: `audit/remediation/integrations-ux-2026-12-02/UX-VERIFICATION.md` and focused results in `TALIMI_PROJECT_PROGRESS.md` (no full regression for this delta).
Revision 2 (owner decisions of 2026-12-01 applied): `/audit` blanket ignore removed (sanitized-only policy, §4b), QA mailbox moved to the environment (`LIVE_QA_MAILBOX`), 16 scratch scripts excluded, two-commit plan with Vercel verification before any push (§6.1), **manual backend deployment through `C:\Talimi-Admin\Deploy-Backend.ps1` only** (§6.2). The GitHub deployment workflow and a raw `php artisan migrate` are **not** used anywhere in this plan.
No regression was re-run; the evidence used is `audit/remediation/regression-2026-12-01/` and was **not independently re-verified here**.

## 0. Read-only facts verified (2026-12-01)

| Check | Result |
|---|---|
| Local branch / HEAD | `staging` @ `e3a071c` = `origin/staging`: plain fast-forward push |
| `frontend/vercel.json` | `git.deploymentEnabled.staging=false`, `main=false` in the working tree (HEAD still has `true`); `deploy/scripts/security-regression.mjs` → 111/111 |
| Vercel project `talimi-staging` (read-only API) | project-level `gitProviderOptions.createDeployments = "disabled"` → **automatic Git deployments are disabled at project level, independent of `vercel.json`** |
| Current production deployment (frontend rollback baseline) | `talimi-staging-32797ynfx-eazisols-projects.vercel.app` |
| GitHub repo `eazisol/talimi-code` | private, Free plan: branch protection/rulesets unavailable (403) |
| Staging API | `/up` 200, `/api/v1/plans` 200, `https://staging.talimi.co` 200 |
| Reverb / IIS ARR | `wss://api-staging.talimi.co/app/<fake key>` → 101 + `X-Powered-By: Laravel Reverb` + `ARR/3.0`. **Already configured; nothing to configure, install or restart** |

## 1. Release contents
Original 68 in-scope requirements + four modules + client QA fixes + integration configuration / functional testing center (`FINAL-RELEASE-READINESS-2026-12-01.md`). 33 QA “new scope” rows, payments (#64), Scheduler, WhatsApp activation and production stay OFF/HOLD.

## 2. Commit groups (20) and the inventory
`COMMIT-GROUPS-2026-11-30.md` has 20 groups. `COMMIT-GROUPS-2026-12-01-FILES.csv` maps **every** changed file (including the committable `audit/` files) to its group(s); `EXCLUDE` rows are never committed. Files carrying hunks of several groups (`4/12`, `6/10`, `11/15`, `8/13/20`) cannot be split without `git add -p`; only the final HEAD was tested, so the release is **one tested commit** (§6.1).

## 3. Migrations: the 10 approved candidates (92 files in total, 82 at `e3a071c`)
Filename order = run order. Additive only (new tables / nullable columns); verified on disposable MySQL 8.4: 82 → +10 → data kept → `rollback --step=10` → re-apply (`mysql-upgrade.log`: PASS).

```
2026_11_30_100000_create_student_ratings_table
2026_11_30_100100_create_platform_feedback_table
2026_11_30_100200_create_assistant_suggestion_feedback_table
2026_11_30_100300_create_commission_settings_table
2026_11_30_100400_create_assistant_recommendation_preferences
2026_12_01_100000_create_chat_message_packages
2026_12_01_100100_add_frequency_to_assistant_recommendation_preferences
2026_12_01_100200_create_admin_audit_logs_table
2026_12_01_100300_add_suspension_details_to_users
2026_12_01_100400_create_contact_messages_table
```
This exact list (one name per line, no extension) is the **approved-migrations file** read by `MigrationGate.ps1`: every migration that `migrate:status` reports as Pending must be in it, otherwise the deploy stops before backup, maintenance mode or any schema change.

## 3b. Environment variables
**Required new: none** (all have safe defaults; names documented as comments in `backend/.env.example`; values stay on the host): `TALIMI_CONTACT_TO` (empty = messages only stored), `GEMINI_INTERACTIVE_TIMEOUT` (50), `COMMISSION_*` (placeholders; admin screen is the control), `CHAT_PACKAGE_COUNTING_RULE` (empty), `CHAT_PACKAGE_PAYMENT_CONFIRMATION_ENABLED=false`, `ASSISTANT_SENSITIVE_FILTERS_ENABLED=false`, `ASSISTANT_WELLBEING_ENABLED=false`.
Must already exist on the host (names only; never print values): `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL`, `FRONTEND_URL`, `DB_*`, `INTEGRATIONS_ENCRYPTION_KEYS/CURRENT`, `ADMIN_SEED_EMAIL`, `BROADCAST_CONNECTION=reverb`, `REVERB_*`, `REVERB_ALLOWED_ORIGINS=https://staging.talimi.co`. Vercel project (already stored): `VITE_API_BASE_URL`, `VITE_REVERB_*`.
Local QA scripts only (`e2e/live`): `LIVE_QA_MAILBOX` (optional, authorised QA mailbox; plus-addressing). Unset = non-routable `qa+<tag>@example.invalid`, e-mail checks stay BLOCKED. It is never committed.
CORS now allows `X-Talimi-Lang`: **backend before frontend**.

## 4. What must NOT be committed
* Ignored and absent from `git status`: `backend/.env`, `frontend/.env` (local **dummy** `VITE_REVERB_*`), `frontend/.env.local`, `e2e/artifacts/`, `e2e/live/.work/`, `*.sqlite`, `*.log`.
* Secret scan: no real secret (only the fake `GOCSPX-secret-0123456789` test value).
* **16 scratch scripts excluded** and listed in `e2e/live/.gitignore`: `q.mjs`, `q[0-9].mjs`, `recheck*.mjs`, `only-ask.mjs`, `record*.mjs`.
* QA mailbox: removed from executable scripts (`lib.mjs` `qaMail()`, `s01-infra-auth.mjs`, `s08-misc.mjs`, `build-matrix.py` use `LIVE_QA_MAILBOX`). Historical committed reports are unchanged; the three new trackers use “the QA mailbox”.
* CRLF warnings are harmless; do not normalise.

## 4b. `audit/` commit policy (blanket `/audit` ignore removed)
Committed: sanitized trackers and summary reports only (`audit/remediation/**/*.md|csv`, the 114/70 reconciliation, four-modules tracker, out-of-scope tracker, regression summaries, `SUMMARY.md`). Ignored by explicit rules in `.gitignore`: `audit/**/screens/`, `audit/**/*-terminal.txt`, `audit/**/SUMMARY-PARTIAL.txt`, `audit/**/results.json`, `audit/**/*.sqlite`, `audit/remediation/live-acceptance-2026-11-27/`, `feature-status-2026-11-30-live.csv`, `integration-management-live-2026-11-30.csv`. Historical files already tracked stay untouched. Before `git add`, run `git status --short audit` and read the list; any raw log, screenshot or file naming a credential/mailbox is left out.

## 5. Frontend / Vercel
Two independent protections against an automatic build: (1) `vercel.json` `deploymentEnabled.staging=false`, `main=false`; (2) project setting `createDeployments=disabled` (verified, §0). **Do not rely on the first commit alone**; verify before every push (§6.1 step 0). The frontend is deployed manually (§6.4) from a clean clone of the release commit, never from the development folder (it holds the dummy-Reverb `frontend/.env` and a stale `frontend/.vercel/output`).

## 6. Exact commands (run only after the owner approves each step)

### 6.0 Server reality check (VPS, elevated PowerShell, read-only)
```powershell
Get-Content C:\Talimi-Staging\releases\current.json                           # last verified release (sha, dir)
Get-ScheduledTask -TaskPath '\Talimi\' | Select TaskName, State | Sort TaskName # SNAPSHOT: save this output
Test-Path C:\Talimi-Staging\services.enabled                                  # present -> deploy restarts queue + reverb workers itself
Get-ChildItem C:\Talimi-Staging\backups | Sort LastWriteTime -Desc | Select -First 3
```
Service state rules (before = after, compare the two snapshots):
* **Queue Worker: keeps its existing running state.** If it runs, it keeps running (`Deploy-Backend.ps1` only issues `queue:restart` when `services.enabled` exists, so workers reload the new code). If it is stopped, it stays stopped. Do not start, stop, enable or disable it.
* **Reverb and IIS ARR: already configured**; no change (`reverb:restart` is issued by the script only when `services.enabled` exists, `-AllowFail`).
* **Scheduler: stays Disabled.** Never enabled by this release.
* No `deploy/windows/*.ps1` is changed by this release, so `C:\Talimi-Admin` needs no update. Confirm `Deploy-Backend.ps1`, `MigrationGate.ps1`, `RestoreDrill.ps1` exist there.

### 6.1 Two commits and the push (development PC)
```powershell
Set-Location "C:\Eazisols\Talimi Ai Learning"
git status -sb ; git fetch origin ; git rev-parse --short HEAD origin/staging      # both e3a071c
```
**Step 0 — verify automatic deployment is disabled BEFORE pushing anything** (read-only; token via `vercel login`, never printed):
```powershell
$env:MSYS_NO_PATHCONV = "1"
vercel api /v9/projects/prj_o8VMEIL8l227xffVisQv2lrPIuQR?teamId=team_D6KMYEzxuWzeaQCLBXkJL2o5 --raw | node -e "const p=JSON.parse(require('fs').readFileSync(0,'utf8'));console.log(JSON.stringify(p.gitProviderOptions))"   # must show createDeployments:"disabled"
vercel ls talimi-staging --scope eazisols-projects | Select -First 6               # remember the newest entry (baseline)
```
Stop if `createDeployments` is not `disabled`; fix it in Vercel > Project > Settings > Git (owner action) first.

**Commit 1 — Vercel security configuration only:**
```powershell
git add frontend/vercel.json
git diff --cached --stat                                                           # exactly 1 file
git commit -m "chore: disable Vercel Git deployments for staging and main" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
git show HEAD:frontend/vercel.json | Select-String 'staging|main'                  # both false
```
**Commit 2 — the consolidated tested release:**
```powershell
$files = Import-Csv docs\release\COMMIT-GROUPS-2026-12-01-FILES.csv | Where-Object { $_.group -ne 'EXCLUDE' -and $_.file -ne 'frontend/vercel.json' } | ForEach-Object { $_.file }
git add -- $files
git status --short | Select-String 'e2e/live/(q\d?|recheck|only-ask|record)|\.env$|\.sqlite|-terminal\.txt|/screens/'   # must print NOTHING
git diff --cached --name-only | Measure-Object | Select Count                     # compare with the CSV (non-EXCLUDE rows)
git commit -m "release: client QA fixes, modules 1-4 decisions, integration configuration and functional testing center" -m "10 additive migrations (2026_11_30_100000..2026_12_01_100400). See docs/release/STAGING-DEPLOYMENT-PREPARATION-2026-12-01.md." -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```
**Push (one push carries both commits; owner approval required):**
```powershell
git push origin staging
Start-Sleep 90 ; vercel ls talimi-staging --scope eazisols-projects | Select -First 6   # newest entry must be the SAME as the baseline: no new deployment
gh api repos/eazisol/talimi-code/commits/<release sha>/statuses --jq '.[].context'      # no "Vercel" status
```
If a Vercel deployment did appear, cancel it in the dashboard and report; do not deploy anything further. Never force-push, rebase or amend pushed commits. The GitHub `Checks` workflow may run on push; it only tests, it does not deploy. **The `Staging Deploy` workflow is not used and not triggered.**

### 6.2 Backend: release package (clean checkout of the release commit, development PC)
```powershell
$sha = (git rev-parse HEAD).Trim()                                   # 40 hex = release commit (commit 2)
$work = "C:\Eazisols\release-build\$sha" ; New-Item -ItemType Directory -Force $work | Out-Null
git archive $sha backend | tar -x -C $work                           # tracked files only; no .env, no dummy config
Set-Location "$work\backend"
composer install --no-dev --prefer-dist --optimize-autoloader --no-scripts --no-interaction
# package tree: the zip ROOT is the backend folder content (artisan, vendor\autoload.php, bootstrap\app.php, public\index.php)
$pkg = "$work\pkg" ; New-Item -ItemType Directory -Force $pkg | Out-Null
robocopy "$work\backend" $pkg /E /XD tests storage\logs node_modules .git /XF .env .env.* phpunit.xml *.sqlite /NFL /NDL /NJH /NJS /NP | Out-Null
New-Item -ItemType Directory -Force "$pkg\storage\framework\cache","$pkg\storage\framework\sessions","$pkg\storage\framework\views","$pkg\storage\logs","$pkg\bootstrap\cache" | Out-Null
# deterministic zip with forward-slash entry names
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
$zip = "$work\backend-$sha.zip" ; if (Test-Path $zip) { Remove-Item $zip }
$za = [IO.Compression.ZipFile]::Open($zip, 'Create')
Get-ChildItem $pkg -Recurse -File | Sort-Object FullName | ForEach-Object { $rel = $_.FullName.Substring($pkg.Length + 1).Replace('\','/'); [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($za, $_.FullName, $rel, 'Optimal') }
$za.Dispose()
(Get-FileHash $zip -Algorithm SHA256).Hash                             # record in the progress file and send with the zip
# approved migrations list (exactly the 10 names of §3)
$names = Get-ChildItem "C:\Eazisols\Talimi Ai Learning\backend\database\migrations" -Filter '2026_11_30_100*.php' | ForEach-Object BaseName
$names += Get-ChildItem "C:\Eazisols\Talimi Ai Learning\backend\database\migrations" -Filter '2026_12_01_100*.php' | ForEach-Object BaseName
$names | Set-Content "$work\approved-migrations.txt" -Encoding ascii ; $names.Count                 # must print 10
```
Check before copying: the zip must contain `artisan`, `vendor/autoload.php`, `bootstrap/app.php`, `public/index.php`, must not contain `.env`, and has the 10 new migration files. The server never runs composer or git for this route.
Copy `backend-<sha>.zip`, `approved-migrations.txt` and the SHA-256 value to the server (RDP drive/clipboard or the owner's usual secure channel) into `C:\Talimi-Staging\incoming\` (create it; not inside the web root). On the server recompute `Get-FileHash` and compare.

### 6.3 Backup and read-only pre-check (VPS, elevated PowerShell)
`Deploy-Backend.ps1` itself takes the **migration backup** (mysqldump `--single-transaction --routines --triggers` into `C:\Talimi-Staging\backups\pre-<sha7>-<stamp>.sql`, must end with “Dump completed”, verified by `Assert-MigrationBackup`) **before maintenance mode and before any schema change**; it aborts if the dump is missing/small/incomplete. Additionally, before running it:
```powershell
& C:\Talimi-Admin\Get-StagingMigrationEvidence.ps1          # read-only: lists ran migrations; expect 82 ran, 0 of the 10 present
Copy-Item C:\Talimi-Staging\source\backend\.env C:\Talimi-Staging\backups\env-pre-<sha7>.bak     # restricted folder; never printed or committed
```
Optionally keep a copy of the newest `pre-*.sql` outside the server after the deploy.

### 6.4 Backend deployment (the previously successful manual procedure)
```powershell
$sha = "<40-hex release commit>"
Get-ScheduledTask -TaskPath '\Talimi\' | Select TaskName, State | Sort TaskName > C:\Talimi-Staging\incoming\tasks-before.txt
& C:\Talimi-Admin\Deploy-Backend.ps1 -Sha $sha -ReleaseZip C:\Talimi-Staging\incoming\backend-$sha.zip -ApprovedMigrationsFile C:\Talimi-Staging\incoming\approved-migrations.txt
# the last output line must be: DEPLOY_RESULT=SUCCESS;PREVIOUS=<previous sha>
Get-ChildItem C:\Talimi-Staging\deploy-logs | Sort LastWriteTime -Desc | Select -First 1 | Get-Content -Tail 40
Get-ScheduledTask -TaskPath '\Talimi\' | Select TaskName, State | Sort TaskName > C:\Talimi-Staging\incoming\tasks-after.txt
Compare-Object (Get-Content C:\Talimi-Staging\incoming\tasks-before.txt) (Get-Content C:\Talimi-Staging\incoming\tasks-after.txt)   # no difference expected (Queue Worker unchanged, Scheduler still Disabled)
```
Do not pass `-SkipMigrations` here. Do not run `php artisan migrate` by hand. If the gate refuses (a pending migration outside the list, or an unreadable status), **stop and report**; do not work around it. The script recycles only the `Talimi-Staging` pool through the `\Talimi\Recycle-Staging-Pool` task and never touches CPA.

### 6.4b Frontend (after the backend is verified; owner's Vercel token, typed by the owner, never saved/printed)
Run from a **clean clone of the release commit**. `frontend/.vercel/output` from earlier development builds must not exist there (a fresh clone has none).
```powershell
$sha = "<release commit sha>"
git clone --quiet https://github.com/eazisol/talimi-code.git C:\Eazisols\release-build\fe ; Set-Location C:\Eazisols\release-build\fe ; git checkout --detach $sha
Set-Location frontend ; npm ci ; npm install --global vercel@59.11.2
$sec = Read-Host "Vercel token" -AsSecureString ; $env:VERCEL_TOKEN = [System.Net.NetworkCredential]::new("", $sec).Password
$env:VERCEL_ORG_ID = "team_D6KMYEzxuWzeaQCLBXkJL2o5" ; $env:VERCEL_PROJECT_ID = "prj_o8VMEIL8l227xffVisQv2lrPIuQR"
vercel pull --yes --environment=production ; vercel build --prod ; vercel deploy --prebuilt --prod --meta talimiSha=$sha
```
Confirm `staging.talimi.co` is aliased to the new deployment and the bundle references `api-staging.talimi.co` (not `127.0.0.1`).

### 6.5 Post-deployment verification
```powershell
$env:EXPECT_SHA = "<release sha>" ; node deploy/scripts/post-deploy-verify.mjs
node e2e/live/s05-realtime.mjs                                      # real staging Reverb (opt-in, uses the QA account)
```
VPS: `php artisan migrate:status` shows the 10 `Ran`, 0 pending; `Get-Content C:\Talimi-Staging\source\backend\public\version.json` = release sha; `php artisan realtime:check`.
Outside: `curl -s https://api-staging.talimi.co/version.json`; CORS preflight with `Access-Control-Request-Headers: x-talimi-lang,authorization`; `POST /api/v1/contact` with `{}` → 422.
Still OFF afterwards (check only): Scheduler Disabled, WhatsApp integration disabled, payments checkout 503. Then the live acceptance list (`FINAL-RELEASE-READINESS-2026-12-01.md` §6); mocked tests never count as live.

### 6.6 Data-preserving rollback
1. **Code (files only):** re-run the same script with the **previous** release zip and `-SkipMigrations`: `& C:\Talimi-Admin\Deploy-Backend.ps1 -Sha <previous sha> -ReleaseZip <previous zip, from C:\Talimi-Staging\releases\backend-<previous sha>> -SkipMigrations`. (The script also restores the previous files automatically if the new deploy fails after the switch: `DEPLOY_RESULT=FAILED_RESTORED_PREVIOUS_CODE`.) Frontend: promote the previous Vercel deployment `talimi-staging-32797ynfx-eazisols-projects.vercel.app`.
2. **Database: never rolled back automatically and no raw database commands are prepared here.** The 10 migrations are additive and the previous code ignores them. Restoring the pre-deploy dump would lose data written since the backup; do that only if corruption is proven, by a separate owner decision using the documented restore drill (`RestoreDrill.ps1`, `docs/release/`), not as part of this deployment.

## 7. Reverb and IIS ARR
Already configured and verified from outside (§0). Do not reinstall, edit or restart. The admin Reverb test needs the new frontend with the real `VITE_REVERB_*` (already in Vercel) and a browser.

## 8. Outstanding security requirements (production verdict stays **NO-GO**; the staging release needs the owner's explicit acceptance of these)
| Item | State |
|---|---|
| N1 Vercel Git deploy on `staging` | closed in the working tree and at project level; **origin** closed only after commit 1 is pushed; verify per §6.1 |
| B1/B2 branch protection / environment reviewers | unavailable on the GitHub Free plan (403); plan upgrade or written risk acceptance is the owner's decision |
| N6 real WebXceed key in the first-commit history | **rotate/revoke the key** (open gate item) |
| B4/B9/B10 CPA ACL exposure (`BUILTIN\Users` read, `IIS_IUSRS` write), pool identity | server-side, not measurable here; CPA owner/server admin; this release does not touch CPA |
| B5–B7 server set-up (poller, deploy account, allowed actors, read-only token) | not verified from here; not needed by the manual route except `C:\Talimi-Admin` scripts, the `\Talimi\Recycle-Staging-Pool` task, mysqldump and `php83` |
| Green API token pasted in chat | must be rotated before any WhatsApp activation (not part of this release) |
| Regression evidence | produced by another session; not independently re-verified here |
| Production | stays disabled; no separate project/DB/credentials |

## 9. Owner approval checklist
1. Review the staged file list (CSV, §4b audit list) and the two-commit plan; approve commit 1 and commit 2.
2. Approve the push after the §6.1 step-0 Vercel verification printed `createDeployments:"disabled"`.
3. Approve building the package, copying it to the server and running `Deploy-Backend.ps1` with the 10-name approved list.
4. Confirm the owner types the Vercel token for the manual frontend deploy.
5. Acknowledge the §8 items for a staging-only release.
6. Confirm: no Scheduler, WhatsApp, payment, CPA or production action; Queue Worker/Reverb/ARR keep their state.

## 10. Corrections made
* Dates: every “2026-12-02” label corrected to 2026-12-01 (files renamed).
* Readiness report: groups 1–20, sections 1–14, Reverb verified present.
* Deployment package §7 (“five migrations”) marked historical; this file and package §15 are authoritative.
* This revision: GitHub workflow route and raw-`migrate` fallback **removed**; Queue Worker wording corrected (keeps existing state, not “Disabled”); Scheduler Disabled; Reverb/ARR already configured; QA mailbox and scratch-script handling; `audit/` policy.
