# First staging release: trusted migration baseline

Why this exists: a manual staging deploy has no "previous push", and the old fallback (`HEAD~1`) only compared with the newest
commit. Migrations added by earlier, never-deployed commits were not detected, not linted and not part of the approval. The
staging VPS had 4 pending migrations; `HEAD~1` could show at most the last commit's.

## How the baseline is decided now (fail closed)

| Situation | Baseline | If it cannot be established |
|---|---|---|
| A verified release exists | commit of the **latest annotated `staging-*` tag** whose message is "Staging release verified by run N" (created only after live verification) | the tag must be an ancestor of the commit being deployed, otherwise the run fails |
| No verified release (first release) | the `bootstrap_baseline_sha` you attest (derived from the real database, see below) | the run fails: nothing deploys without a baseline |

Never `HEAD~1`, never "the latest push". Three independent layers:

1. **Workflow** (`resolve-baseline.sh`, `detect-migrations.sh` with `REQUIRE_BASE=1`): all migrations since the baseline are listed, linted
   (destructive operations still need `approve_destructive_migrations`) and counted. The deploy is refused unless
   `approved_migration_count` equals that count. `plan_only=true` runs everything up to this point and deploys nothing.
2. **Windows deployer** (`Invoke-PullDeploy.ps1`): refuses artifacts without baseline/migration list. A `bootstrap-attested` baseline is
   accepted only while `releases\current.json` does not exist (first release only); a `verified-tag` baseline needs `current.json`.
3. **Database truth** (`Deploy-Backend.ps1`): before the backup, maintenance mode or any schema change, every migration that
   `migrate:status` reports as Pending must be in the approved list. A wrong baseline therefore cannot slip a migration through.
   The backup is then verified (complete mysqldump of a Laravel database with a `migrations` table, no statement that could leave the
   database). No `mysqldump` or an invalid backup = no migration.

`releases\current.json` is written only after the files switched, migrations succeeded, the pool recycled, the API reported the new SHA and the
log scan was clean. The GitHub release tag (the next baseline) is created only after the live verification succeeded.

## Procedure (nothing below changes the VPS until you decide to deploy)

Needs your explicit approval at each step marked **[approval]**. Nothing here enables the scheduled task, deploys or migrates.

1. **[approval] Put the updated scripts on the server.** Copy these from the repository to `C:\Talimi-Admin` (admin-owned, as for the other deploy scripts):
   `MigrationGate.ps1`, `RestoreDrill.ps1`, `Get-StagingMigrationEvidence.ps1`, `Test-MigrationGate.ps1`, `Deploy-Backend.ps1`, `Invoke-PullDeploy.ps1`.
   `Invoke-PullDeploy.ps1` and `Deploy-Backend.ps1` load the two libraries; deploy the libraries first or together. Do not use `git clean` or reset the
   checkout: `backend\public\web.config`, `.env` and `storage` are preserved by the deployer and must stay.
2. **Offline self-test + read-only evidence** (one command, see the report): the self-test uses mocks only; the evidence script sends exactly
   one `SELECT migration FROM migrations ORDER BY id` and writes `deploy-logs\ran-migrations-<stamp>.txt`. It reports whether
   `releases\current.json` exists (must be `False` for a bootstrap).
3. On a machine with the repository (`staging` at the commit you want to deploy), copy that file over and run
   `bash deploy/scripts/bootstrap-baseline.sh <target-sha> <ran-migrations-file>`. It reconciles the database with git history, prints the baseline,
   the pending migrations and the two form values. It fails if the database has a migration the target does not contain or no commit matches.
4. **Plan run:** Actions > Staging Deploy > Run workflow with `plan_only=true` and `bootstrap_baseline_sha=<value>`. Read the "Migration review"
   summary: baseline, count, every migration file, destructive findings. Review each file.
5. **[approval] Real deploy**, only after the checklist below: run again with `plan_only=false`, the same `bootstrap_baseline_sha`,
   `approved_migration_count=<count from the plan>` (and `approve_destructive_migrations=true` only if the plan flagged and you reviewed destructive operations).
6. After a successful run the verified `staging-*` tag exists; later deploys ignore `bootstrap_baseline_sha`.

Checklist before step 5: the restore drill PASSED on this server (it did); repository secrets and `DEPLOY_ALLOWED_ACTORS` set; `C:\Talimi-Admin\allowed-actors.txt` and the
token file present; the `Pull-Deploy` scheduled task enabled (a separate approval - until then a deploy run waits 30 minutes for the server and fails safely);
`mysqldump.exe` available; the CPA app untouched.

## Rollback notes for the first release

The deployer saves a baseline copy of the live backend (excluding `.env`, `storage`, caches) before the first switch, so file rollback is possible. The database is never rolled back
automatically; the verified backup (`backups\pre-<sha>-<stamp>.sql`) and the restore drill are the recovery path.

## Limits

* The bootstrap value is an operator attestation checked for shape and ancestry; the database-pending check on the server is what makes a wrong value harmless.
* Anyone who can push tags could create a fake `staging-*` tag; the server-side checks (`current.json` required, pending migrations must be approved) still apply. Protect tags if the plan allows.
* Verified only offline (bash tests with throw-away git repositories, PowerShell tests with mocks). The first real run on the VPS is the real evidence.
