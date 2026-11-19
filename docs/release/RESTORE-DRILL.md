# Staging database restore drill

Proves that a `talimi_staging` backup can actually be restored. It restores into a **unique temporary database**
(`talimi_drill_<yyyyMMdd>_<HHmmss>_<6 hex>`), verifies it, and drops it again. `talimi_staging` is never written to, no CPA
database is touched, and the backup file is preserved byte for byte (SHA-256 is compared before and after).

Files (all in `deploy/windows/`, copy the three to the admin-owned `C:\Talimi-Admin`):

| File | Purpose |
|---|---|
| `Invoke-RestoreDrill.ps1` | entry point (plan by default) |
| `RestoreDrill.ps1` | library: SQL allowlist, backup verification, drill |
| `Test-RestoreDrill.ps1` | offline tests with a mock MySQL server (also run by `Invoke-AdminValidation.ps1` as A5d) |

Reuses the existing backup approach of `Deploy-Backend.ps1` (`mysqldump --single-transaction --routines --triggers --no-tablespaces`,
credentials from `backend\.env` via a temporary `--defaults-extra-file`, "Dump completed" check). Deploy backups (`pre-*.sql`) are
unchanged; drill backups are written as `backups\drill-backup-<stamp>.sql` and are never pruned.

## Run

Plan only (default, no database connection, nothing created; verifies the newest `*.sql` in `C:\Talimi-Staging\backups` offline):

```powershell
powershell -ExecutionPolicy Bypass -File C:\Talimi-Admin\Invoke-RestoreDrill.ps1
```

Real drill (fresh read-only dump of `talimi_staging`, restore into the temporary database, verify, drop):

```powershell
powershell -ExecutionPolicy Bypass -File C:\Talimi-Admin\Invoke-RestoreDrill.ps1 -CreateBackup -Execute -ApprovalRef "<approval reference>" -ApproveCreateDropTempDatabase
```

Options: `-BackupFile <path>` (drill an existing backup instead), `-KeepDatabase` (do not drop), `-SkipLiveCompare`,
`-DrillDefaultsFile <my.cnf style file>` (privileged account for CREATE/DROP only), `-Mysql` / `-MysqlDump` (tool paths).
Exit code 0 = `PASSED` or `PLAN`, 1 = `FAILED` or anything unexpected (also when started with `&`). A plan works without any previous backup (it notes that `-CreateBackup` is needed) and fails if `mysql.exe` / `mysqldump.exe` cannot be found, so missing tools show up before the real run. `-CreateBackup` dumps to `drill-backup-<stamp>.sql.partial` and renames to `.sql` only after the dump verified; a failed dump leaves a `.partial` (never a `*.sql`) and its path is in the report. Log and JSON report: `C:\Talimi-Staging\deploy-logs\restore-drill-<stamp>.{log,json}`.

## What is checked

1. Backup file: exists, >= 1 KB, `-- MySQL dump` header, ends with `-- Dump completed`, contains `CREATE TABLE`, and contains **no** statement that could escape the temporary database (`CREATE/DROP DATABASE|SCHEMA`, `USE`, `GRANT`, user statements, mysql client commands such as `\!`, `source`, `system`).
2. The temporary name does not exist yet; it is created, the dump is replayed with `--database=<temp>` only.
3. Restored base tables == `CREATE TABLE` names in the dump; every table has columns; `migrations` exists and is not empty.
4. Live schema comparison (table **names** only, via `information_schema`; row counts are deliberately never compared). Drift is informational because a backup older than the live schema legitimately differs.
5. Cleanup: the temporary database is dropped (only if this run created it) and its absence verified; the backup hash is re-checked.

## Safety properties

* Plan mode by default. Creating/dropping needs `-Execute`, `-ApprovalRef` and `-ApproveCreateDropTempDatabase`.
* Every SQL statement is checked against an allowlist before it is sent: `SELECT VERSION()`, `information_schema` reads, `CREATE/DROP DATABASE` for a drill-pattern name only, and one `SELECT` on `<temp>.migrations`. Anything else throws.
* Credentials only in a temporary `--defaults-extra-file` (removed in `finally`); never on a command line; output is masked.
* If the restore fails the temporary database is still dropped. If the DROP fails the log prints the exact manual `DROP DATABASE` for a DBA.
* One drill at a time (lock file). A `.env` pointing at a CPA-looking database name is refused.

## Privileges

`CREATE DATABASE` needs a MySQL privilege the application account may not have. If the drill reports "lacks the CREATE privilege",
a DBA can either grant it **scoped to drill names only** (``GRANT ALL ON `talimi\_drill\_%`.* TO '<app account>'@'<host>';``, which
cannot reach `talimi_staging` or any other database) or supply `-DrillDefaultsFile`. The drill never runs GRANT itself.

## Verification status

Offline only: `Test-RestoreDrill.ps1` (mock server, 127 checks). **Not yet verified against the real MySQL 8.4.13 on the VPS**:
the real run is the evidence (this host has no MySQL).
