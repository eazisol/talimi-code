# CPA / Talimi isolation on the shared VPS (decision: both apps stay on this server)

Status: **designed, implemented and tested offline; NOT applied, nothing run on the VPS.** Verdict for staging stays **NO-GO** until the sequence in section 6 has been run and verified. Applying needs the CPA owner's written approval and a change window.

## 1. Design in one paragraph
B9 (`IIS_IUSRS` Full) and B4 (`Users` Read) both live in **one place: the ACL of `C:\inetpub\wwwroot\NOA`**. Talimi reaches CPA only through broad groups that its pool token (`IIS_IUSRS`, `Users`, `Authenticated Users`, `Everyone`) and `IUSR` carry. So the permanent fix is on the CPA folder, not on Talimi: remove those four broad principals from the CPA tree and give the CPA pool identity its own explicit rights. This needs **no change to any IIS setting**, keeps Talimi's currently working pool configuration (including `manualGroupMembership=false`, which failed with WAS 2307/5203/5002 when changed), and touches no shared Windows/IIS folder. The CPA pool keeps its automatic `IIS_IUSRS` token membership, so every shared grant it relies on (ASP.NET temporary files, `C:\Windows\Temp`, its generated pool configuration under `C:\inetpub\temp\appPools\CPA`) keeps working unchanged.

## 2. What exactly changes (and what does not)
| | |
|---|---|
| Added | `<CPA pool identity>`: Read+Execute on the CPA tree; Modify only on the directories the CPA owner lists (`-WritableDirs`). If CPA serves static files as `IUSR`: `IUSR` Read+Execute (never write). |
| Removed | Explicit entries of `BUILTIN\IIS_IUSRS`, `BUILTIN\Users`, `NT AUTHORITY\Authenticated Users`, `Everyone` on the CPA tree (inherited copies disappear with them). |
| Kept as is | SYSTEM, Administrators, every other principal already on the tree (custom service accounts, backup accounts, the owner's own account). Owners are never changed (a broad or Talimi owner is a **blocker** that the owner must fix first). |
| Never touched | IIS pools, sites, bindings, `applicationHost.config`, `C:\inetpub`, `C:\inetpub\temp`, `C:\Windows\Temp`, ASP.NET temporary files, Talimi, the database, services, scheduled tasks. |
| Method | No recursive icacls. The tree is walked with a lister that never enters a reparse point and written in-process per object; any reparse point inside the tree stops the run. |

## 3. Inventory the tool performs (read-only, `.\Isolate-CpaAcl.ps1`)
CPA pool identity/token (`identityType`, `userName`, `manualGroupMembership`, runtime version), apps/sites/physical paths served by the CPA pool (and any path **outside** the tree, which is reported for the owner), anyone else using a path inside the tree, CPA anonymous identity (`IUSR`?), file-type counts, file-based databases (`.mdb/.accdb/.sqlite/.db/.mdf`), directories with files changed in the last 60 days (runtime writes), directories whose names suggest writes, `web.config` **names and counts only** (never values), services and scheduled tasks that reference `NOA` (their accounts must keep access), explicit principals on the tree, and the **measured effective Read/Write of every Talimi identity** (Talimi pool token, `IUSR` if Talimi still uses it, `svc-talimi-deploy`, `svc-talimi-worker`) before and after the simulated change.

## 4. Safeguards (fail closed)
* Refuses when: any reparse point exists in the tree; the CPA worker would lose **Read** on anything; it would lose **Write** on a directory with recent file changes that the owner did not list; SYSTEM/Administrators would not keep control; an owner is a broad/Talimi principal; any Talimi identity would still read or write anything (e.g. a direct grant); CPA needs `IUSR` while Talimi's anonymous identity is also `IUSR`; an application is unhealthy before the change.
* Apply order: health of CPA and Talimi -> **validated backup** (structure, hashes, every entry cross-checked against the live object) -> add CPA-specific grants -> CPA health -> remove broad grants -> independent verification from disk -> fingerprints of objects that must not change (C:\inetpub\wwwroot, C:\inetpub, C:\Talimi-Staging, C:\Windows\Temp ACLs and the hash of `applicationHost.config`) -> CPA and Talimi health.
* Any failure -> restore from the backup (owners first, then DACLs, exact SDDL verification), re-check fingerprints and both health checks. If that does not give healthy applications: **CRITICAL**, exit 2, exact recovery commands. A restore never reports success without verification.
* Evidence: `Test-CpaIsolation.ps1` (disposable trees): preflight read-only, runtime-write blocker, link refusal, apply + least-privilege result (CPA worker reads `web.config`, cannot write `bin`, writes `uploads`), custom principals preserved, outside objects byte-identical, idempotent re-run, failure after change -> **every DACL and owner equal to the original**, Talimi failing -> CRITICAL, IUSR cases, guards (`/T` refused, path outside roots refused).

## 5. What is NOT achieved by this (be honest in the approval)
Same machine means the **same OS**: Administrators/SYSTEM, the same IIS configuration file, shared `C:\Windows\Temp`, any shared database server account, kernel/privilege-escalation bugs and any other `IIS_IUSRS` member keep their reach. This removes the **file-system** exposure of CPA code/config to Talimi identities (B9 write, B4 read); it is not equivalent to a separate VM. Also required on the Talimi side (separate approval, already prepared): `Setup-Server.ps1 -Apply` so that CPA identities have no broad access to the Talimi tree either (it removes `Users`, `IIS_IUSRS`, `IUSR` from `C:\Talimi-Staging`). Unknown until measured on the VPS: whether CPA has file-based data, services/tasks under other accounts, link targets, or paths outside the tree.

## 6. Controlled sequence (each step needs its own approval; none has been run)
1. **Read-only measurement** (admin): `.\Invoke-AdminValidation.ps1 -InstallPortableNode` (A5c must PASS), `.\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config' -OtherPools CPA`, then `.\Isolate-CpaAcl.ps1 -CpaUrls <cpa health URL(s)> -Report C:\Talimi-Admin\cpa-isolation\preflight.txt`. Send the report (no secrets in it) to the CPA owner.
2. **Owner decisions**: the list of writable directories (start from the report's "changed in the last 60 days" and name-based lists), services/tasks accounts found, anything outside the tree, the change window, the CPA smoke-test pages, the approval reference.
3. **Read-only plan with the list**: `.\Isolate-CpaAcl.ps1 -WritableDirs <dirs> -CpaUrls <urls>` must show **no blockers**, every Talimi identity `reads 0 / writes 0 AFTER`, and the CPA worker `READ` loss 0.
4. **Window + backup**: the owner takes their own copy of the ACLs too: `icacls C:\inetpub\wwwroot\NOA /save <owner-controlled>\noa.acl /c` (no `/t`: the tool's own backup covers the tree link-safely).
5. **Apply** (one command, administrator, CPA owner present): `.\Isolate-CpaAcl.ps1 -Apply -AcceptCpaChange -ApprovalRef <ref> -WritableDirs <dirs> -CpaUrls <urls>`. Exit 0 = applied and verified; 1 = refused or failed but restored and healthy; 2 = CRITICAL (follow the printed commands).
6. **Verify independently**: `.\Isolate-CpaAcl.ps1 -Verify -WritableDirs <dirs> -CpaUrls <urls>` (Talimi cannot read/write; CPA healthy), the owner's manual CPA smoke test (home, login, report, upload, scheduled function), Talimi `/up`, `/api/v1/plans`, `/talimi-health.txt`, `.\Audit-Isolation.ps1` (all Talimi identities `none`).
7. **Rollback if anything is wrong**: `.\Isolate-CpaAcl.ps1 -Rollback -AcceptCpaChange -BackupDir C:\Talimi-Admin\cpa-isolation\cpa-acl-<id>` or the owner's `icacls C:\inetpub\wwwroot /restore <noa.acl>`.
8. Only then continue with the Talimi sequence in SECURITY-GATE 13.5 (Talimi hardening is independent of this and no longer has to change `manualGroupMembership` to protect CPA).

## 7. Exact changes that need separate approval
CPA owner: the writable-directory list and the Apply (changes ACLs of `C:\inetpub\wwwroot\NOA` only), plus a window and a smoke-test plan. Server admin: running steps 1, 3, 5, 6 (administrator). Nothing else changes (no IIS, no restart, no deploy, no data).

## 8. Files
`deploy/windows/Isolate-CpaAcl.ps1` (entry point), `CpaIsolation.ps1` (library), `Test-CpaIsolation.ps1` (offline test, in `Invoke-AdminValidation.ps1` as A5c), `AclTools.ps1` (existing link-safe walker, validated backup, exact restore).
