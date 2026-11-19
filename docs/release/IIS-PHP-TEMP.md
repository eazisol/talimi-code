# Talimi-only PHP temp folder (unblocks the full IIS hardening)

## The blocker

`Harden-TalimiPool.ps1` (full mode, without `-AnonymousOnly`) sets `processModel.manualGroupMembership=true`, which removes `BUILTIN\IIS_IUSRS` from the
Talimi worker token. On the VPS that group is what lets the worker write `C:\Windows\Temp`, the folder PHP uses when `upload_tmp_dir` / `sys_temp_dir`
are unset (uploads, `tempnam()`, `tmpfile()`). The preflight therefore refuses (exit 3, fail closed): "would LOSE WRITE C:\Windows\TEMP".

Granting `C:\Windows\Temp` to the pool is not an option: it is shared by every site on the server (CPA included). The fix gives Talimi PHP its own folder.

## What changes (and what never does)

| | |
|---|---|
| New folder | `C:\Talimi-Staging\tmp`, inheritance removed. ACL: `SYSTEM` Full, `Administrators` Full, `IIS APPPOOL\Talimi-Staging` **Modify** (no WRITE_DAC / WRITE_OWNER, so the pool cannot change the ACL or the owner). Nobody else. Outside `public\`, so IIS never serves it. |
| `php83\php.ini` | `upload_tmp_dir` and `sys_temp_dir` = `"C:\Talimi-Staging\tmp"`. Everything else, the line endings and the encoding stay as they are. Byte copy + SHA-256 kept under `C:\Talimi-Admin\php-temp\run-<id>\`. |
| Pool | Recycled once through the existing narrow SYSTEM task `\Talimi\Recycle-Staging-Pool` (only `Talimi-Staging`), then bounded health (`/up`, `/api/v1/plans`) and `php-cgi.exe -i` must report the new values. |
| **Never touched** | `C:\Windows\Temp`, `IIS_IUSRS`, `Users`/`Everyone`, `applicationHost.config`, the pool/site settings, CPA, bindings, certificates, databases, Production. |

The hardening check is **not weakened**: `C:\Windows\Temp` stays a required path in section 5c unless `Test-WindowsTempNotNeeded` proves PHP does not use it
(both keys set to a folder below `C:\Talimi-Staging`, never `C:\Windows\Temp`; the folder exists and the token after the change can read and write it).
Section 5d additionally requires the folder's ACL to be Talimi-only and `php-cgi.exe -i` to load **that** `php.ini` with those values. Anything unproven fails closed.
`Setup-Server.ps1` creates the same folder with the same ACL on a fresh install.

## Files needed on the VPS (the reviewed repo checkout, folder `deploy\windows\`)

`Set-TalimiPhpTemp.ps1` (new), `PhpTemp.ps1` (new), `Harden-TalimiPool.ps1` (changed), plus the files they load and that already exist: `AclTools.ps1`, `IisHardening.ps1`.
`Setup-Server.ps1` and `Invoke-AdminValidation.ps1` also changed (only needed for a fresh setup / validation). Nothing is copied into `C:\Talimi-Admin` for this step.

## Steps (administrator PowerShell; each needs your approval before you run it)

1. **Offline validation** (no server change; disposable folders only):
   `powershell -NoProfile -ExecutionPolicy Bypass -File .\Test-PhpTemp.ps1` - expect `0 failed`. Elevated it also runs the two automatic-rollback folder-removal checks.
2. **Dry run** (read-only; it also runs `php-cgi.exe -i`): `.\Set-TalimiPhpTemp.ps1`
   Expect: the planned `New-Item` / `icacls ... /inheritance:r ... *S-1-5-82-...:(OI)(CI)M` lines, the `php.ini` changes, `Preflight OK`, exit 0.
   Exit 3 lists why it would refuse (php-cgi loads a different php.ini, `open_basedir` does not allow the folder, an existing `tmp` with another ACL, ...). Fix those first; nothing was changed.
3. **Apply**: `.\Set-TalimiPhpTemp.ps1 -Apply -AcceptPoolRecycle`
   Exit 0 = applied and healthy. Exit 1 = refused, or failed and **automatically restored** (php.ini identical to the backup, site healthy). Exit 2 = CRITICAL (site not healthy): the run record and
   `php.ini.before` are in `C:\Talimi-Admin\php-temp\run-<id>\`; restore by hand with `Copy-Item <that file> C:\Talimi-Staging\php83\php.ini -Force`, then recycle the pool.
4. **Verify the hardening premise**: `.\Harden-TalimiPool.ps1` (dry run). Sections 5c and 5d must now read "No access would be lost" and "OK: php.ini points ... at a Talimi-only folder".
   If anything else is still listed, it is a different, real blocker; do not apply the hardening.
5. **Apply the hardening** only after review/approval, exactly as before: `.\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle` (its own automatic rollback is unchanged).
   Then `Audit-Isolation.ps1` and `deploy\scripts\post-deploy-verify.mjs`.

## Rollback (reverse order)

1. If the IIS hardening was applied: `.\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle` first. `Set-TalimiPhpTemp.ps1 -Rollback` **refuses** while `manualGroupMembership=true`
   (PHP would lose its temp folder).
2. `.\Set-TalimiPhpTemp.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]`: restores `php.ini` byte for byte (refuses if `php.ini` was edited after the run, or the backup hash differs),
   removes `C:\Talimi-Staging\tmp` only if the run created it and it is empty (otherwise keeps it and says so), recycles the pool, checks health.

## Not verified here

The real VPS (php-cgi.exe output, the Windows Server 2025 ACLs, the pool SID, the recycle task) and GitHub Actions on this commit. The simulated pieces are the recycle task, HTTP health and
`php-cgi.exe -i`; the folder creation and its ACL run for real on a disposable folder (with a built-in group SID standing in for the pool SID).
