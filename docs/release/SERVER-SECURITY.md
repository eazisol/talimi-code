# Server isolation design and one-time setup (Talimi staging VPS)

Nothing in this repo has been run on the server. Every command below is for an administrator to review and run.
Nothing here modifies, reads or references the CPA site, its app pool, bindings, certificate, files or SQL Server database.

## 1. Why the design changed

Findings: CPA `web.config` and Talimi `.env` are readable by `BUILTIN\Users`; `C:\Talimi-Staging\source\.git` and `tools` inherit "create folders/files" for Users.

**A local account cannot be kept out of `BUILTIN\Users`.** Any account `svc-talimi-deploy` is automatically a member, so any process running as it can read whatever Users can read, including the CPA `web.config`. Changing CPA's ACL is out of scope and forbidden, and a self-hosted GitHub runner executes arbitrary workflow/repo code as that account. Isolation of the runner therefore **cannot be guaranteed**, so the runner is removed.

New mechanism (isolated, pull-based):

| Concern | Before | Now |
|---|---|---|
| Where workflow code runs | self-hosted runner on the VPS | GitHub-hosted runners only; **no runner, no inbound port, no GitHub Actions service on the VPS** |
| What the VPS runs | repo scripts from the checkout | fixed scripts in `C:\Talimi-Admin` (admin-owned; deploy account read-only). Changing deployer logic needs an admin to re-copy it |
| Delivery | `git fetch` from runner workspace | `backend.zip` built on GitHub (composer already run), pulled by the server, SHA-256 + origin checked |
| Credentials on server | none | one **read-only** fine-grained GitHub token (see 4) plus `statuses: write` to report progress; `.env` as before |
| Elevation | scheduled task | unchanged principle: a parameterless SYSTEM task that can only recycle `Talimi-Staging`; deploy account may only *run* it |
| Admin rights for workflow code | none by design, but runner could read Users-readable files | none, and workflow code never touches the server |

Pull-deployer acceptance rules (`Invoke-PullDeploy.ps1`) are listed in **SECURITY-GATE.md section 2**: in-progress run of the staging deploy/rollback workflow on branch `staging`, actor in the server-side allowlist, run-bound artifact whose bytes match GitHub's digest, CI jobs succeeded, commit on `staging`, run < 90 min old, each run attempted once.

### Residual risk (honest)
See **SECURITY-GATE.md section 3**: PHP code that runs as a Talimi identity (the web app in the app pool, `artisan migrate`, the queue worker, any malicious dependency or commit) can read every file `BUILTIN\Users` can read, including the CPA `web.config`. Talimi tooling does not and must not change that; it needs a CPA-owner decision or a separate host.

## 2. Exact one-time setup (Administrator PowerShell, in this order)

```powershell
cd <repo>\deploy\windows

# V. ALWAYS FIRST (elevated, changes nothing): the full code + ACL + deploy-sync validation. Stop if the exit code is not 0.
#    The step-by-step activation with STOP conditions and rollbacks is docs/release/ACTIVATION-RUNBOOK.md.
.\Invoke-AdminValidation.ps1

# 0. See what exists today (read-only). Replace the CPA path with the real web.config path; this only READS ACLs.
.\Audit-Isolation.ps1 -OtherSitePaths 'C:\path\to\cpa\web.config'

# 1. Dry run: prints every command, changes nothing.
.\Setup-Server.ps1

# 2a. FIRST (needs approval): make anonymous requests run as the Talimi pool identity instead of IUSR (validated, auto-rollback).
#     Setup-Server.ps1 -Apply refuses until this is done, because removing IUSR from the tree would otherwise break the site.
.\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle

# 2b. Review the dry run, then apply. Missing accounts svc-talimi-deploy / svc-talimi-worker are created (standard users;
#    passwords shown ONCE); EXISTING accounts and tasks are kept untouched. A verified backup of DACLs AND owners goes to
#    C:\Talimi-Admin\acl-backup\original FIRST (never overwritten), then ACLs are restricted, scripts copied to C:\Talimi-Admin,
#    \Talimi\Recycle-Staging-Pool (SYSTEM) and \Talimi\Pull-Deploy (DISABLED) registered if absent.
#    Rollback: .\Restore-TalimiAcl.ps1 -Apply   (restores DACLs + owners and verifies)
.\Setup-Server.ps1 -Apply

# 3. Confirm
.\Audit-Isolation.ps1
```
Setup-Server.ps1 refuses any ACL target outside `C:\Talimi-Staging` and `C:\Talimi-Admin`.

**Undo ACL changes** (Talimi tree only): `.\Restore-TalimiAcl.ps1` (dry run) then `.\Restore-TalimiAcl.ps1 -Apply`. It restores DACLs **and owners** from `C:\Talimi-Admin\acl-backup\original` and verifies the result. The old command `icacls C:\Talimi-Staging /restore ...` was WRONG: `icacls /save` stores names relative to the parent, so a native restore must target the parent (`icacls C:\ /restore C:\Talimi-Admin\acl-backup\original\acl.txt`), and it never restores owners (not stored). Details: SECURITY-GATE.md section 10.

### What the ACLs become (Talimi only)
| Path | Who | Rights |
|---|---|---|
| `C:\Talimi-Staging` (inheritance off) | SYSTEM, Administrators | Full |
| | `IIS AppPool\Talimi-Staging`, svc-talimi-deploy, svc-talimi-worker | Read+Execute |
| | **Users, Authenticated Users, Everyone, IIS_IUSRS, IUSR** | **removed** (fixes inherited create-folder rights on `.git`, `tools`, `php83`, `git`, and any write on application code; `IUSR` gets Read/Execute on `public` only). Owner of the tree = Administrators. The pool never has write on code, only on `storage` and `bootstrap\cache` (see SECURITY-GATE.md section 9) |
| `backend\storage`, `backend\bootstrap\cache` | pool, deploy, worker | Modify |
| `backend` (code) | deploy | Modify (pool and worker cannot change code) |
| `backend\.env` (inheritance off) | SYSTEM, Administrators Full; pool, deploy, worker **Read** | nobody else |
| `backend\public\web.config` | deploy account | **Deny** write/delete/ACL |
| `backups` (DB dumps) | SYSTEM, Administrators, deploy | no Users |
| `releases`, `deploy-logs`, `logs` | deploy (logs: worker too) | Modify |
| `C:\Talimi-Admin` | SYSTEM, Administrators Full; deploy | Read+Execute only |
| `C:\Talimi-Admin\secrets` | deploy | Read |

Before `-Apply`, confirm the IIS site works with these identities: the app pool identity is `IIS AppPool\Talimi-Staging`; static files use `IUSR` (granted on `public`). If PHP needs another folder, add it explicitly; never re-add Users.

## 3. Deny interactive/remote logon (recommended, manual)
Local Security Policy > Local Policies > User Rights Assignment: add `svc-talimi-deploy` and `svc-talimi-worker` to **Deny log on locally** and **Deny log on through Remote Desktop Services**. Scheduled tasks use "Log on as a batch job": if registering `Pull-Deploy` fails with a logon error, add `svc-talimi-deploy` to **Log on as a batch job** (and `svc-talimi-worker` for the queue tasks). Do not add either account to Administrators.

## 4. GitHub token for the server (once)
Create a **fine-grained personal access token** (resource owner: the `eazisol` organisation, one repository: `eazisol/talimi-code`, expiry 90 days, calendar a rotation reminder):
`Contents: Read`, `Metadata: Read`, `Actions: Read` (run, job and artifact lookups), `Commit statuses: Read and write`. Nothing else (no Administration, no secrets, no content write).
Store it (admin console, never in a ticket or chat):
```powershell
Set-Content -Path C:\Talimi-Admin\secrets\github-deploy.token -Value '<token>' -NoNewline -Encoding ascii
icacls C:\Talimi-Admin\secrets\github-deploy.token /inheritance:r /grant:r "SYSTEM:F" "Administrators:F" "svc-talimi-deploy:R"
```

## 5. Narrow elevation for IIS
`Recycle-Staging-Pool.ps1` takes no parameters and hard-codes `Talimi-Staging`; it runs as SYSTEM through task `\Talimi\Recycle-Staging-Pool`. Its security descriptor `D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;GRGX;;;<deploy SID>)` lets the deploy account start and query it and nothing else; the script lives in a folder the account cannot write. The account has no IIS administration rights and cannot touch the CPA pool.

## 6. Go-live of the deployer
1. GitHub repository secrets and the `DEPLOY_ALLOWED_ACTORS` variable as in `RELEASE.md`; put the same logins in `C:\Talimi-Admin\allowed-actors.txt` (admin-only file; no logins = nothing deploys). No server secret is stored in GitHub.
2. Enable the poller: `Enable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'`
3. Run **Staging Deploy** once manually. The first deploy saves a baseline copy of the live backend into `C:\Talimi-Staging\releases\baseline` (used for automatic file restore) and then proceeds.
4. Pause everything: `Disable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'`

## 7. Files changed in the repository
`deploy/windows/Setup-Server.ps1` (rewritten, dry-run default, Talimi-only guard), `Invoke-PullDeploy.ps1` (new), `Deploy-Backend.ps1` (artifact based, no git/composer/GitHub on the server), `Audit-Isolation.ps1` (new, read-only), `Install-BackgroundServices.ps1` (no ACL edits, runs scripts from `C:\Talimi-Admin`), `.github/workflows/_deploy-staging.yml` (self-hosted runner job replaced by artifact build + status wait).
