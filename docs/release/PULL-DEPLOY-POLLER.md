# Pull-Deploy poller: behaviour, install and recovery

`Invoke-PullDeploy.ps1` runs every minute as scheduled task `\Talimi\Pull-Deploy` (account `svc-talimi-deploy`). It never runs workflow code; it
only downloads the run's `backend-release` artifact and hands it to the fixed, admin-owned `Deploy-Backend.ps1`.

## What went wrong in "Staging Deploy #19"

The poller wrote the run id to `releases\seen-runs.txt` as soon as it saw the run **in progress**. At that moment the build job had not uploaded
`backend-release` yet, so the poller exited 0. Every later poll skipped the run for good, nothing was ever reported, and the workflow's
"wait for the server" step timed out after 30 minutes.

## Second defect: "Cannot index into a null array" (Staging Deploy #21)

The artifact download used `Invoke-WebRequest ... -MaximumRedirection 0` and read the redirect from `$_.Exception.Response.Headers['Location']`.
On **Windows PowerShell 5.1** (what the VPS runs) a 302 with `-MaximumRedirection 0` throws an `InvalidOperationException` whose `.Response` is
`$null`, so the lookup indexed `$null`: "Cannot index into a null array". It was treated as transient, retried 5 times and then reported.
(Reproduced on 5.1 against a loopback HTTP server; `Test-PullDeploy.ps1` keeps that reproduction as a test.)

Now (`PullDeployState.ps1`):
* `Get-ArtifactRedirect` uses `HttpWebRequest` with `AllowAutoRedirect = $false`, which returns the 3xx response normally, headers included.
  It sends the `Authorization` header to `api.github.com` only. Non-redirect answers, 4xx/5xx, missing `Location` and network failures (DNS, TLS,
  refused, timeout, dropped connection - no response at all) become clear errors such as `HTTP 404` or `network error (ConnectFailure)`.
* `Save-SignedUrl` downloads the signed URL with **no** Authorization header, 60 s / 120 s timeouts, at most 3 redirects, never changing the
  URL scheme, and deletes any partial file on failure. The poller still requires the signed URL to be `https://`.
* The digest is extracted with `[regex]::Match` (no reliance on `$Matches`) and the downloaded bytes are still hashed against the digest GitHub reports,
  then `backend.zip` against `meta.json`, plus every other gate.
* `Protect-LogText` runs over every log line and every commit-status description: URLs (signed URLs and their `sig=` query strings), the token itself,
  `Bearer ...` values and `ghp_` / `github_pat_` shaped strings are replaced. Error messages from the helpers carry only a status code or network status.

## Third defect: first deployment FAILED, no `deploy-*.log` (Staging Deploy #23)

Facts from the VPS: run claimed, `Deploy-Backend.ps1` exit 1, `history.jsonl` present, no `deploy-*.log`, `migrated=false`, no backup, no `current.json`.
I could not look at the server, so this is what the code and the Windows PowerShell 5.1 reproductions show:

1. **The log could be lost.** The old `Say` wrote to the console first and the log second, and the error handler used `Say` too. If the console
   sink fails (`The handle is invalid` in a process without a console, e.g. under a batch logon) the first `Say` throws before the log file is ever
   created, the handler's `Say "ERROR: ..."` throws again, `finally` still writes `history.jsonl` (result FAILED, `migrated=false`, `backup=""`), the script
   ends with a raw error and exit 1: exactly the evidence of #23. Reproduced in `Test-DeployDiagnostics.ps1`.
2. **Failures before the main `try` had no handler at all** (libraries, guards, paths, `.env`, `deploy.lock`): raw PowerShell error, no `DEPLOY_RESULT`.
3. **`deploy.lock` lives in `C:\Talimi-Staging`, where the deploy account cannot create files** (only `pull.lock` had been fixed by hand). Every attempt
   failed there with the misleading text "Another Talimi deployment is running", outside any handler.
4. **The poller dropped the reason.** It kept only the `DEPLOY_RESULT` line, and `$ErrorActionPreference = 'Stop'` turns any stderr line of the child into a
   terminating error in Windows PowerShell 5.1, which replaced the child's real result with raw error text.

Which of 1 and 3 hit #23 cannot be decided from here; both are fixed, and the next failure explains itself.

Fix:
* `Deploy-Backend.ps1`: the reporting helpers depend on nothing else. Console, deploy log and a fallback log (`releases\deploy-early-*.log`, then the
  profile temp folder) are independent sinks; none can hide a message or stop the deployment. Everything now runs inside one `try`; the outer `catch` prints
  `DEPLOY_ERROR=stage=<stage>; <ExceptionType>; <sanitized message>` (no `.env` value, token or URL), records `FAILED_EARLY` in `history.jsonl`
  (new fields `stage`, `error`), prints `DEPLOY_RESULT=FAILED_EARLY;PREVIOUS=` and exits 1. Stages: load-libraries, guards, paths, env, lock, start,
  baseline-copy, expand-release, sync-files, caches, migrate-status, migration-gate, backup, migrate, release-marker-and-pool, verify, record.
  A held lock and a permission problem now have different messages (the latter names the file and the `icacls` fix).
* `Invoke-PullDeploy.ps1`: before it claims a run it checks that `deploy.lock` can be opened (a permission problem **defers** the run with a pending status
  that says what to fix; the same run continues afterwards). The child's output is collected under `Continue`, sanitized, saved as
  `deploy-logs\pull-run-<run id>.output.log` on failure, and the GitHub status and `pull-deploy.log` carry the result and the one-line reason.
* `Setup-Server.ps1` creates `deploy.lock` and grants the deploy account Modify on that file.
* Unchanged: migration approval gate, baseline, backup verification, rollback of FILES, "current.json only after health + log scan", digest checks.

## Run lifecycle now

| State | When | Written to `seen-runs.txt`? | Reported to GitHub (`talimi/staging-backend`) |
|---|---|---|---|
| deferred | artifact not uploaded yet, or CI jobs / migration gate still running, or a transient GitHub/network error | **no** (looked at again next poll) | `pending run=ID waiting for ...` once; no spam |
| rejected | a provenance check failed (actor, branch, fork, digest, baseline, migration list, run older than 90 min ...), a CI job finished without success, or 5 transient errors | yes (never retried) | `failure run=ID <reason>` |
| claimed | everything verified, next step is `Deploy-Backend.ps1` | yes, written **and read back before** the deploy starts; if it cannot be written nothing is deployed | `pending run=ID deploying` |
| deployed / failed | `Deploy-Backend.ps1` finished | already recorded | `success ... prev=` / `failure ... failed: <server result>` |

* A run that never produces an artifact cannot wait forever: check 4 rejects it after 90 minutes and reports it.
* An older deferred run does not block a newer ready run; at most **one** deployment happens per poll, oldest first.
* Single instance: `pull.lock` is opened exclusively. A busy lock is logged and skipped. A lock that cannot be opened (permission) is logged as
  `CANNOT OPEN ...`, exit code 1 (visible in Task Scheduler). Task Scheduler also has `MultipleInstances IgnoreNew` and a 40-minute limit, which releases a hung instance's lock.
* A poll that fails (GitHub unreachable, state folders not writable, `seen-runs.txt` unusable) logs `poll failed: ...` and exits 1; it deploys nothing.
* Unchanged protections: server-side actor allow-list, staging-only head branch, artifact bound to the run and verified by digest, CI jobs + migration
  approval gate must have succeeded, verified/bootstrap baseline, every pending migration approved, verified backup before migrating, rollback requires a staging release tag.

Log: `C:\Talimi-Staging\deploy-logs\pull-deploy.log`.

## Install (admin, on the VPS, after approval; nothing here is run by the repo or by CI)

1. Copy the reviewed files from the repo checkout `deploy\windows\` into `C:\Talimi-Admin\` (replace the old copies):
   `Invoke-PullDeploy.ps1`, `PullDeployState.ps1`, `MigrationGate.ps1`, `RestoreDrill.ps1`, `Deploy-Backend.ps1`
   (`Setup-Server.ps1` now copies `PullDeployState.ps1`, `MigrationGate.ps1` and `RestoreDrill.ps1` too; earlier setups lacked them).
   Admin-owned: `svc-talimi-deploy` must have **read** only on `C:\Talimi-Admin`.
2. Permissions of the deploy account (read-only check, nothing changes):
   ```powershell
   icacls C:\Talimi-Staging\pull.lock
   icacls C:\Talimi-Staging\releases
   icacls C:\Talimi-Staging\deploy-logs
   ```
   `svc-talimi-deploy` needs `(M)` on `pull.lock` and `(OI)(CI)(M)` on `releases` and `deploy-logs`. If `pull.lock` is missing or lacks it
   (`Setup-Server.ps1 -Apply` does this automatically): `icacls C:\Talimi-Staging\pull.lock /grant "svc-talimi-deploy:M"`.
3. Dry check as the deploy account is not needed: with the scheduled task still **disabled**, run once manually from an admin prompt
   (it only reads GitHub, and defers/rejects/deploys exactly like the task): `powershell -NoProfile -File C:\Talimi-Admin\Invoke-PullDeploy.ps1`
   then read the last lines of `pull-deploy.log`. Do this only when you actually want a pending run picked up.
4. Enable the task only with approval: `Enable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy'`. Pause: `Disable-ScheduledTask ...`.
5. Start the next Staging Deploy from `staging` (first `plan_only=true`). The log should show `run N deferred` while the build runs, then `claimed for deployment`.

## Recovery

* Run deferred for long: normal while the build job runs; it is rejected at 90 minutes with `run is too old`.
* "gave up after 5 transient errors": GitHub or the network was down; start a new Staging Deploy run.
* Run is in `seen-runs.txt` but nothing was deployed (the poller died between the claim and the deploy): check `releases\current.json` and
  `deploy-logs`; if the SHA was not deployed, cancel the GitHub run and start a new one. Do not edit `seen-runs.txt` unless an admin has verified that no deployment started.
* `CANNOT OPEN ...pull.lock (denied)`: fix the ACL as in step 2.

## Tests

`powershell -File deploy\windows\Test-PullDeploy.ps1` (also admin validation step A5f): the real poller runs against a mocked GitHub API and a fake
`Deploy-Backend.ps1` in temp folders. It covers artifact timing, deferral, bounded retries, recovery, duplicate runs, concurrent instances, lock and
permission diagnosis, and that baseline / bootstrap / migration-approval rejections are still final. No network, VPS, database or CPA is touched.
