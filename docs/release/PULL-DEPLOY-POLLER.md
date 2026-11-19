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
