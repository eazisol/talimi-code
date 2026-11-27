# Final security gate (staging CI/CD)

> **UPDATE 2026-11-27 (read-only re-check):** the repository is now **public** (it was private when this gate was written): rulesets, branch protection and environment reviewers are therefore available on the Free plan, but every document here and in `deploy/` is world-readable and the first commit carries a real WebXceed key (rotate it). The Vercel Git integration for `staging` is **confirmed live** (commit status `Vercel: success`, Production deployments) and the project's own `security-regression.mjs` fails on it, which turns the `Dependency audit` check red on the current head; the one-line fix is prepared in the working tree. Verdict is still **NO-GO**. Exact steps, owners and PASS criteria for B1-B10, N1 and N5: `SECURITY-GATE-RESOLUTION-2026-11-27.md`. MySQL verification is complete and no longer a blocker.

Status: **NOT approved to install, activate or deploy. Critical blocker: CPA isolation (section 6).** Nothing has been pushed, deployed, installed or enabled; no Windows ACL or CPA change was made. Checked 2026-11-16 against the live repository settings (read-only `gh api` calls) and GitHub's published documentation.

## 1. GitHub Free private-repository limits (verified)

Repository: `eazisol/talimi-code` (organisation-owned, **private**). It was `aqkhan070/talimi-code` earlier; every reference is now `eazisol/talimi-code`.

| Feature | Evidence | Consequence |
|---|---|---|
| Branch protection / rulesets | `GET /repos/eazisol/talimi-code/rulesets` returned **403 "Upgrade to GitHub Pro or make this repository public"**; branch `staging` reports `protected:false` | No required reviews, no required status checks, no force-push block, no restricting who pushes to `staging`. **Anyone with write access can push to `staging` or edit workflow files.** |
| Environment protection (required reviewers, deployment-branch rules) for private repos | GitHub documents these as available for public repos on all plans and for private repos only on Pro/Team/Enterprise. A `staging` environment with a custom branch policy and 3 secrets exists, but I **could not prove the plan enforces it** (org plan is not readable with this token) | Not relied on. Jobs no longer declare `environment:`; the three Vercel values must exist as **repository secrets** |
| Artifact attestations (signed provenance) for private repos | GitHub: "only available for public repositories … private or internal repositories require GitHub Enterprise Cloud" | Not available; replaced by server-side provenance checks (section 2) |
| Repository secrets and variables | Supported on every plan | Used |
| Repository Actions permissions | `allowed_actions: all`, default workflow token `read` | Good default; keep `read` |

### What changed in the workflow
* `environment: staging` removed from all jobs; secrets are read as `secrets.VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID` (repository level). The existing environment secrets cannot be read back, so create the three repository secrets again.
* New fail-closed **guard** job (first job in `_deploy-staging.yml`, everything depends on it): repository must be `eazisol/talimi-code`, ref must be `refs/heads/staging`, event must be `push` or `workflow_dispatch`, and the triggering actor must be listed in repository **variable** `DEPLOY_ALLOWED_ACTORS` (comma-separated GitHub logins). An empty variable blocks all deploys.
* Default token `contents: read`. Write permission only where needed (`finalize`: release tag + failure issue). The backend build no longer needs `contents: write` (it uploads a run artifact instead of creating a release).
* The caller workflows already refuse to run unless the ref is `staging`.

**Limit that no workflow change can fix:** repository secrets are readable by any workflow a writer pushes on **any** branch (e.g. a temporary workflow that sends `${{ secrets.VERCEL_TOKEN }}` somewhere). Without environment protection or branch rules, `VERCEL_TOKEN` is exposed to everyone with write access. See prerequisites.

## 2. Release provenance and artifact substitution

Threats considered: forged release, swapped zip, replayed old release, release built from an unreviewed branch, fork/PR content.

Previous design (release assets + hash in the release body) was **weak**: any writer can create a pre-release as `github-actions[bot]` from a branch workflow, edit its assets and put a matching hash in the body. Replaced by:

| Control | Where it lives | Stops |
|---|---|---|
| Artifact is a **run artifact** (`actions/upload-artifact`), not an editable release asset | workflow | after-the-fact replacement of the zip |
| Server finds work by listing **in-progress runs** on `staging` of exactly `staging-deploy.yml` / `staging-rollback.yml` (`run.path`, `head_branch`, `event`, same repo, not a fork) | `Invoke-PullDeploy.ps1` | releases from other branches, PRs, other workflows |
| Triggering actor must be in `C:\Talimi-Admin\allowed-actors.txt` | **server** (not editable by repo writers) | an unlisted account pushing to `staging` |
| Artifact must belong to that run id and head SHA; SHA-256 of the downloaded bytes must equal the **digest GitHub reports** for the artifact; inner `backend.zip` must equal `meta.json` | server | substitution in transit or storage |
| Deploy mode: `meta.sha == run.head_sha`; all `CI checks / …` jobs and the migration gate must have `success` in that run | server (reads job conclusions via API) | deploying code that skipped or failed CI |
| Rollback mode: target must be an ancestor of `staging` and carry a `staging-*` release tag that points at it | server | rolling back to an arbitrary/unverified commit |
| Run must be `in_progress` and < 90 min old; each run id attempted once | server | replay |
| Server never executes anything from the artifact except the PHP application itself; deploy logic comes from `C:\Talimi-Admin` | server | tampered deploy script |
| Live check: post-deploy verification confirms `https://api-staging.talimi.co/version.json` and the frontend report the exact SHA | workflow | forged "success" commit status |

Honest residual: a person who is **in `allowed-actors.txt` and can push to `staging`** can ship arbitrary code (that is what "authorized" means). A person with write access but not on the list cannot deploy the backend; they could still deploy the **frontend** by editing the workflow (the Vercel token is not protected on this plan).

## 3. CPA file-read risk from deployed PHP code (not only deploy scripts)

**Fact:** Per your ACL inspection, CPA's `web.config` grants `BUILTIN\Users` read. Every process on the machine, whatever account it runs as, holds `Users` (app-pool identities such as `IIS AppPool\Talimi-Staging`, local service accounts, and any account created by `Setup-Server.ps1`). Removing Users from the **Talimi** tree does not remove it from CPA's files.

**Consequence:** any PHP that executes on this server as a Talimi identity can read those CPA files (which may contain SQL Server connection strings and API secrets) and anything else readable by Users. This covers, not only the deploy scripts:
1. **The web application** running in the `Talimi-Staging` pool: any remote-code-execution, arbitrary file read / path traversal, SSRF-to-file, unsafe upload execution, or vulnerable/malicious Composer dependency in the Laravel app (`laravel/framework` had a critical advisory until the update in this change set; dependency advisories recur).
2. **`php artisan migrate`, `package:discover`, `config:cache`** during deploy (run as `svc-talimi-deploy`): they execute application code and every dependency's service providers.
3. **The queue worker and scheduler** (`svc-talimi-worker`): they execute the application's job code, including lecture/AI processing of user-supplied files.
4. **A malicious commit** merged to `staging` (the deployer ships what the repo contains).

Mitigations that do **not** touch CPA and do **not** weaken isolation (defence in depth, none is a hard boundary, all untested on this server):
* Set `open_basedir=C:\Talimi-Staging;C:\Windows\Temp` (plus the PHP/temp dirs actually used) in the **Talimi PHP's** `php.ini` / FastCGI handler for the `Talimi-Staging` site, and `disable_functions` for process execution on the web handler. Blocks the common PHP-level file-read bugs; does not stop native code or a determined RCE.
* Keep dependencies patched (CI now fails on `composer audit`).
* Allow only listed people to push to `staging`.

The only real fixes (outside this work): (a) the CPA owner removes `Users` read from CPA secrets and restricts them to the CPA pool identity, or (b) Talimi runs on a different VM/host/container than CPA. `Audit-Isolation.ps1 -OtherSitePaths <cpa web.config>` prints the exposure read-only so the CPA owner can decide. **This risk is accepted-or-fixed by the CPA/server owner; it is not removed by this pipeline.**

## 4. Minimum safe deployment prerequisites

Must all be true before enabling the pipeline:

1. **Plan:** upgrade the organisation to GitHub Team (or make a plan decision to accept the risk below). Then enable: protection/ruleset on `staging` (PR required, 1+ review, required check `Checks`, block force-push, restrict who can push), `staging` environment with required reviewers and a branch rule, and move the three Vercel secrets back into that environment. Without this, **any repo writer can exfiltrate `VERCEL_TOKEN` and push to `staging`**.
2. **Write access audit:** the repo has only trusted collaborators with write/maintain/admin (`gh api repos/eazisol/talimi-code/collaborators`). Fewer than needed.
3. **Vercel token hygiene:** created from an account scoped to the single team, expiry set; rotate if write access was ever broader. (Vercel tokens cannot be limited to one project.)
4. **Repository variable** `DEPLOY_ALLOWED_ACTORS` set; **server file** `C:\Talimi-Admin\allowed-actors.txt` set (same people).
5. **Server hardening applied** per `SERVER-SECURITY.md` (dry-run reviewed, `-Apply`, `Audit-Isolation.ps1` clean for Talimi paths). Server token created with `Contents: read`, `Metadata: read`, `Actions: read`, `Commit statuses: read/write`, one repository only, with an expiry reminder.
6. **Written decision on the CPA risk** (section 3) by the CPA/server owner: fix, separate host, or explicit acceptance. Optional but recommended: `open_basedir` in Talimi's php.ini, tested on staging.
7. **`mysqldump.exe`** installed; tested restore of one dump into a scratch database.
8. **QA account** for authenticated smoke checks (optional but recommended).

## 5. Remaining blockers (exact)

| # | Blocker | Owner | Type |
|---|---|---|---|
| B1 | No branch protection/rulesets possible on this plan (verified 403). `staging` is unprotected | Org owner: upgrade to Team, or accept | **Hard** until upgraded/accepted |
| B2 | Repository secrets exposed to every writer's workflows; environment protection not provable on this plan | Org owner (same upgrade) | **Hard** for `VERCEL_TOKEN` |
| B3 | Secrets must be re-created as repository secrets; `DEPLOY_ALLOWED_ACTORS` variable and `allowed-actors.txt` must be set | Repo admin / server admin | Setup |
| B4 | CPA `web.config` readable by Users; PHP code in Talimi can read it (section 3) | CPA / server owner | **Hard** unless accepted in writing or Talimi moved |
| B9 | `C:\inetpub\wwwroot\NOA` grants `BUILTIN\IIS_IUSRS` **Full control**; IIS adds IIS_IUSRS to pool worker tokens by default, so Talimi PHP can likely **modify CPA code and config**, not only read it (section 6) | CPA owner (ACL fix) or infra owner (separate VM) | **Critical, hard** |
| B10 | `Talimi-Staging` `identityType` / `manualGroupMembership` and effective access not yet measured on the VPS | Server admin: `Audit-Isolation.ps1` (read-only) | Verify |
| B5 | Server setup not applied; Pull-Deploy, Recycle task and accounts not created or tested on the VPS | Server admin | Setup |
| B6 | `digest` field on Actions artifacts must be present for the deployer to accept anything (fails closed otherwise); unverified until the first run | Dry run on staging | Verify |
| B7 | Not yet executed anywhere: Vercel prebuilt flow on Linux, full Actions workflows, the Windows scripts, queue/scheduler/Reverb | All | Verify |
| B8 | Production infrastructure unspecified (workflow fails closed) | Product/infra owner | Out of scope |

**Gate decision: NO-GO.** B9 (CPA writable through IIS_IUSRS) is the critical blocker and overrides everything else; B1+B2 (GitHub plan) are a separate, independent blocker. B3, B5–B7, B10 are ordinary setup/verification steps. See sections 6 and 7.

## 6. Additional CPA finding: `IIS_IUSRS` Full control on the CPA folder (critical)

Evidence supplied by the server owner: `C:\inetpub\wwwroot\NOA` grants `BUILTIN\IIS_IUSRS:(OI)(CI)(F)` in addition to `BUILTIN\Users` read. Nothing on the CPA side was changed or read for this review. The analysis below follows Microsoft's documented IIS behaviour; it is confirmed on the VPS only by the read-only audit in 6.6.

### 6.1 Why it matters
* `IIS_IUSRS` is the built-in group IIS uses for worker processes. For pools running as `ApplicationPoolIdentity`, IIS adds `BUILTIN\IIS_IUSRS` to the worker process token automatically **unless** `processModel.manualGroupMembership` is `true` (default `false`).
* So with default settings **every** application pool on the machine, including `Talimi-Staging`, holds Full control over the CPA folder: it can read config and secrets, **and write or replace CPA files, plant a web shell in the CPA site, or delete files**. This is stronger than the Users-read finding in section 3: it is integrity and availability of CPA, not only confidentiality.
* No attacker needs to be a person: any remote-code-execution bug or vulnerable dependency in the Talimi Laravel app inherits it (the same code paths as section 3).

### 6.2 Effective access of the Talimi identities (model; confirm with the audit)
| Identity | Token groups | CPA folder (`IIS_IUSRS` F + `Users` R) | CPA `web.config` |
|---|---|---|---|
| Talimi web worker (`IIS APPPOOL\Talimi-Staging`), `manualGroupMembership=false` (default) | Everyone, Users, Authenticated Users, **IIS_IUSRS**, pool SID | **READ + WRITE (Full)** | **READ + WRITE** (inherited) |
| same, `manualGroupMembership=true` | no IIS_IUSRS | READ only (Users) | READ only |
| `svc-talimi-deploy`, `svc-talimi-worker` (local standard users, not in IIS_IUSRS; `Setup-Server.ps1` never adds them) | Everyone, Users, Authenticated Users | READ only | READ only |
| SYSTEM / Administrators | n/a | Full | Full |

The two service accounts are read-exposed only through `Users`. They would become write-exposed if anyone added them to `IIS_IUSRS`; the audit prints their groups. No Talimi script in this repo references `IIS_IUSRS`.
The actual `Talimi-Staging` `identityType` and `manualGroupMembership` values are **not yet verified** (this review ran on a developer machine without IIS). The audit assumes the IIS default (worst case) until it can read them.

### 6.3 Is `manualGroupMembership=true` on `Talimi-Staging` enough?
No. It is a setting on the **Talimi** pool only (an administrator applies it later, not now). It removes the automatic IIS_IUSRS membership from the Talimi pool token, so the Talimi web process drops from READ+WRITE to READ-only on CPA. Caveats: it must be tested on staging first (Talimi should not depend on IIS_IUSRS because `Setup-Server.ps1` grants the pool identity explicit rights, but that is untested); it does not close the Users-read exposure; it does not stop other pools or processes. **It reduces risk; it is not isolation and not a GO condition by itself.**

### 6.4 Minimum owner-approved ACL correction (the CPA owner decides and executes; not done here)
Goal: CPA keeps working; IIS site, bindings, certificate, pool and database are untouched; only file-system ACLs of the CPA folder change.
1. Identify the CPA pool identity (read-only): `%windir%\system32\inetsrv\appcmd.exe list apppool "<cpa pool>" /text:processModel.identityType` and `/text:processModel.userName`.
2. Back up first, in a location the CPA owner controls: `icacls C:\inetpub\wwwroot\NOA /save <owner-controlled>\noa.acl /t /c` (the restore base is the PARENT: `icacls C:\inetpub\wwwroot /restore <owner-controlled>\noa.acl`). `/save` does not store owners; record the owner of NOA's folders separately (`Get-Acl`) if they are changed.
3. **Add** the exact CPA pool identity (for example `IIS AppPool\<cpa pool>`, or its custom service account) with only what CPA needs: `(OI)(CI)RX` on the folder and `(OI)(CI)M` on CPA's own upload/cache/log subfolders. Test CPA now, while the old entries still exist.
4. Only then **remove** the broad grants for that path: `icacls C:\inetpub\wwwroot\NOA /remove "BUILTIN\IIS_IUSRS"` and `/remove "BUILTIN\Users"`; keep SYSTEM and Administrators. If CPA serves static content anonymously through `IUSR`, grant `IUSR:(OI)(CI)RX` on its public subfolder only.
5. Restrict secrets (`web.config`, any `.env`-style files) to the pool identity, SYSTEM and Administrators, inheritance off on those files.
6. Smoke-test CPA, then run the audit (6.6): every Talimi identity must show `none`.
7. Rollback is the saved ACL file.
This is the only change that removes the exposure at its source. It needs the CPA owner's written approval and a CPA smoke test; this project must not perform it.

### 6.5 If that is not approved: isolated server/VM (explicit recommendation)
**If the CPA owner does not approve 6.4, do not host Talimi on this server. Run Talimi staging on its own VM (or separate Windows Server instance) and keep this host CPA-only.** Reasons: CPA is a tax application with its own database credentials; the IIS_IUSRS grant gives any other pool write access to it; Talimi runs PHP that processes user uploads and calls third-party providers; the systems have different owners and release cadence; and no Talimi-side control (`open_basedir`, `manualGroupMembership`, account design) is a security boundary against code on the same machine. The pipeline in this repo works unchanged on a new host (same `C:\Talimi-*` layout).

### 6.6 How to prove it (read-only; server admin)
```powershell
cd <repo>\deploy\windows
.\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config' -OtherPools '<cpa pool name>'
```
It prints the IIS_IUSRS members, the `Talimi-Staging` `identityType` and `manualGroupMembership`, whether IIS will auto-add IIS_IUSRS, and a READ/WRITE verdict per Talimi identity per path. Exit code 2 = write exposure, 1 = read exposure, 0 = none. It uses only `Get-Acl`, `Get-LocalGroup*` and `appcmd list`. It was syntax-checked and run only against a throw-away temp folder on a developer machine (where it correctly reported READ+WRITE via IIS_IUSRS for the Talimi web worker); it has not run on the VPS. Deny entries are subtracted without ordering, so treat the result as a model.

### 6.7 GitHub Free risks (separate)
Missing branch protection, environment protection and attestations (sections 1-2) are independent of this finding: fixing GitHub does not reduce CPA exposure, and fixing CPA does not protect `VERCEL_TOKEN` or `staging`.

## 7. Exact prerequisites for GO
1. **CPA isolation (B9/B4)**, one of: (a) the CPA owner applies 6.4 and the audit shows `none` for all Talimi identities; (b) Talimi moves to its own VM; (c) the CPA and Talimi owners sign an explicit written acceptance naming the IIS_IUSRS Full-control and Users-read exposure (not recommended).
2. `Audit-Isolation.ps1` output from the target host attached to that approval (B10).
3. Optional, Talimi pool only: `manualGroupMembership=true` and `open_basedir`, tested on staging.
4. GitHub (B1-B3): plan upgrade with `staging` protection and environment reviewers, or the owner's written acceptance; repository secrets, `DEPLOY_ALLOWED_ACTORS` and `allowed-actors.txt` set; collaborator access audited.
5. Server setup dry run reviewed, `Setup-Server.ps1 -Apply` run by the admin, server token created, `mysqldump` restore test (B5).
6. First dry run proves the artifact `digest` is reported, workflows are green, the Vercel prebuilt flow and background services behave (B6, B7).
7. Only then enable `Pull-Deploy`. Production stays off (B8).

## 8. Talimi-only hardening: `manualGroupMembership=true` (prepared, NOT applied)

Verified by the server owner: pool `Talimi-Staging` runs as `ApplicationPoolIdentity` with `manualGroupMembership=false`. This is the case section 6 describes: IIS adds `BUILTIN\IIS_IUSRS` to the worker token, so Talimi PHP currently inherits CPA's `IIS_IUSRS` Full control.

Prepared script: `deploy/windows/Harden-TalimiPool.ps1` (parse-checked; **never run**, because this review machine has no IIS). It touches only the pool `Talimi-Staging` and, with an explicit switch, the anonymous-authentication identity of the site `Talimi-Staging`. It changes no file ACL, no CPA object, and refuses to continue if any other application uses the Talimi pool.

### 8.1 What it does
| Step | Action | Effect |
|---|---|---|
| Preflight (read-only, default) | reads identityType, `manualGroupMembership`, applications using the pool, the owner of running `php-cgi.exe`, the site's anonymous identity, the `fastCgi` entries; models the pool's access **without** IIS_IUSRS for every path Talimi needs | prints OK/MISSING per path; refuses to apply if anything required is missing |
| Apply (`-Apply -AcceptPoolRecycle`) | saves state to `C:\Talimi-Admin\iis-backup\pool-hardening-state.json` and exports the pool config; `appcmd set apppool "Talimi-Staging" /processModel.manualGroupMembership:true` | IIS recycles **only** the Talimi pool (a short Talimi restart) |
| Health + auto-revert | `/up` and `/api/v1/plans`; on failure reverts automatically (disable with `-NoAutoRollback`) | a bad change cannot stay in place |
| Rollback (`-Rollback -AcceptPoolRecycle`) | restores the recorded values | same one-pool recycle |

`appcmd set apppool` edits the Talimi `<add name="Talimi-Staging">` entry in IIS's `applicationHost.config`. Every other entry, including CPA's, is untouched. IIS writes that shared file, so run it in a quiet window and keep the exported XML.

### 8.2 Important catch: `IUSR` is a member of `IIS_IUSRS`
`manualGroupMembership` only changes the **application-pool** token. If PHP is executed as `IUSR` (anonymous authentication identity `IUSR`, which IIS 7.5+ uses by default, combined with FastCGI `impersonate=true`), PHP keeps IIS_IUSRS rights regardless of the pool setting and the hardening would achieve nothing. The preflight therefore reads the owner of the running `php-cgi.exe` and the site's anonymous identity. The real VPS dry run confirmed the site's anonymous identity is `IUSR`, so `-Apply` now sets the **Talimi site's** anonymous identity to the pool identity (`userName=""`) automatically (the `-AnonymousUsesPool` switch no longer exists). That is a Talimi-site-level setting; the other site's authentication settings are not touched. Rollback restores `IUSR`. See section 9. `Setup-Server.ps1` currently grants `IUSR` read on `public`; leave it until the change is proven, then it may be dropped.

### 8.3 Exact Talimi permissions needed afterwards
The pool worker keeps `Users`, `Authenticated Users` and `Everyone` in its token, plus its own virtual account. Required (all already produced by `Setup-Server.ps1`, only the pool SID row matters):

| Path | Pool identity needs | Source of the right |
|---|---|---|
| `C:\Talimi-Staging` (tree) | Read/Execute | `IIS AppPool\Talimi-Staging:(OI)(CI)RX` |
| `php83\php-cgi.exe`, `php.ini`, `ext\` | Read/Execute | same |
| `backend\public`, `public\web.config` | Read/Execute (IIS reads `web.config` as the pool identity) | same |
| `backend\vendor`, `app`, `config`, `routes`, `resources` | Read only; **no write** | same |
| `backend\.env` | Read | explicit `pool:R` |
| `backend\storage` (logs, cache, sessions, uploads) | Modify | explicit `pool:(OI)(CI)M` |
| `backend\bootstrap\cache` | Modify | explicit `pool:(OI)(CI)M` |
| MySQL | none on disk; TCP only | credentials in `.env` |

Not needed any more (Talimi no longer relies on IIS_IUSRS): rights on `C:\Windows\Temp` still come from `Users`. Two things inherited from IIS_IUSRS are worth a quick look in staging, not worth widening ACLs for: the IIS dynamic-compression cache under `C:\inetpub\temp` (if it cannot be written, IIS just serves uncompressed) and any PHP `sys_temp_dir`/`upload_tmp_dir` pointing at a folder that only IIS_IUSRS could write. Safest PHP setting: create `C:\Talimi-Staging\tmp` with pool Modify and set both PHP directives to it (a Talimi-only change in Talimi's `php.ini`). The preflight models these paths and fails closed if the pool lacks any.

**Verified:** the script's model, run against a throw-away folder, reports access correctly. **Not verified:** any of the permissions on the real VPS, FastCGI/`impersonate` behaviour, the compression cache, `Talimi-Staging` health after the change.

### 8.4 Commands (administrator on the VPS, Talimi only; nothing has been run)
```powershell
cd <repo>\deploy\windows
# 1. Read-only preflight + dry run (changes nothing). Send one request to the API first so php-cgi.exe is running.
.\Harden-TalimiPool.ps1
# 2. Only if the preflight passed (exit 0) and the owner approved. Also switches the site's anonymous identity IUSR -> pool identity.
.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle
# 3. Prove the effect (read-only):
.\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config'
node deploy/scripts/post-deploy-verify.mjs
# Rollback (also automatic if the health check fails):
.\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle
# Manual rollback without the script:
& "$env:windir\system32\inetsrv\appcmd.exe" set apppool "Talimi-Staging" /processModel.manualGroupMembership:false
# Backup of what was there: C:\Talimi-Admin\iis-backup\apppool-before.xml, anonymous-before.txt, pool-hardening-state.json
```
Expected audit after step 2: the web worker line changes from `READ+WRITE via IIS_IUSRS` to `READ via Users`; `svc-talimi-deploy` and `svc-talimi-worker` stay `READ via Users`.

### 8.5 Remaining CPA exposure after this change (honest)
* **Read:** every Talimi identity (web, deploy, worker) still holds `BUILTIN\Users`, which can read CPA's folder and `web.config` (connection strings, secrets). PHP code running in Talimi (RCE, traversal, a malicious dependency or commit, `artisan`, queue jobs) can read them. This change does **not** fix that, and no Talimi-side control does (`open_basedir` helps only against PHP-level bugs).
* **Write:** after the change the Talimi pool and the two service accounts lose CPA **write** through IIS_IUSRS. Any process that still runs as a member of IIS_IUSRS (for example `IUSR`, other pools, anything the CPA owner or other tenants run) keeps it; that is the CPA host's own exposure and unchanged by Talimi.
* **Not a GO condition:** the CPA-side correction (section 6.4) or a separate VM (6.5) is still required. This hardening is a risk reduction that can be done on Talimi's own authority.

### 8.6 Constraints kept
GitHub-hosted build plus server pull deployment is unchanged; no self-hosted runner is installed, none is needed; no CPA, Production, push, deploy, ACL change or service restart is performed by this preparation.

### 8.7 Minimum implementation order
1. Server admin runs the dry run and sends the output (also proves B10: `identityType`, `manualGroupMembership`, PHP owner, anonymous identity).
2. Fix anything marked MISSING by running `Setup-Server.ps1` (dry run first) for the Talimi tree only.
3. Choose a quiet window; run `-Apply -AcceptPoolRecycle` (only after `Setup-Server.ps1 -Apply` has been approved and the preflight passes; see section 9).
4. Run the audit and `post-deploy-verify.mjs`; archive output with the CPA-risk decision.
5. Continue with section 7 (CPA owner decision, GitHub plan, server setup, dry run).

## 9. Real VPS dry-run findings and preflight corrections (supersedes section 8 where it differs)

### 9.1 What the Windows dry run showed (reported by the server admin; no server change was applied)
| Finding | Meaning |
|---|---|
| `Talimi-Staging`: ApplicationPoolIdentity, `manualGroupMembership=false` | IIS adds `IIS_IUSRS` to the worker token today, so the pool inherits CPA's `IIS_IUSRS` Full control (sections 6, 8) |
| Anonymous authentication identity = `IUSR` | `IUSR` is itself a member of `IIS_IUSRS`: the pool setting alone would not have helped (section 8.2) |
| Only `Talimi-Staging` uses the pool | Scope guard satisfied |
| Required Laravel read/write directories OK | `storage` and `bootstrap\cache` are writable by the pool, so Laravel works today |
| **`backend\app`: WRITE!** | **The Talimi pool identity can modify application code. This is a security defect in the current server ACLs, not only a CPA question.** The dry-run output did not name the granting principal. The earlier ACL inspection (Users inherit create-folder rights on the Talimi tree) and the missing removal of `IIS_IUSRS`/pool Modify grants are the likely sources; the corrected preflight now prints exactly which ACE grants it |

### 9.2 Fixes made in the scripts
* `Harden-TalimiPool.ps1`: helper `Ac` renamed to **`Invoke-TalimiAppCmd`** everywhere (`Ac` is the built-in alias of `Add-Content`, and aliases beat functions, so the old calls wrote text to files instead of running `appcmd`). A scan of all ten scripts found no other function that collides with an alias or cmdlet (`Run` in `Deploy-Backend.ps1` only shadows an external `run.cmd`, which functions override).
* **Fail-closed code-write check** (preflight, also in dry run, exit code 3; `-Apply` refuses): for today's worker token (including `IIS_IUSRS`) and for the token after the change, the pool must not be able to write, create, delete, change permissions or take ownership of: `C:\Talimi-Staging`, `php83` (`php.ini`, `php-cgi.exe`, `ext`), `source`, `backend`, `artisan`, `composer.json/lock`, `.env`, `public\index.php`, `public\web.config`, `bootstrap\app.php`, `vendor`, and recursively every directory under `app`, `config`, `database`, `routes`, `resources`, `public`, `bootstrap` (except `bootstrap\cache`). It also fails if the pool identity, `Users` or `Everyone` **own** those objects (an owner can rewrite the ACL). Each problem prints the principal and right responsible.
* Required-access check: the pool must have Read everywhere above and Read+Write on `storage` and `bootstrap\cache`; a missing writable directory is a failure.
* **Anonymous identity**: if the site identity is `IUSR`, `-Apply` sets it to the pool identity; a custom account is refused (its password cannot be restored). After the change the script validates: `/up`, `/api/v1/plans`, a static file (`robots.txt` if present) and that `php-cgi.exe` runs as `IIS APPPOOL\Talimi-Staging` (not `IUSR`); any failure triggers the automatic revert.
* **State handling**: the original values are saved to `C:\Talimi-Admin\iis-backup\pool-hardening-state.json` before any change; an interrupted earlier run keeps its original values; older state files are archived, never overwritten. `-Site` and `-Pool` accept only `Talimi-Staging`.
* `-SelfTest`: offline test of the permission model with synthetic ACLs (no ACL on the machine is read or changed, no IIS needed): 12/12 pass, including Users create-folder, Modify, Deny, ownership and the IIS_IUSRS today/after difference.
* `Setup-Server.ps1`: (a) removes `IIS_IUSRS` and `IUSR` from the Talimi tree in addition to Users/Authenticated Users/Everyone (`IUSR` read on `public` is re-granted afterwards, read only); (b) sets the owner of the Talimi tree to `Administrators`; (c) **fixed a dry-run defect**: one statement wrote `allowed-actors.txt` outside the `-Apply` guard, so a dry run could fail or write a file; (d) `Harden-TalimiPool.ps1` reports a dry run that changes nothing.

### 9.3 Exact Talimi-only NTFS permissions (what `Setup-Server.ps1 -Apply` produces)
| Principal | Where | Right | Why |
|---|---|---|---|
| `IIS AppPool\Talimi-Staging` | `C:\Talimi-Staging` (tree, `grant:r` replaces any earlier explicit grant such as Modify) | **Read/Execute** | run PHP, read code, IIS reads `web.config` |
| same | `backend\storage`, `backend\bootstrap\cache` | **Modify** | logs, cache, sessions, uploads, framework cache |
| same | `backend\.env` | Read | secrets; no write |
| same | `backend\app`, `config`, `routes`, `database`, `resources`, `vendor`, `public`, `php83` | **no write** (Read/Execute only) | pool must never change code |
| `svc-talimi-worker` | tree RX; `storage`, `bootstrap\cache`, `logs` Modify | | queue worker |
| `svc-talimi-deploy` | `backend` Modify (replaces code), `releases`, `deploy-logs`, `logs`, `backups` | | only the deployer changes code; `web.config` has an explicit deny-write for it |
| `SYSTEM`, `Administrators` | tree Full; owner of the tree = Administrators | | |
| `IUSR` | `backend\public` Read/Execute only | | harmless once anonymous = pool identity; can be dropped after validation |
| `Users`, `Authenticated Users`, `Everyone`, `IIS_IUSRS` | **removed from the Talimi tree** | | |
`Audit-Isolation.ps1` and the preflight re-check this model after the change. Nothing here touches CPA.

### 9.4 Required server commands, in this order (administrator; each needs separate approval; none was run)
```powershell
cd <repo>\deploy\windows
.\Harden-TalimiPool.ps1 -SelfTest                  # offline, safe
.\Harden-TalimiPool.ps1                            # preflight: expected to FAIL (exit 3) today because of backend\app WRITE; it prints who grants it
.\Setup-Server.ps1                                 # dry run: review the icacls list (Talimi paths only)
.\Setup-Server.ps1 -Apply                          # ONLY after approval: fixes the Talimi ACLs, saves the old ACLs first
.\Audit-Isolation.ps1                              # read-only confirmation
.\Harden-TalimiPool.ps1                            # preflight must now pass (exit 0)
.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle  # ONLY after approval: manualGroupMembership=true + anonymous = pool identity
# Rollback of the IIS part:  .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle
# Rollback of the ACLs and owners: .\Restore-TalimiAcl.ps1 -Apply   (see section 10; the earlier "icacls C:\Talimi-Staging /restore" was wrong)
# NEW ORDER (section 10): Harden -AnonymousOnly -Apply first, then Setup-Server -Apply, then Harden -Apply.
```
Caveat for the ACL step: `Setup-Server.ps1 -Apply` removes `IIS_IUSRS`/`IUSR` from the Talimi tree and replaces the pool's explicit grants. It has not been run on the VPS; take the `icacls /save` backup (done by the script) and run it in a quiet window.

### 9.5 Validation and rollback summary
* Before: preflight (read-only, fail closed). During: state file written first, `appcmd` calls named for Talimi only. After: health, static file, PHP owner. Failure at any point: automatic revert of `manualGroupMembership` and the anonymous identity; file ACLs are restored from the `icacls /save` backup by an administrator.
* The IIS change recycles only the Talimi pool and edits only Talimi's entries in `applicationHost.config`.

### 9.6 Remaining risks (unchanged by this work)
* **Users-read exposure of CPA remains.** Every Talimi identity (pool, deploy, worker) still holds `BUILTIN\Users`, which can read CPA's folder and `web.config`. PHP code running in Talimi can read them. **Full CPA isolation is NOT achieved.** The CPA-side ACL correction (6.4) or a separate VM (6.5) is still required.
* Write access to CPA through `IIS_IUSRS` is removed for the Talimi pool and `IUSR`-as-PHP only after the hardening is applied and validated on the VPS; any other `IIS_IUSRS` member (other pools) keeps it. That is CPA's own exposure.
* Nothing in this section has run on the VPS beyond the admin's dry run; the model is verified offline only. GitHub Free risks (sections 1-2) are separate and unchanged. Verdict remains NO-GO.

## 10. Safety fixes before `Setup-Server.ps1 -Apply` (found by the real VPS preflight: 41 of 50 objects writable through inherited `BUILTIN\Users`)

Nothing below was applied to the VPS. All checks were run offline on a disposable folder or as read-only dry runs.

### 10.1 ACL backup and restore: the base path was wrong
Verified with a disposable folder (`Test-AclRollback.ps1`):
* `icacls <dir> /save f /T` writes every name **relative to the parent** of `<dir>` (first line is just `Talimi-Staging`). The restore must therefore target the **parent**: `icacls C:\ /restore <acl.txt>`. The earlier documented command `icacls C:\Talimi-Staging /restore ...` was wrong and is removed from SERVER-SECURITY.md and section 9.4.
* The save file holds DACLs only: **no owners** (no `O:` section). Owners were never recoverable from it. `Setup-Server.ps1` now saves owners separately (`owners.csv`).
* A non-elevated `icacls /restore` fails with exit code 1300 and prints `Failed processing 0 files` (a misleading success-looking line). The native restore therefore could **not** be executed here (reported as SKIP, not PASS); the helper checks the exit code and the text.
* `icacls /T` follows junctions/symlinks (observed: extra objects processed through a junction). A link leaving the Talimi tree would let setup change ACLs elsewhere, so the backup step **refuses every reparse point that is not on the exact allow-list** (superseded in 10.8: the broad `-AllowInternalReparse` switch no longer exists; recursive `icacls /T` is no longer used at all).

### 10.2 What the fixed Setup-Server.ps1 does (fail closed at every step)
1. **Idempotent accounts**: existing `svc-talimi-deploy` / `svc-talimi-worker` are kept exactly as they are (never recreated, password never reset, groups never touched). An existing account that is in `Administrators` or `IIS_IUSRS` stops the script. Existing scheduled tasks are kept (no password prompt) unless `-ReregisterTasks`.
2. **Backup before any change**: `C:\Talimi-Admin\acl-backup\original` (DACLs via `icacls /save`, owners, manifest with SHA-256 and object counts; verified immediately). The `original` set is never overwritten; later runs add `run-<time>`. Count mismatch between icacls and the owner scan, an empty file, or an existing target folder all stop the script. The backup folder is Administrators + SYSTEM only (locked before the backup is written).
3. **Every icacls call is checked**: exit code, and `Failed processing N files` with N > 0, both throw; every path must be under `C:\Talimi-Staging` or `C:\Talimi-Admin`. The earlier script ignored icacls failures.
4. **Ownership**: owners are changed to Administrators **only** for objects owned by Users, Everyone, Authenticated Users, IIS_IUSRS, IUSR, the pool or the worker (count shown in the dry run); every other owner is left as it is, and the original owner of each object is in `owners.csv`.
5. **Anonymous identity precondition**: `-Apply` refuses unless the Talimi site's anonymous identity is already the pool identity. Reason: if PHP or static files run as `IUSR`, removing `IUSR` and `IIS_IUSRS` from the tree would break `.env`/`vendor` reads and take the site down.
6. **Rollback**: `Restore-TalimiAcl.ps1` (dry run by default, `-Apply` as Administrator, `-UseIcacls` to also prove the native parent-based command once). It restores each saved DACL (writing only the DACL section), restores recorded owners, then **verifies** every DACL and owner against the backup; any difference fails. Objects created after the backup (e.g. `releases\`) are ignored. The `AclTools.ps1`/`Restore-TalimiAcl.ps1` copies are placed in `C:\Talimi-Admin`.

### 10.3 Required order on the VPS (each step needs your approval; none has been run)
```powershell
cd <repo>\deploy\windows
.\Test-AclRollback.ps1                                       # offline, uses a temp folder only
.\Harden-TalimiPool.ps1 -SelfTest                            # offline
.\Setup-Server.ps1                                           # dry run: accounts kept/created, anonymous identity, links, owner count, commands
.\Harden-TalimiPool.ps1 -AnonymousOnly                       # preflight for step 1 (read-only)
.\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle   # step 1: ONLY IUSR -> pool identity; health + static file + php owner validated; auto-rollback
.\Setup-Server.ps1 -Apply                                    # step 2: backup (DACL + owners) then ACL fixes
.\Audit-Isolation.ps1                                        # read-only
.\Harden-TalimiPool.ps1                                      # preflight must pass (exit 0)
.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle            # step 3: manualGroupMembership=true
# rollbacks:
#   step 3 / step 1:  .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle
#   step 2:           .\Restore-TalimiAcl.ps1 -Apply
```

### 10.4 Anonymous identity and static files after the hardening (modelled, validated at apply time)
* Anonymous requests and the FastCGI process then run as `IIS APPPOOL\Talimi-Staging`. That identity holds Read/Execute on the whole Talimi tree (including `public` and `web.config`) and Modify on `storage` and `bootstrap\cache`; `IUSR` keeps Read on `public` only and is no longer used. Parent folders (`C:\`) stay readable through `Users`, which remains in the pool token.
* `Harden-TalimiPool.ps1` now checks the required rights with today's token in `-AnonymousOnly` mode and with the post-change token otherwise, and after applying it requests `/up`, `/api/v1/plans` **and a real static file from `public`**, then confirms `php-cgi.exe` runs as the pool identity. Any failure reverts automatically (`manualGroupMembership` and the anonymous identity).

### 10.5 Tests (offline; nothing on the VPS)
* `Test-AclRollback.ps1`: 19 checks pass, 2 SKIP (they need Administrator): parent-based save names, no owner section, junction refusal (external and internal), manifest/hash set, backup refuses overwrite, dry-run restore changes nothing, **restore returns every DACL to the original and verifies it**, owners equal after restore, outside-root path rejected, icacls failure throws, tampered/incomplete backup refused, planned owner differences detected, owner restore that cannot succeed fails closed, risky-owner detection.
* SKIPPED honestly: native `icacls C:\ /restore` (exit 1300 without Administrator) and the owner **write** path (`icacls /setowner`); both must be proven once on the VPS (`Restore-TalimiAcl.ps1 -UseIcacls` on a scratch copy is not possible there; use the dry run first and the verification built into `-Apply`).
* `Setup-Server.ps1` dry run: existing account kept, Administrator-group account refused, `-Apply` refused without elevation, no `C:\Talimi-*` created. `Harden-TalimiPool.ps1 -SelfTest` 12/12. All 13 scripts parse with 0 errors and no function collides with a built-in alias. A variable named `$pool` had silently overwritten the validated `$Pool` parameter (PowerShell names are case-insensitive); fixed.

### 10.6 Remaining blockers
* The two SKIPPED privileged paths above are unproven until run on the VPS; the verification in `Restore-TalimiAcl.ps1 -Apply` will fail closed if they misbehave.
* CPA `Users`-read exposure remains (section 9.6); full CPA isolation is **not** achieved. GitHub Free risks (sections 1-2) are unchanged. Verdict stays **NO-GO**.

### 10.7 Static-file health check (fix after the first real VPS apply attempt)
On the VPS /up and /api/v1/plans returned HTTP 200, but the old selection picked public/.htaccess; GET /.htaccess is 404 on IIS by design, so the hardening was rolled back (correctly, but needlessly). Harden-TalimiPool.ps1 now requests only an allow-listed, visible asset: first the dedicated backend/public/talimi-health.txt (body must be exactly talimi-static-health-ok), else favicon.ico or robots.txt (HTTP 200). Dot-files, .htaccess, web.config and other config, .env, .php, .ini, keys, logs, sql and backup files are never used. If no safe asset exists the preflight fails closed (exit 3) and prints the one-line command that creates the health file; the apply step also throws, which triggers the automatic rollback. The API checks, the php-cgi.exe owner check, the code-write gate and the automatic rollback are unchanged. Offline evidence: -SelfTest 17/17 including five asset-selection checks on a synthetic folder. Not re-run on the VPS.

### 10.8 The Laravel storage link (`public\storage` -> `storage\app\public`) and recursive ACL operations

The real Setup-Server dry run found 21,623 Talimi objects and exactly one reparse point: `backend\public\storage` -> `backend\storage\app\public` (Laravel's `storage:link`). The first version handled it with a broad `-AllowInternalReparse` switch and still used `icacls ... /T`. Review and offline experiments (disposable folders, `Test-AclRollback.ps1`) showed:
* `icacls /T` **follows a junction and changes the ACL of the target, also outside the tree** (`/L` does not stop it). For this internal link that would be harmless, but it would be catastrophic for any other link, and a broad "allow internal links" switch weakens that protection.
* `icacls` **without** `/T` relies on OS inheritance propagation, which does **not** follow the junction.
* `GetAccessControl()` on a link path reads the **target's** ACL, so a link object must never be read or written as if it were a file.

What changed (fail closed, no switch that disables link protection):
1. **Exact allow-list** (`$AllowedLinks` in `Setup-Server.ps1`): only link path `...\backend\public\storage` with target `...\backend\storage\app\public` is accepted. Any other reparse point (inside or outside the tree), the allowed link with a different or relocated target, a missing target, or a target reached through another link stops the script. The `-AllowInternalReparse` switch is removed.
2. **No recursive `icacls` anywhere in the setup path.** `Invoke-Icacls` rejects `/T`. Recursive work is done by `Remove-LinkSafeGrants` (removes the explicit entries of Users, Authenticated Users, Everyone, IIS_IUSRS and IUSR from every object) and `Add-LinkSafeGrant` (Modify for the pool, deploy and worker accounts on `storage` and `bootstrap\cache`), which walk the tree with `Get-TreeObjects`: it **lists a link but never enters it**, so the target is processed exactly once, through its real path. Both re-validate the link policy first, skip link objects, and (for removal) verify that no explicit entry remains. The single-object `icacls` calls (no `/T`) rely on OS inheritance, which does not cross the link.
3. **Backup and rollback are in-process and link-aware.** `New-AclBackup` reads owner + DACL per real object (never a link, never through one), records the link in `owners.csv` (`Reparse=True`) and in the manifest, and writes no ACL entry for the link or anything below it. `Restore-AclBackup` re-checks every path live and **skips any object that is, or is behind, a reparse point**, so even a link that was retargeted outside the tree after the backup cannot make a restore write elsewhere. Verification compares every restored DACL and owner with the backup.
4. **Preserved**: the link and its target are never modified, replaced or removed; existing accounts are kept; the original backup is never overwritten; every step still fails closed.

Offline evidence (`Test-AclRollback.ps1`, disposable junction standing in for the storage link): 38 checks pass, 2 SKIP (need Administrator). Highlights: `icacls /T` demonstrably changes a file outside the tree; inheritance-only icacls does not; external link, non-listed internal link, wrong-target link and link retargeted outside are all refused; the exact link is accepted; an external link also stops the walkers with the outside file untouched; the walkers clean explicit entries (including an explicit write on code) once through the real target path, are idempotent, and leave the outside file's ACL byte-identical; backup omits the link; restore returns every DACL to the backed-up state, and with the link retargeted outside it repairs the tree without writing outside.

Remaining risks specific to this change (not verified on the VPS): (a) performance of the in-process walk over ~21.6k objects (expected tens of seconds; not measured on the server); (b) the SDDL written by `New-AclBackup` is the .NET form, so the native `icacls <PARENT> /restore acl.txt` alternative is unproven (use `Restore-TalimiAcl.ps1`); (c) explicit Modify entries for the pool, deploy or worker on code folders are not stripped by Setup (they are not broad principals); `Harden-TalimiPool.ps1` fails its preflight if the pool can still modify code, which is the guard for that case.

### 10.9 Privileged ACL tests (owner write and native icacls restore)

The VPS run of `Test-AclRollback.ps1` (Administrator elevation = True) reported 38 PASS and 2 SKIPPED. Cause: the two "SKIP" lines were printed unconditionally, so they were skipped even when elevated. Fixed:
* **Elevation is detected.** Not elevated: the two checks are reported as SKIP (never PASS). Elevated: they run. `-RequireAdministrator` turns "not elevated" into a FAIL (use it on the VPS), and `-AttemptPrivileged` forces section 9 for diagnostics. Any error inside the privileged section is recorded as a FAIL and the script exits 1; it can never silently pass.
* **Disposable only.** Every privileged operation is guarded by `Assert-Disposable`: the path must be inside `%TEMP%` and named `talimi-acltest-*`. Real Talimi and CPA permissions are never touched. Cleanup (elevated) sets the owner of the disposable tree back to Administrators before deleting it.
* **9a Owner-write restore** (elevated): builds a tree whose originals are deliberately not the current user (a file owned by SYSTEM, a folder owned by Administrators), backs it up, changes every owner to Users and a DACL, checks the dry run only plans the restore, then `Restore-AclBackup -Apply` and verifies that every original owner and DACL is restored exactly. An unrestorable owner (unknown SID) must still fail closed when elevated.
* **9b Native restore** (elevated): proves the old documented command (`icacls <folder> /restore`) restores nothing, then that `icacls <PARENT> /restore` restores an icacls-made file exactly, and that it also restores Talimi's own `acl.txt` exactly. `acl.txt` is now written in the same layout as `icacls /save` (name line, SDDL line, no blank separator lines) to make that work. `Restore-AclBackup` is then re-run on the same data to show the two paths agree.
* **Verified here without privilege:** `icacls /setowner *<SID>` (the form `Restore-AclBackup` uses) works; `-RequireAdministrator` fails when not elevated; `-AttemptPrivileged` without elevation reports clear FAILs and still cleans up; the normal run is 39 PASS, 2 SKIP, exit 0.
* **NOT verified:** section 9 has not been executed successfully by me (this session is not elevated). Run on the VPS: `.\Test-AclRollback.ps1 -RequireAdministrator` and expect 0 FAIL and 0 SKIP (about 52 checks). Until then the owner-write path and the native restore of the new `acl.txt` remain unproven. If 9b fails for Talimi's own file, `Restore-TalimiAcl.ps1` stays the supported rollback.

### 10.10 Elevated failure: "Verification failed: DACL of ...OwnerRoot differs from the backup" (root cause and fix)

Observed on the elevated VPS (commit 1ac7e38, `Test-AclRollback.ps1 -RequireAdministrator`): backup and owner change worked, all four ownership changes were detected, restore ran, then the root DACL did not equal the backup.

**Root cause: wrong sequence.** `Restore-AclBackup` wrote the DACLs first and restored the owners afterwards. A DACL that contains an inherited ACE coming from a `CREATOR OWNER` template on a parent (typical for `%TEMP%` and many data folders) is **re-materialized with the object's current owner every time the DACL is written**, whatever SID the saved SDDL contained. With the owner still temporarily `Users`, the restore wrote an inherited ACE for `Users` into every DACL; restoring the owner to Administrators afterwards cannot repair those ACEs, so the root (the first object checked) no longer matched. Proved without privilege on a disposable folder (`Test-AclRollback.ps1`, section 1): a child of a `CREATOR OWNER` parent carries an ACE with its owner SID; writing a saved SDDL that names another SID re-materializes it with the current owner and the saved text is NOT preserved. The earlier unprivileged tests never changed an owner, so they could not see it.

**Fix (nothing was weakened or skipped; the failing assertion is unchanged and stricter):**
1. `Restore-AclBackup` now restores **owners first**, checks each owner took effect (stops before any DACL is written otherwise), **then** writes DACLs (parents first), **then** verifies. The returned object records the phases (`owners,dacl,verify`) and a test asserts that order.
2. Verification is independent and complete: it re-reads every DACL (exact SDDL string equality, so inheritance flags, ACE order and SIDs must all match) and every owner from disk, collects **all** mismatches (not just the first) and reports the first five.
3. New `Compare-DaclSddl` explains any mismatch structurally: control flags (protected / auto-inherited), ACE count, and the first differing ACEs as index, type, flags, mask and SID. A future failure therefore names the exact ACE instead of just "differs".
4. Link safety and fail-closed behaviour are unchanged: links and objects behind them are never read or written; backups still refuse unlisted links; hash and manifest checks are unchanged. `Restore-TalimiAcl.ps1 -UseIcacls` (native restore first) is still safe because `Restore-AclBackup` then rewrites everything in the correct order and verifies.
5. New elevated test 9c reproduces the VPS scenario on a disposable folder: a parent with a `CREATOR OWNER` template, owners changed to Users, restore, and an exact check that every original owner and DACL (including owner-dependent inherited ACEs, flags and order) is back and that no ACE for the temporary owner remains.

Offline evidence (non-elevated, disposable folders): 44 PASS, 2 SKIP, exit 0, including the root-cause proof, the diagnostic output, and the phase-order assertion. **Not verified:** the elevated sections 9a, 9b and 9c have not been run by me. Re-run on the VPS: `.\Test-AclRollback.ps1 -RequireAdministrator` (expect 0 FAIL, 0 SKIP). If anything still differs, the failure message now contains the exact ACE-level difference.

## 11. Permanent ACL/restore fix, deployment-sync defect and CI/CD hardening (batch after VPS commit 96335ff)

Status unchanged: **NO-GO**. Nothing below was run on the VPS. All results are offline on disposable folders under `%TEMP%` unless stated.

### 11.1 The DACL mismatch "Expected [DiscretionaryAclPresent, SelfRelative], Actual [..., DiscretionaryAclAutoInherited, ...]"
Measured behaviour of Windows (reproduced here without elevation, so it is not environment-specific):
* Every DACL write through the OS inheritance path (`SetNamedSecurityInfo`, which `.NET SetAccessControl` and `Set-Acl` use) **forces `SE_DACL_AUTO_INHERITED` on**, even when the saved DACL did not have it, and **re-computes inherited ACEs from the parent**.
* A verbatim write (`SetFileSecurity` with the exact binary descriptor) writes the ACEs exactly and **clears** the flag; it can **never set** it, even if the bit is supplied.
* So the flag can be restored exactly in two cases: original **without** the flag → verbatim write; original **with** the flag and inherited ACEs consistent with the parent → OS path (parents and owners restored first). The only state no API can reproduce is "flag present **and** inherited ACEs that no longer match the parent" (Windows does not create it; it arises after a verbatim write to a parent).

Implementation (`AclTools.ps1`): `Set-DaclExact` chooses the path from the saved descriptor; for the one impossible state it writes the ACEs verbatim and returns `flag-only`. `Restore-AclBackup` verifies **exact SDDL equality** for every object; the only accepted difference is the missing auto-inherited bit on objects explicitly reported as `flag-only`, and only if ACE list (order, type, flags, mask, SID), protection and all other control flags are identical (`Test-DaclSemanticEqual`, with tests for mask, SID, protection, ACE flags, order and count differences). Flag-only objects are counted and listed in a warning. Ownership, `CREATOR OWNER`-derived ACEs (owners are restored first), protected DACLs, ACE order and SIDs are all preserved. The assertion was not weakened.

### 11.2 Environment-dependent tests corrected
The three failing "CREATOR OWNER" tests assumed the new object's owner SID equals the current user and that SDDL prints that SID literally. Elevated, owners are `Administrators` and SDDL prints `BA`. They now **observe** the environment: the effect of a `CREATOR OWNER` template is measured against a control parent without it; SIDs are compared structurally (`RawSecurityDescriptor`); if this Windows does not materialize such an ACE the test reports SKIP instead of guessing. The elevated native-restore test (9b) classifies each object as exact / semantic-only (the OS-managed bit) / different and fails on "different"; the supported restore must still be exact. A crash in the test body is now a FAIL (it previously could exit 0).

### 11.3 New defect found by the review: `Deploy-Backend.ps1` would destroy customer uploads
With the original flags (`robocopy /MIR ... /XD storage`), a deploy on a server that has Laravel's `public\storage` junction **purges the junction and deletes the real files behind it** (`storage\app\public`). Reproduced and measured on a disposable tree (`Test-DeployBackend.ps1`, negative control); `/XJ` alone does not prevent it, excluding the link's exact path does. Fixed: every robocopy uses `/XJ` and excludes the exact link path; the deploy stops on any other reparse point or a retargeted link; the link and its target are verified after the sync; the baseline copy neither copies nor follows the link. 14 offline checks pass (link kept, uploads kept, old files purged, `.env` and `web.config` byte-identical, no link needed on a fresh server, extra/retargeted link refused with nothing purged).

### 11.4 Other consistency fixes from the combined review
* `Harden-TalimiPool.ps1` checked the `public\storage` link as if it were code; reading a link path returns the **target's** ACL (uploads, which the pool may write), so the "pool cannot modify code" gate would have failed forever. It now uses the same non-descending, link-skipping walker as the other scripts, enforces the exact link policy, and also checks `tools\` and `git\`.
* `Setup-Server.ps1`, `Harden-TalimiPool.ps1`, `Deploy-Backend.ps1` and the test suite now share one link policy (exact `public\storage -> storage\app\public`, nothing else).
* Workflows: all third-party actions pinned to full commit SHAs (checkout, setup-node, upload-artifact, setup-php); `secrets: inherit` replaced by explicit secrets declared on the reusable workflow; the existing guard job, per-job least privilege, read-only default token, `talimi-staging` project check, run-bound server status and fail-closed production workflow are re-verified automatically.
* `deploy/scripts/security-regression.mjs` (49 checks, also run in `checks.yml`) asserts: no self-hosted runner, GitHub-hosted ubuntu only, SHA-pinned actions, no `pull_request_target`/`secrets: inherit`, read-only default permissions, guard before every deploy job, only `finalize` can write, Vercel project verified, Vercel Git deploys disabled, production manual-only/fail-closed/unreachable from staging, no service/IIS/binding/SQL/`inetpub`/NOA/destructive-DB commands in any script, appcmd changes only name `$Pool`/`$Site`, no recursive `icacls`, ACL roots guarded, robocopy flags, backup-before-migration, no automatic DB rollback, pull-deployer provenance controls and fail-closed start, no secrets in tracked files, and that this document still records the CPA exposure and NO-GO. A negative test (self-hosted runner, `/XJ` removed, secret reference removed) is caught.

### 11.5 One command for the VPS and the activation sequence
`deploy\windows\Invoke-AdminValidation.ps1` (elevated) runs the code validations (A1–A6: elevation, syntax/alias checks of every script, Harden self-test, **the elevated ACL suite with 0 skips required**, deploy-sync suite, security regression) and the read-only server checks (B1–B3). It changes nothing on the server, writes a log under `%TEMP%` and exits 1 on any code-validation failure. Activation and rollback are in `docs/release/ACTIVATION-RUNBOOK.md` with explicit STOP conditions; `Setup-Server.ps1 -Apply` and `Harden-TalimiPool.ps1 -Apply` remain disabled until separately approved.

### 11.6 Evidence (offline) and what is still unverified
| Suite | Result |
|---|---|
| `Test-AclRollback.ps1` (not elevated) | 54 PASS, 0 FAIL, 2 SKIP (owner write and native `icacls /restore` need Administrator) |
| `Test-DeployBackend.ps1` | 14 PASS |
| `Harden-TalimiPool.ps1 -SelfTest` | 20 PASS |
| `security-regression.mjs` | 49 PASS (negative test catches regressions) |
| 15 PowerShell scripts | 0 parse errors, no control characters, no alias collisions |
| 6 workflows | YAML parses; `lint-migrations.sh` exit 0; `node --check` of the verify scripts OK |
| Backend subset (Auth/Session/Security filter) | 145 PASS (backend code unchanged in this batch; the full suite last passed 793/793) |
| **Elevated** `Test-AclRollback.ps1 -RequireAdministrator` | **NOT RUN by the author** — sections 9a/9b/9c must pass on the VPS (run `Invoke-AdminValidation.ps1`) |

Remaining blockers (unchanged or new): the elevated run above; the **CPA `Users`-read (and `IIS_IUSRS` write) exposure remains an unresolved isolation blocker — full CPA isolation is not achieved**; GitHub Free branch/secret limits; artifact `digest` and all workflows unproven live; Vercel prebuilt flow unproven; mysqldump restore test; owner approvals listed in the runbook.

### 11.7 VPS validation at 1e91c0f: A4 failed (fixture mix, flag states, stale c.txt) — classification, root causes and permanent fixes

Real VPS result (reported): `Invoke-AdminValidation.ps1` exit 1; A1, A2, A3, A5, B1 passed; A6 skipped (no Node.js on the VPS); B2 reported 43 writable code objects (expected before `Setup-Server.ps1 -Apply`); A4 failed with three assertions. I did not see the raw VPS log; the classification below comes from the code those three assertions depend on and from measurements on disposable folders here.

**Classification of the three A4 failures: fixture-setup bugs, not restore defects.** All three (the required mix of flagged/unflagged and protected/unprotected objects, "original flag states remain", and "c.txt has the flag but stale inherited ACEs") depended on `f1.txt` and `c.txt` carrying `SE_DACL_AUTO_INHERITED` **because they had just been created**. That is a creation default, and it differs by Windows version and by directory (measured here: a file created in an ordinary folder carries the flag, a file created in a *protected* folder does not). Windows Server 2025 evidently does not set it. Permanent fix: no fixture relies on creation defaults any more. Every object's flag state is **set explicitly** (OS path to set it, verbatim write to clear it) and **read back**, and a failed precondition prints the observed flags per object. An environment probe asserts the capabilities the design needs (OS path sets the flag, verbatim write clears it, it can be set again). `-SimulateNoFlagOnCreate` clears the flag right after each fixture file is created, so the same fixtures are proved on any machine under both regimes: **64 PASS, 0 FAIL, 2 SKIP (Administrator) in both**. Nothing was weakened or converted to a skip; the one former skip ("this Windows did not materialize a CREATOR OWNER ACE") is now an INFO observation because it is not a missing capability.

**Real restore defect found while making the fixtures deterministic (permanent fix included): ACE order was not preserved.** The .NET security classes (`GetAccessControl`, `Get-Acl`) re-order ACEs into canonical order when they read; the stored DACL keeps its order. Measured: stored `SY, BA, user, BU` (what `icacls /save` shows) is reported by .NET as `SY, BA, BU, user`. The backup was therefore lossy for ACE order, and the OS then recomputed child ACEs in the parent's order, which produced the "flag-only" outcome on objects under a protected folder. For a DACL stored allow-before-deny, canonicalization also **changes effective permissions** (verified: with stored `allow user FA, deny user write` the owner can write; a canonical order would deny it). Fixes in `AclTools.ps1`:
* `Read-ObjectSecurity` now reads owner and DACL through the native `GetNamedSecurityInfo` (the same view `icacls` uses, with the INHERITED flags and the control flags) in the **stored order**; `GetFileSecurity` was rejected because it omits the INHERITED flags (measured). Verified equal to `icacls /save` for several shapes.
* The OS-path write is native `SetNamedSecurityInfo` with the **explicit ACEs only**, in saved order, plus the protected/unprotected request (the documented protocol; measured: an already-complete DACL does not get the flag, because nothing is merged). The verbatim write is unchanged.
* New test 5d proves the stored order, the exact restore of a non-canonical allow-before-deny DACL, and the **real effective permission** (write allowed before and after the restore).
* Still on .NET by design: `Remove-LinkSafeGrants` and `Add-LinkSafeGrant` (they intentionally modify ACLs during Setup, after the backup; objects they touch end in canonical order, and the backup restores the original stored order).

**Complete suite review for similar assumptions.** Removed: creation-default flags (above); owner SID = current user and alias-vs-SID text matching (done earlier); an `ACE` count check that assumed fresh-file ACE lists; a skip counted as an Administrator skip. Remaining environment-dependent observations are reported as INFO lines (creation default, CREATOR OWNER materialization, .NET re-ordering), never asserted as facts. `Invoke-AdminValidation.ps1` now prints **every** failing ACL check (it showed only the first three), and its A4 criterion still requires 0 failures and 0 skips.

**Node.js.** `security-regression.mjs` (53 checks) stays **mandatory in GitHub Actions** (`checks.yml`, job *Dependency audit*, which the staging deploy requires; the regression now also asserts that step exists). On the VPS it is reported separately as `A6 SKIPPED` with that explanation, never as PASS; `-RequireNode` turns a missing Node.js into a failure for anyone who wants it enforced locally. The VPS does not need Node for the ACL, deploy-sync or IIS validations.

**B2 (43 writable code objects before hardening)** is the expected state until `Setup-Server.ps1 -Apply` is approved and run; it is informational and does not change the validation verdict.

Verified now (offline, here): `Test-AclRollback.ps1` 64 PASS / 0 FAIL / 2 SKIP in both creation regimes; `Test-DeployBackend.ps1` 14; `Harden-TalimiPool.ps1 -SelfTest` 20; `security-regression.mjs` 53 plus a negative test that catches a reader regressing to the .NET view; 15 scripts parse; `Setup-Server.ps1` dry run. **Not verified:** the elevated run (owner write, native `icacls /restore`, 9a/9b/9c) and everything that needs the VPS. **CPA `Users`-read (and `IIS_IUSRS` write) exposure remains an unresolved isolation blocker; full isolation is not achieved. Verdict: NO-GO.**

### 11.8 VPS validation at 5abe4c3: A4 failed on `AiRoot\dPai` (protected + auto-inherited) — root cause and permanent redesign

Reported result (Windows Server 2025): A1, A2, A3, A5, B1 passed; **A4 failed on two assertions that both concern the single object `AiRoot\dPai`** (expected `AutoInherited = True`, observed `DiscretionaryAclPresent, DiscretionaryAclProtected, SelfRelative`); A6 skipped (no Node.js); B2 = 43 writable code objects (expected before `Setup-Server.ps1 -Apply`).

**Exact root cause.** On Windows Server 2025 the native OS path (`SetNamedSecurityInfo`) does **not** produce the combination *protected + auto-inherited*: a DACL written with the protected request comes back protected **without** `SE_DACL_AUTO_INHERITED`. Windows 11 does produce it (that is why the fixture passed on the developer machine). The fixture still *wished* `dPai` into that state and then asserted the wish. Everything else in the same fixture (unprotected+flag, unprotected without flag, protected without flag, ACE order, owners, effective permissions, link safety) passed on the VPS. This is a **fixture/representability assumption**, not a restore defect. It also means the earlier explanation ("flag-only is only for stale inherited ACEs") was incomplete: on a Windows that cannot create *protected + flagged* descriptors, a saved protected+flagged descriptor can only be restored without the bit. For a protected DACL there are no inherited ACEs, so the bit carries no permission semantics; every other property is restored exactly and the object is **reported** as flag-only.

**Permanent corrections (`Test-AclRollback.ps1`; product code unchanged except as noted in 11.7):**
* **Capability matrix (5a2).** The fixture establishes each state, reads the native descriptor back and records what was achieved: unprotected+flag, unprotected without flag, protected without flag (all REQUIRED; failure = FAIL) and protected+flag (tried by three native methods in turn, e.g. OS path with the protected request, flag first then protect, flag first then `icacls /inheritance:d`). The matrix is printed as INFO lines in the log.
* **Expectations come from captured originals, never from wishes (5b).** Every object's descriptor is captured before the mutation by three independent readers (the tool's reader, `icacls /save`, and the .NET owner reader) and the restore is verified against those captures: ACE order, SIDs, masks, flags, protection, owners, and the flag/protection state each object had **when captured**. A difference is accepted only for a protected+flagged original, only if ACEs/masks/SIDs/order/protection are identical, only if the flag is the sole difference, and only if the restore **reported** that object as flag-only.
* **Synthetic protected+flagged descriptor (5e).** Where Windows cannot create the state, a saved descriptor in that state is edited into a real backup set (hash refreshed) and restored. Asserted: ACEs, masks, SIDs, order and **protection** identical; if (and only if) the bit differs it is reported as flag-only; an exact restore reports nothing. The test passes in both capability situations and prints which one occurred.
* **No silent success.** The test body and the privileged section carry completion sentinels (an exception, early exit or incomplete section is a FAIL); the abort handler records the error as a FAIL; every restore is asserted against the captured values, not only against the restore's own internal verification.
* **Simulation of the observed Server 2025 behaviour.** `-SimulateProtectedFlagUnrepresentable` (OS path + protected request returns no flag; no other method produces it), `-SimulateNoFlagOnCreate` and `-SimulateWindowsServer2025` (both) run the **same fixtures and assertions**; the simulated run reproduces the VPS observation exactly (`DiscretionaryAclPresent, DiscretionaryAclProtected, SelfRelative`).
* **Mutation tests prove the tests are not vacuous** (temporary copies, product code mutated): DACL restore skipped → fails; DACL restore skipped **and** the product's own verification disabled → 14 independent assertions fail; reader regressed to the re-ordering .NET view → fails.
* **Other environment-dependent assertions converted to recorded observations** (the product's safety is asserted separately on the product's own behaviour): that `icacls /T` follows junctions, that `icacls` without `/T` does not, and that robocopy's old flags destroy uploads.

### 11.9 A6 permanently: Node security regression
* **CI:** the regression is a mandatory step of `checks.yml` (job *Dependency audit*), which the staging deploy requires; the regression itself asserts that step exists (57 checks, negative-tested).
* **VPS:** `Invoke-AdminValidation.ps1` uses Node.js from PATH; else the **Talimi-only portable runtime** `C:\Talimi-Staging\tools\node` after `Get-PortableNode.ps1` has re-verified its record (version and node.exe hash); else, with `-InstallPortableNode`, it provisions it. Provisioning: pinned Node `v22.22.3` win-x64 zip, **SHA-256 pinned in the script and also compared to the official `SHASUMS256.txt`** (the value was computed independently and matches), zip-slip-safe extraction, destination restricted to `C:\Talimi-Staging\tools`, no installer, no PATH/registry/environment change, no service, nothing for CPA or IIS; a tampered archive is refused before extraction; an existing runtime that no longer matches its record is refused, never reused silently. Without Node it reports `A6 SKIPPED ... NOT EXECUTED ... NOT a pass`; `-RequireNode` turns that into a FAIL. Trust note: the PGP signature of `SHASUMS256.txt` is not verified; the pinned hash in this reviewed repository is the anchor.
* `Test-PortableNode.ps1`: 12 checks (refusals, tampered archive, missing archive, zip-slip, genuine install, version, record, the portable runtime executes the Talimi regression, idempotent reuse, mismatching record refused, no PATH/registry change).

### 11.10 Evidence and what remains unverified
| Suite (offline, this machine) | Result |
|---|---|
| `Test-AclRollback.ps1` — Windows 11 default | 68 PASS, 0 FAIL, 2 SKIP (Administrator) |
| … `-SimulateNoFlagOnCreate` / `-SimulateProtectedFlagUnrepresentable` / `-SimulateWindowsServer2025` | 68 PASS, 0 FAIL, 2 SKIP each |
| `Test-DeployBackend.ps1` | 13 PASS |
| `Harden-TalimiPool.ps1 -SelfTest` | 20 PASS |
| `Test-PortableNode.ps1` | 12 PASS |
| `security-regression.mjs` | 57 PASS (+ negative tests) |
| 17 PowerShell scripts / 6 workflows | 0 parse errors / parse OK |
| Mutation tests (3) | all caught |

**Not verified and NOT claimed:** the elevated run on the real Windows Server 2025 (owner write, native `icacls /restore`, 9a/9b/9c, the real-OS behaviour of A4/A4b). Local non-elevated results are not a final success; the VPS run must pass. Also unverified: workflows, artifact digest, Vercel flow, `mysqldump` restore. **CPA `Users`-read (and `IIS_IUSRS` write) exposure remains an unresolved isolation blocker; full CPA isolation is not achieved. Verdict: NO-GO.**

### 11.11 VPS `Setup-Server.ps1 -Apply`: ACL backup wrote `alimi-Staging` — root cause, permanent fix, safe recovery and resume

**What happened (reported).** `-Apply` failed in the backup step: `acl.txt names objects outside 'Talimi-Staging' (first: alimi-Staging)`. The first bytes of `C:\Talimi-Admin\acl-backup\original\acl.txt` were `FF-FE-61-00-6C-00-69-00...` (UTF-16LE with BOM, but starting with `a`). By then only the three `C:\Talimi-Admin` folder ACL steps and the creation of `svc-talimi-worker` had run; **no ACL of the Talimi tree had been changed** (those steps come after the backup).

**Exact code-level root cause.** `New-AclBackup` built every entry name with `$p.Substring($parent.Length + 1)`, where `$parent = Split-Path $rootFull -Parent`. That is only correct when the parent has no trailing separator. For a root directly under a drive, `Split-Path 'C:\Talimi-Staging' -Parent` is `C:\` (length 3, already ending in `\`), so `Substring(4)` skipped one character too many: `Talimi-Staging` became `alimi-Staging` for **every** entry, not only the first. The text was written correctly as UTF-16LE (the encoding was never the problem); the name was wrong before it was encoded. Every previous test used a parent under `%TEMP%` (no trailing separator), so none could see it; reproduced here with a `subst` virtual drive. The validator did its job and failed closed, but two design weaknesses made the outcome worse: the set was written **directly into the final `original` folder** (so a failed validation left an invalid `original` behind), and `Setup-Server.ps1` had no memory of a partial run.

**Permanent fixes (`AclTools.ps1`, `Setup-Server.ps1`, `Restore-TalimiAcl.ps1`):**
* `Get-RelativeName` computes names for drive-root and ordinary parents (tested for `C:\`, `C:\x`, paths with spaces; refuses a path that is not below the parent). The old formula no longer exists (a static check forbids it).
* **A backup is built in `<dir>.partial-<id>`, validated completely, and only then renamed** to its final name. Validation = raw-byte check of `acl.txt` (UTF-16LE with BOM FF-FE, even length, no NUL/replacement characters), strict name/SDDL pair parsing, unique names, first entry equals the root name exactly, every name under the root, every `owners.csv` path maps to exactly one entry and back, manifest fields and both SHA-256 hashes, **and a cross-check of every entry against the live tree** (object exists, is not a link, live DACL equals the saved one, owner equals the live owner). On any failure the incomplete set is **kept** as `<dir>.failed-<time>` and the final name is never created; nothing is deleted, overwritten or repaired.
* **Recovery without touching the bad backup.** `baseline.json` names the validated rollback baseline. If an existing `original` is invalid it is left byte-for-byte untouched and a separate, fully validated `recovery-<time>` backup is created (refused if the ACL phase already started, because a backup of a modified tree is not a baseline). A diagnostic cross-check compares the new backup descriptor by descriptor with the invalid attempt to show whether the tree is unchanged since the failure. A baseline that no longer matches its pointer is refused, never replaced. `Restore-TalimiAcl.ps1` restores from the baseline named by `baseline.json`.
* **Resumable, honest setup.** `C:\Talimi-Admin\setup-state.json` records seven phases (accounts, admin-lock, backup, acl-changes, owners, scripts, tasks). Re-running `-Apply` resumes: the validated baseline is reused, idempotent steps re-run. `complete` is written **only** by `Complete-SetupState`, which throws unless every phase is done; any failure prints `SETUP INCOMPLETE - failed in phase ...`, records the failure and exits 1. The dry run prints the previous attempt's state and the backup plan (`reuse / adopt / create-original / recover / BLOCKED`).
* **Service-account passwords.** Setup no longer prints, logs or stores a password: a new account gets a random password that is discarded, with an instruction to set one you control (`Set-LocalUser -Name ... -Password (Read-Host -AsSecureString)`). Existing accounts, including `svc-talimi-worker` with its rotated password, are kept untouched. (The password that was printed by the failed run was exposed in the console; rotating it was correct. Do not paste secrets into chats or tickets.)
* **CPA and the Laravel junction.** Unchanged and re-verified: only `C:\Talimi-Staging` and `C:\Talimi-Admin` are touched, the exact `public\storage` link is the only link allowed and is never entered, `Test-DeployBackend.ps1` (13) and the 65-check security regression (no IIS/CPA/service/SQL commands, appcmd only on `$Pool`/`$Site`, no recursive icacls) still pass. CPA `Users`-read exposure is still an unresolved isolation blocker.

**Tests (offline).** `Test-AclRollback.ps1` section 3b uses a `subst` drive so the backup root's parent is a real drive root, and checks the **actual bytes** (FF-FE-54-00-61-00, an independent decode gives `Talimi-Test`), every entry against an independent path computation, owners, manifest and hashes, restore compatibility (dry run resolves everything) and an exact restore; 3c covers an invalid original (VPS-style: names truncated, hashes consistent): plan only changes nothing, a separate validated baseline is created, the original is unchanged (size, hash, timestamp), the pointer records the reason, resume reuses it, a modified baseline is refused, an invalid original after the ACL phase is refused, a valid original is adopted, and a failed backup leaves `original.failed-*` and no `original`; 3d covers the state machine (completion refused until all phases done, failure bounded, resume keeps done phases, no secrets in the file, no password output in the script). Mutation test: the old formula reinstated → the suite fails closed (backup refused, incomplete set kept).

**Exact VPS recovery and resume (nothing here modifies `original`):**
```powershell
# 0. Update the VPS checkout to the pushed fix commit, then:
Set-Location "C:\Talimi-Staging\source\deploy\windows"
.\Invoke-AdminValidation.ps1 -InstallPortableNode      # must exit 0 (A4/A4b now include the drive-root backup regression)
.\Setup-Server.ps1                                      # DRY RUN: expect "ACL backup plan: recover -> ...\recovery-<time>" and that 'original' is INVALID and kept
.\Setup-Server.ps1 -Apply                               # RESUME: validated recovery backup, then the remaining phases
Get-Content C:\Talimi-Admin\setup-state.json            # status must be "complete"
.\Restore-TalimiAcl.ps1                                 # dry run: shows the baseline in use (the recovery set)
```
Do not delete, rename or edit `C:\Talimi-Admin\acl-backup\original`; it stays as evidence and `baseline.json` records why it is not used. Stop conditions: `Invoke-AdminValidation` exit ≠ 0; the plan says BLOCKED; the cross-check reports the tree differs from the failed attempt (review first); `SETUP INCOMPLETE` (read the reason, fix, re-run to resume).

**Not verified:** `Setup-Server.ps1 -Apply` itself was not executed (it needs the real `C:\Talimi-*` tree and Administrator); its blocks (name computation, validated backup, baseline recovery, state machine) are tested; the elevated run on the real Windows Server 2025 must still pass. Verdict remains **NO-GO**.

## 12. IIS pool hardening failure on the VPS: rollback defects fixed, pool-stop cause still open (2026-11-18)

Status unchanged: **NO-GO**. This section supersedes the state-file / rollback descriptions in sections 8-10 (`pool-hardening-state.json` is no longer used). Nothing below was run on the VPS; no `-Apply`, no IIS restart, no change to CPA or Production. Results are offline (a simulator of appcmd + applicationHost.config, disposable folders under `%TEMP%`).

### 12.1 What the VPS showed
`Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle` -> API HTTP 503, `Talimi-Staging` pool **Stopped**; the rollback set `manualGroupMembership=false` but also set the anonymous identity to **IUSR**, and did not start the pool. Recovered by hand (pool started, site-level anonymous identity cleared to an empty user name). Verified state afterwards: pool Started, anonymous identity empty, `/up`, `/api/v1/plans`, `/talimi-health.txt` all HTTP 200.

### 12.2 Root cause, split into PROVEN (from the code) and NOT PROVEN
| # | Finding | Evidence |
|---|---|---|
| 1 | **Wrong IUSR on rollback (proven).** The old script re-used `pool-hardening-state.json` of an EARLIER, completed run. When a second run had nothing to change for the anonymous identity it kept `anonymousChanged=true, anonymousUserName=IUSR` from that earlier run; the rollback then wrote IUSR back although the site had been on the pool identity before the failing run. | old lines 289-298 / 181-187; scenario 3 of Test-IisHardening.ps1: a legacy state file containing IUSR is ignored |
| 2 | **Effective vs site-scoped config (proven).** The old code read the MERGED anonymous identity (`appcmd list config`), so "inherited IUSR", "site override with empty user name" and "site override IUSR" looked alike and "no override" could never be restored. The new snapshot reads `<location path="Talimi-Staging">` in `applicationHost.config` and restores "no override" with `appcmd clear config ... /commit:apphost`, an override attribute by attribute. | IisHardening.ps1 `Get-IisSnapshot`, `Restore-IisSnapshot` |
| 3 | **Rollback never started the pool or checked health (proven).** It set two values and exited 0. A pool stopped by WAS stayed stopped (HTTP 503). | old `Restore-FromState` |
| 4 | **Health loop (proven).** Fixed 15 s sleep, 6 tries, any exception -> sleep; no pool-state awareness, no distinction between "starting", "Stopped" and "wrong content". | old lines 300-313 |
| 5 | **Why WAS stopped the pool (NOT PROVEN).** With `manualGroupMembership=true` the worker token no longer contains `IIS_IUSRS`. A worker that cannot read/write a path it needed through that group (PHP temp/session/log/extension directories, binaries) crashes repeatedly; WAS **Rapid-Fail Protection** (5 crashes in 5 min by default) then stops the pool and HTTP answers 503. This is the most likely mechanism, but the System/Application/HTTPERR events from the VPS were not available, so it is a hypothesis. | needs `Collect-IisDiagnostics.ps1` output from the VPS |

### 12.3 What changed (all in `deploy/windows`)
* `IisHardening.ps1` (new library): exact snapshot/restore of pool + site apphost location, per-run immutable record `C:\Talimi-Admin\iis-backup\runs\run-<id>.json`, `Ensure-PoolStarted` (bounded wait, at most 2 explicit `start apppool Talimi-Staging`), `Test-TalimiHealth` (bounded retries of `/up`, `/api/v1/plans`, the safe static asset with exact content; stops early if the pool is seen Stopped), `Invoke-IisRollback` (restore -> compare snapshot to live -> start pool -> health), `Get-IisDiagnostics`, `Get-PhpIniPaths`, `Get-AccessLoss`.
* `Harden-TalimiPool.ps1`: apply and rollback now use the library. The legacy shared state file is not read. **Refuses to change anything unless the site is healthy now.** New preflight 5c (differential): lists paths where the pool token would LOSE read/write once `IIS_IUSRS` is gone (PHP directories taken from `php.ini` plus Talimi paths); a loss fails the preflight (exit 3) for the full mode.
* Exit codes: 0 ok | 1 refused, or failed but restored and healthy | 2 **CRITICAL** (site still unhealthy after rollback: message with pool state, remaining config differences, health, diagnostics file, exact recovery commands) | 3 preflight failed.
* `Collect-IisDiagnostics.ps1` (new, read-only): pool settings, worker processes, WAS/W3SVC/FastCGI/Application Error events, HTTPERR tail.
* Scope: every write names `Talimi-Staging` only (`Assert-TalimiScope`); nothing reads or touches CPA, bindings, other pools/sites, services.

### 12.4 Tests (offline)
`Test-IisHardening.ps1`: 42 PASS / 0 FAIL against the simulator, covering: stale-state rollback no longer writes IUSR; override present/absent/IUSR/empty restored exactly (incl. `clear config`); CPA pool + site byte-identical before and after; pool that stops at the recycle (transient: recovered by the bounded start; persistent: rolled back and restarted); health-check failure (bounded, rolled back); successful rollback verified (config identical, pool Started, all endpoints OK); rollback that cannot heal -> outcome `critical`, exit 2, diagnostics file; baseline-unhealthy run refused with no write; start/health retry counts bounded (waits counted, never slept). Also in `Invoke-AdminValidation.ps1` (A5b) and `security-regression.mjs` (72 checks).

### 12.5 Safe VPS validation procedure (nothing here changes IIS until step 5, and step 5 needs separate approval)
```powershell
# Administrator PowerShell on the VPS, after updating the checkout to the pushed fix commit
Set-Location "C:\Talimi-Staging\source\deploy\windows"
.\Invoke-AdminValidation.ps1 -InstallPortableNode      # A5b must PASS; must exit 0
.\Collect-IisDiagnostics.ps1 -SinceMinutes 1440 -OutFile C:\Talimi-Admin\iis-backup\diag-before.txt    # READ-ONLY: find the WAS event that stopped the pool (ids 5002/5009/5010/5011/5057/5059)
.\Harden-TalimiPool.ps1                                 # DRY RUN: preflight incl. 5c. Anything listed under "would LOSE" must be fixed first
.\Harden-TalimiPool.ps1 -AnonymousOnly                  # DRY RUN of the smaller step
```
5. (only after review of the diagnostics and the 5c list, and explicit approval): `.\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle` first; the full mode only when 5c is clean. Expected on success: exit 0 and a `runs\run-<id>.json` with status `validated`. Expected on failure: exit 1 (restored, healthy) or exit 2 (CRITICAL: follow the printed recovery commands).
Stop conditions: A5b FAIL; the diagnostics show a different cause than the access loss; preflight 5c lists paths; the run is refused because the site is unhealthy.

### 12.6 IIS recovery (manual, Talimi pool only)
```powershell
$a = "$env:windir\System32\inetsrv\appcmd.exe"
& $a list apppool "Talimi-Staging" /text:state
& $a set apppool "Talimi-Staging" /processModel.manualGroupMembership:false     # only if the run record says it was false
& $a start apppool "Talimi-Staging"
# anonymous identity: read "before.anonOverride/anonAttributes" in C:\Talimi-Admin\iis-backup\runs\run-<id>.json
#   anonOverride=false -> & $a clear config "Talimi-Staging" -section:system.webServer/security/authentication/anonymousAuthentication /commit:apphost
#   anonOverride=true  -> set each recorded attribute: & $a set config "Talimi-Staging" -section:system.webServer/security/authentication/anonymousAuthentication /userName:<recorded> /commit:apphost
# NEVER set IUSR unless the record says it was the explicit original value.
```
Then check `/up`, `/api/v1/plans`, `/talimi-health.txt` (all 200).

### 12.7 Not verified
Real `appcmd clear config ... /commit:apphost` and the empty `/userName:` syntax on Windows Server 2025, the actual WAS reason for the stop, and the whole flow on the VPS. Verdict remains **NO-GO**.

## 13. Staging gate resolution plan: B9 (write) vs B4 (read), read-only VPS validation, prerequisites (2026-11-19)

Status: **NO-GO**. Review only: nothing was run on the VPS from this workstation (no IIS, no `C:\Talimi-Staging`, no CPA access), no ACL/IIS apply, no install, no database change, no secret read. Evidence below is what the server owner/admin supplied earlier (sections 6, 9, 12) plus read-only `gh`/`git` calls.

### 13.1 B9 versus B4 (different harm, different fix)
| | B9 | B4 |
|---|---|---|
| Exposure | `BUILTIN\IIS_IUSRS:(F)` on `C:\inetpub\wwwroot\NOA` | `BUILTIN\Users` Read on the CPA folder and `web.config` |
| Harm | **Integrity/availability**: PHP running in a Talimi pool can modify/replace CPA files, plant a web shell, delete | **Confidentiality**: Talimi code, the deploy account and the worker account can read CPA config and secrets |
| Who holds it | every pool whose token carries `IIS_IUSRS` (default). `Talimi-Staging` reported `ApplicationPoolIdentity`, `manualGroupMembership=false` => **active today** | every Talimi identity (pool, `svc-talimi-deploy`, `svc-talimi-worker`) via `Users` |
| Talimi-only mitigation | `manualGroupMembership=true` drops write to read **for the Talimi pool only**. Tried on the VPS: WAS 2307 (generated pool config unreadable without `IIS_IUSRS`) -> 5203 -> Rapid-Fail 5002 -> HTTP 503; reverted. **Not working today**; an unapplied, unvalidated prototype exists (section 12 and `Fix-PoolConfigAccess.ps1`, uncommitted) | none. No Talimi-side setting removes `Users` |
| Real fix | CPA-side ACL correction (13.3) or separate VM (13.2) | same |
Other pools that are IIS_IUSRS members keep B9 regardless of Talimi. A signed risk acceptance documents the risk; it does **not** remediate it and is not a GO condition by itself.

### 13.2 Recommendation A (preferred): separate VM / Windows Server instance for Talimi
Full isolation: no shared `IIS_IUSRS`, no shared `Users` grants, no shared config path, separate disk, firewall, backups, credentials. The current host stays CPA-only. Needed: a new VM with IIS + URL Rewrite + PHP + MySQL access, DNS/TLS for `api-staging.talimi.co`, re-run `Setup-Server.ps1` (dry run, then approved `-Apply`) there. It also removes the `C:\inetpub`/WAS-config sharing problem of section 12. Cost/time is the only drawback.

### 13.3 Recommendation B (only if A is refused): CPA-owner-approved targeted ACL remediation
Procedure is section 6.4 (add exact CPA pool identity RX, M only on CPA's own upload/cache/log folders, test, **then** remove `IIS_IUSRS` and `Users` from the NOA path, restrict `web.config`/secret files, smoke test, rollback = saved ACL). Additional documentation required before the owner signs:
* **Affected CPA permissions**: remove `BUILTIN\IIS_IUSRS` (F) and `BUILTIN\Users` (R) on `C:\inetpub\wwwroot\NOA`; add `<CPA pool identity>` RX (+ M on named subfolders); `IUSR` RX on the public folder only if CPA serves anonymous static files. Nothing else, no IIS/site/binding/certificate/database change.
* **Owner approval (written)**: CPA owner approves the exact `icacls` command list, the maintenance window, the backup location they control and the rollback.
* **Backup**: `icacls C:\inetpub\wwwroot\NOA /save <owner-controlled>\noa.acl /t /c` + owner of each folder recorded; ACL-only (CPA data is untouched).
* **Rollback**: `icacls C:\inetpub\wwwroot /restore <file>`; restore owners if changed; re-run CPA smoke test.
* **Verify CPA unchanged**: before and after, owner-run: home page + login + one report + one upload + one scheduled/background function; same HTTP status and body size; IIS site/pool state and CPA event log show no new errors; `Get-Acl` diff limited to the listed ACEs; Talimi `Audit-Isolation.ps1` then shows `none` for all Talimi identities.
Risk: CPA is a tax application whose owner may be unable to test every function; any CPA regression is the CPA owner's decision to accept. Therefore A > B.

### 13.4 Read-only validation on the actual VPS (authorised admin; run committed scripts only, install nothing)
```powershell
# 1. identities, token memberships, effective access (reads only: Get-Acl, Get-LocalGroup*, appcmd list)
cd <repo>\deploy\windows
.\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config' -OtherPools '<cpa pool name>' | Tee-Object C:\Talimi-Admin\audit-isolation-$(Get-Date -f yyyyMMdd).txt   # exit 2 = write exposure (B9), 1 = read only (B4), 0 = none
# 2. every pool: identity and group membership setting (list verbs only)
& "$env:windir\system32\inetsrv\appcmd.exe" list apppool /text:name,processModel.identityType,processModel.userName,processModel.manualGroupMembership
& "$env:windir\system32\inetsrv\appcmd.exe" list app /text:app.name,applicationPool
Get-LocalGroupMember -Group 'IIS_IUSRS'; Get-LocalGroupMember -Group 'Users'
# 3. who can touch CPA (display only, no /grant /remove /reset /save-to-CPA)
icacls C:\inetpub\wwwroot\NOA ; icacls C:\inetpub\wwwroot\NOA\web.config
# 4. live token of the Talimi and CPA workers (requests must have run once): owner + groups from the process list
Get-CimInstance Win32_Process -Filter "Name='w3wp.exe'" | ForEach-Object { $o = Invoke-CimMethod -InputObject $_ -MethodName GetOwner; "{0}  {1}\{2}" -f $_.ProcessId, $o.Domain, $o.User }
# 5. the Talimi pool's generated configuration (cause of the 2307/5203/5002 failure) and Windows Temp: display only
icacls C:\inetpub\temp\appPools\Talimi-Staging ; icacls C:\inetpub\temp\appPools\Talimi-Staging\Talimi-Staging.config ; icacls C:\Windows\Temp
.\Collect-IisDiagnostics.ps1 -SinceMinutes 1440 -OutFile C:\Talimi-Admin\iis-backup\diag-readonly.txt
```
"Can Talimi read/write CPA?" is answered by step 1: `WRITE` rows for `IIS APPPOOL\Talimi-Staging` = B9 confirmed; `READ` rows = B4 confirmed. Capture the output without secret values (ACLs and group names only). **Not measured so far:** the CPA pool identity, the live Talimi worker token and the exact effective rights; this workstation cannot measure them.

### 13.5 Talimi-only IIS/NTFS hardening sequence (each step needs separate approval; none run)
1. `Invoke-AdminValidation.ps1 -InstallPortableNode` (offline suites incl. A5b) -> exit 0.
2. Read-only 13.4, plus `Harden-TalimiPool.ps1` dry run (preflight must list its blockers; do not apply while any is open).
3. `Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle` (IUSR -> pool identity; keeps `IIS_IUSRS`).
4. `Setup-Server.ps1` dry run -> approved `-Apply` (Talimi tree ACLs, owners, accounts).
5. Resolve the WAS blocker for `manualGroupMembership=true` (pool config directory read access and Windows Temp dependency): only after the VPS diagnostics are reviewed; the prototype fix is unvalidated and its persistence across directory re-creation by WAS is unproven. If it cannot be made persistent without a broad grant on shared IIS directories, **report the blocker; do not widen rights**.
6. `Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle` (full) with automatic verified rollback.
7. Re-run `Audit-Isolation.ps1`. Steps 3-6 reduce B9 for Talimi only; B4 and other pools' B9 stay until A or B.

### 13.6 GitHub Free: safe repository/secrets strategy
Limits are as in section 1 (no rulesets/branch protection; environment protection not provable; no attestations; repository secrets readable by any writer's workflow). Strategy, in order of strength:
1. **Preferred:** upgrade the organisation to Team (branch protection on `staging`, environment required reviewers, deployment branch rules), then move the three Vercel secrets back to the `staging` environment.
2. Until then (does **not** remove the risk, only narrows it): the smallest possible writer list (audit collaborators; org base permission `read`), Vercel token scoped to the single project/team with the shortest expiry and rotated after the first deploy and whenever a writer leaves, `DEPLOY_ALLOWED_ACTORS` set to named accounts, no server/DB/provider credentials in GitHub at all (the backend deploy is pull-based: the server fetches with its own read-only token, the workflow only publishes artifacts and statuses), no self-hosted runner, no secrets in `pull_request` workflows, workflow files changed only by reviewed commits.
3. Do not store production secrets in the repository at any plan level.

### 13.7 `statuses: read` startup fix
Root cause (read from the files): the reusable `_deploy-staging.yml` backend job requests `statuses: read` (line 108) but the callers did not grant it, so GitHub rejects the run before any job exists. The working tree adds exactly that one line to `staging-deploy.yml` (91) and `staging-rollback.yml` (72) and nothing else. **`origin/staging` (91a0b1e) still lacks it and the latest `Staging Deploy` run on 91a0b1e is `startup_failure`** (`gh run list`, 2026-11-18). Not yet live-proven; it needs a reviewed commit + push (separate approval).

### 13.8 Exact prerequisites for the first safe staging deployment
1. **Isolation decided and effective:** option A (separate VM, preferred) or B (13.3) completed and `Audit-Isolation.ps1` showing `none` for all Talimi identities. Risk acceptance alone does not satisfy this.
2. 13.4 output (no secrets) reviewed; B10 measured.
3. Talimi hardening 13.5 applied and validated on the VPS (or on the new VM), including a healthy pool and the rollback proven.
4. GitHub: plan decision (13.6); the three Vercel repository/environment secrets created; `DEPLOY_ALLOWED_ACTORS` and `allowed-actors.txt` set; `statuses: read` fix pushed and a dry run no longer `startup_failure`; artifact `digest` shown (B6).
5. Server setup: `Setup-Server.ps1 -Apply` complete, server token created, `mysqldump` restore test passed, Pull-Deploy and Recycle task created only then (B5).
6. First dry-run deploy green end to end (B7); production stays disabled (B8).

### 13.9 Owner approvals required
CPA owner: B9/B4 decision (A, or the written 13.3 command list + window + backup + smoke test). Infrastructure owner: VM for option A. Org owner: GitHub plan (or written, time-limited interim acceptance of B1/B2 — acceptance is not remediation). Server admin: each of 13.5 steps 3-6 and the 13.4 read-only run. Repository admin: `statuses` push, secrets, actor list.

## 14. Decision: both applications stay on the shared VPS; CPA folder isolation (2026-11-19)

Supersedes the "separate VM preferred" recommendation of 13.2 for planning purposes (the VM remains the stronger isolation; it is not required for this plan). Full design, safeguards, sequence and honest limits: **docs/release/CPA-ISOLATION.md**. Summary: B9 and B4 both come from broad grants on the CPA folder (`IIS_IUSRS` Full, `Users` Read), so the fix is a CPA-owner-approved, link-safe ACL change on `C:\inetpub\wwwroot\NOA` only (remove the four broad principals, add the CPA pool identity with Read/Execute and Modify only on owner-listed directories), implemented in `Isolate-CpaAcl.ps1` with a validated backup, independent verification, CPA and Talimi health checks and a verified rollback. It changes no IIS setting, no shared Windows/IIS folder and not Talimi (so the failed `manualGroupMembership=true` experiment is no longer needed to protect CPA). Tested offline on disposable folders only (`Test-CpaIsolation.ps1`); **not applied, not measured on the VPS**. Verdict remains **NO-GO**.
