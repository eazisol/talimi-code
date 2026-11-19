<#
.SYNOPSIS
  ONE-TIME hardening + install for the Talimi staging pull-deployer. Run as Administrator, after review.
  DEFAULT IS A DRY RUN: it only reads state and prints the exact commands. Nothing changes unless -Apply is passed.

.DESCRIPTION
  Design (see docs/release/SERVER-SECURITY.md and SECURITY-GATE.md):
   * No GitHub runner on the VPS. GitHub-hosted runners build/test; this server PULLS a verified artifact.
   * svc-talimi-deploy (standard user) runs only the fixed scripts in C:\Talimi-Admin, which it cannot modify.
   * Pool recycling = one parameterless SYSTEM task that can only recycle 'Talimi-Staging'.
   * Every ACL change is confined to C:\Talimi-Staging and C:\Talimi-Admin (guard in AclTools.ps1). CPA paths, pool,
     bindings, certificate and database are never referenced, read or modified.

  Safety properties (all fail closed: any error stops the script, nothing continues after a failed step):
   * IDEMPOTENT. Existing local accounts (e.g. svc-talimi-deploy) are KEPT as they are: never recreated, password never
     reset, never modified. An existing account that is a member of Administrators or IIS_IUSRS stops the script.
     Existing scheduled tasks are kept unless -ReregisterTasks. Re-running re-applies the same ACLs.
   * BACKUP BEFORE CHANGE, verified. DACLs (icacls /save) AND owners (icacls /save does not store owners) are saved with a
     manifest + SHA-256 into C:\Talimi-Admin\acl-backup\original (never overwritten; later runs add run-<time>).
     The backup folder is admin-only. A reparse point (junction/symlink) inside the tree stops the script, because
     icacls /T follows links.
   * Owners are changed ONLY for objects owned by Users/Everyone/Authenticated Users/IIS_IUSRS/IUSR/the pool/the worker.
   * Requires the Talimi site's anonymous identity to be the pool identity first (see below), so that removing IUSR from
     the tree cannot break PHP or static files.
   * ROLLBACK: .\Restore-TalimiAcl.ps1 -Apply (restores DACLs and owners from the backup and verifies them).

  Order on the server: Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle  ->  Setup-Server.ps1 -Apply  ->
  Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle.
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$ReregisterTasks,
  [string]$DeployUser = 'svc-talimi-deploy',
  [string]$Root  = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [ValidateSet('Talimi-Staging')][string]$Site = 'Talimi-Staging'
)
$ErrorActionPreference = 'Stop'
if ($Root -ne 'C:\Talimi-Staging' -or $Admin -ne 'C:\Talimi-Admin') { throw 'Roots are fixed to C:\Talimi-Staging and C:\Talimi-Admin.' }
if ($Apply -and -not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' }
. "$PSScriptRoot\AclTools.ps1"
$Roots = @($Root, $Admin)
$WorkerUser = 'svc-talimi-worker'
$B = "$Root\source\backend"
$poolAcct = "IIS AppPool\$Pool"
# The ONLY reparse point allowed in the tree: Laravel's `php artisan storage:link` (public\storage -> storage\app\public).
# Exact link path AND exact target; any other link (inside or outside the tree) stops the script. Recursive icacls (/T) is never used
# because it follows junctions and changes ACLs of their targets (proved in Test-AclRollback.ps1).
$AllowedLinks = @{ "$B\public\storage" = "$B\storage\app\public" }
$step = 0
$mode = if ($Apply) { 'APPLYING' } else { 'DRY RUN' }
function Step([string]$why, [string]$exe, [string[]]$a) {
  $script:step++
  Write-Host ("[{0:00}] {1}" -f $script:step, $why) -ForegroundColor Cyan
  Write-Host ("     {0} {1}" -f $exe, ($a -join ' '))
  if ($Apply) { if ($exe -ne 'icacls.exe') { throw "Step supports icacls.exe only: $exe" }; Invoke-Icacls $a $Roots | Out-Null }     # throws on any failure
}
$currentPhase = 'preflight'; $bkBlocked = $false
function Enter-Phase([string]$n) { $script:currentPhase = $n; if ($Apply) { Set-SetupPhase $Admin $n 'started' } }
function Exit-Phase([string]$n) { if ($Apply) { Set-SetupPhase $Admin $n 'done' } }
Write-Host ($(if ($Apply) { '*** APPLYING ***' } else { '*** DRY RUN: nothing is changed. Re-run with -Apply to execute. ***' })) -ForegroundColor Yellow

# ---------------- 0. Read-only preflight (always) ----------------
Write-Host "`n== Preflight (read-only) ==" -ForegroundColor Cyan
# 0a. accounts: keep existing ones untouched
$adminsSid = 'S-1-5-32-544'; $iisUsrsSid = 'S-1-5-32-568'
foreach ($u in $DeployUser, $WorkerUser) {
  $acct = Get-LocalUser -Name $u -ErrorAction SilentlyContinue
  if ($acct) {
    foreach ($gsid in $adminsSid, $iisUsrsSid) {
      $g = Get-LocalGroup -SID $gsid
      if (Get-LocalGroupMember -Group $g -ErrorAction SilentlyContinue | Where-Object { $_.SID.Value -eq $acct.SID.Value }) { throw "Account '$u' is a member of '$($g.Name)'. Refusing (a service account must not be an administrator or IIS_IUSRS member). Remove it yourself, then re-run." }
    }
    Write-Host ("  account {0}: EXISTS (enabled={1}) -> kept as is; password and groups are not touched" -f $u, $acct.Enabled)
  } else { Write-Host ("  account {0}: missing -> {1}" -f $u, $(if ($Apply) { 'will be created (standard user; its password is never displayed or stored)' } else { 'would be created (standard user; its password is never displayed or stored)' })) }
}
# 0b. the Talimi site must already use the pool identity for anonymous requests
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
$anon = $null
if (Test-Path $appcmd) {
  $x = (& $appcmd list config $Site '-section:system.webServer/security/authentication/anonymousAuthentication' 2>&1 | Out-String)
  if ($LASTEXITCODE -eq 0 -and $x -match 'userName="([^"]*)"') { $anon = $Matches[1] }
}
if ($null -eq $anon) { Write-Host "  site '$Site' anonymous identity: UNKNOWN (appcmd not available or site not found)" -ForegroundColor Yellow }
elseif ($anon -eq '') { Write-Host "  site '$Site' anonymous identity: the application pool identity (OK)" -ForegroundColor Green }
else { Write-Host "  site '$Site' anonymous identity: '$anon'. PHP/static files may run as this account; removing it from the Talimi tree would break the site." -ForegroundColor Red }
$anonOk = ($anon -eq '')
# 0c. tree facts
$treeCount = 0; $links = @(); $riskyRows = @(); $badLinks = $false
if (Test-Path -LiteralPath $Root) {
  $objs = @(Get-TreeObjects $Root); $treeCount = $objs.Count
  $links = @($objs | Where-Object { Test-IsLink $_ })
  foreach ($l in $links) {
    $t = @((Get-Item -LiteralPath $l -Force).Target)[0]
    try { [void](Test-TreeLinks $Root $AllowedLinks @($l)); Write-Host ("    link ALLOWED (exact Laravel storage link, kept untouched, never followed): {0} -> {1}" -f $l, $t) -ForegroundColor Green }
    catch { Write-Host ("    link NOT ALLOWED: {0} -> {1}  ({2})" -f $l, $t, $_.Exception.Message) -ForegroundColor Red; $badLinks = $true }
  }
  $poolSid = try { Get-SidString $poolAcct } catch { $null }; $workerSid = try { Get-SidString $WorkerUser } catch { $null }
  $risky = @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11', 'S-1-5-32-568', 'S-1-5-17') + @($poolSid, $workerSid | Where-Object { $_ })
  $riskyRows = @($objs | Where-Object { -not ([IO.File]::GetAttributes($_) -band [IO.FileAttributes]::ReparsePoint) } | ForEach-Object { [pscustomobject]@{ Path = $_; OwnerSid = (Get-OwnerSid $_) } } | Where-Object { $risky -contains $_.OwnerSid })
  Write-Host ("  tree {0}: {1} objects, {2} reparse point(s), {3} object(s) owned by Users/Everyone/IUSR/pool/worker (these get owner = Administrators; every other owner is left alone)" -f $Root, $treeCount, $links.Count, $riskyRows.Count)
} else { Write-Host "  tree $Root does not exist on this machine." -ForegroundColor Yellow }
$aclBackupDir = "$Admin\acl-backup"
$aclStartedBefore = (Test-Path -LiteralPath $Admin) -and (Test-SetupPhaseStarted $Admin 'acl-changes')
$prevState = if (Test-Path -LiteralPath $Admin) { Get-SetupState $Admin } else { $null }
if ($prevState) {
  $ph = (@($script:SetupPhases | ForEach-Object { if ($prevState.phases.PSObject.Properties.Name -contains $_) { "$_=$($prevState.phases.$_.status)" } else { "$_=not-started" } })) -join ', '
  Write-Host ("  previous setup attempt: status={0}{1}; {2}" -f $prevState.status, $(if ($prevState.failedPhase) { " (failed in '$($prevState.failedPhase)': $($prevState.error))" } else { '' }), $ph) -ForegroundColor $(if ($prevState.status -eq 'complete') { 'Green' } else { 'Yellow' })
}
$bkPlan = $null
try { $bkPlan = if (Test-Path -LiteralPath $aclBackupDir) { Resolve-SetupBackup $Root $aclBackupDir $Roots $AllowedLinks -AclPhaseStarted:$aclStartedBefore -PlanOnly } else { [pscustomobject]@{ Action = 'create-original'; Dir = "$aclBackupDir\original"; Reason = 'first run' } } }
catch { Write-Host ("  ACL backup plan: BLOCKED - {0}" -f $_.Exception.Message) -ForegroundColor Red; $bkBlocked = $true }
if ($bkPlan) { Write-Host ("  ACL backup plan: {0} -> {1} ({2})" -f $bkPlan.Action, $bkPlan.Dir, $bkPlan.Reason) -ForegroundColor $(if ($bkPlan.Action -eq 'recover') { 'Yellow' } else { 'Cyan' }) }
if ($Apply) {
  if (-not (Test-Path -LiteralPath $Root)) { throw "$Root does not exist." }
  if (-not (Test-Path -LiteralPath $B)) { throw "$B does not exist." }
  if ($bkBlocked) { throw 'The backup baseline is BLOCKED (see the plan above). Nothing was changed.' }
  if ($badLinks) { throw 'The tree contains a reparse point that is not on the allow-list (see above). Recursive operations would follow it. Refusing.' }
  if (-not $anonOk) { throw "Site anonymous identity is not the pool identity. Run first: Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle (validated, with rollback), then re-run this script." }
}
$ownerNote = ''

# ---------------- 1. accounts ----------------
if ($Apply) { New-Item -ItemType Directory -Force -Path $Admin | Out-Null; [void](Initialize-SetupState $Admin) }
try {
Enter-Phase 'accounts'
if ($Apply) {
  Add-Type -AssemblyName System.Web
  foreach ($u in $DeployUser, $WorkerUser) {
    if (-not (Get-LocalUser -Name $u -ErrorAction SilentlyContinue)) {
      # The password is generated in memory, handed to New-LocalUser and discarded: it is NEVER displayed, logged or stored. The administrator sets a
      # password they control before registering tasks. Existing accounts (and their passwords) are never touched.
      $pw = [System.Web.Security.Membership]::GeneratePassword(40, 8)
      New-LocalUser -Name $u -Password (ConvertTo-SecureString $pw -AsPlainText -Force) -PasswordNeverExpires -UserMayNotChangePassword -Description 'Talimi staging service account' | Out-Null
      $pw = $null
      Write-Host "Created $u (standard user). Its password is NOT displayed or stored. Set one you control before registering tasks:  Set-LocalUser -Name $u -Password (Read-Host 'New password' -AsSecureString)" -ForegroundColor Yellow
    }
  }
} else { Write-Host "[00] Missing accounts above would be created; existing ones are kept untouched" -ForegroundColor Cyan }
Exit-Phase 'accounts'

# ---------------- 2. admin folder first, so the backup is admin-only ----------------
Enter-Phase 'admin-lock'
if ($Apply) { New-Item -ItemType Directory -Force -Path $Admin, "$Admin\secrets", "$Admin\acl-backup" | Out-Null }
Step 'C:\Talimi-Admin: only SYSTEM+Administrators can write; deploy account read/execute' icacls.exe @($Admin, '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)RX")
Step 'acl-backup: Administrators + SYSTEM only (the deploy account must not read or change the rollback data)' icacls.exe @("$Admin\acl-backup", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F')
Step 'secrets folder: Administrators+SYSTEM full, deploy read' icacls.exe @("$Admin\secrets", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)R")

# ---------------- 3. validated backup of DACLs AND owners (fail closed; resumable) ----------------
Exit-Phase 'admin-lock'
Enter-Phase 'backup'
Write-Host "[bk] Backup DACLs + owners (read in-process; links are listed, never entered or read), built in a partial folder, fully validated (bytes, structure, hashes, every path against the live tree), then renamed" -ForegroundColor Cyan
Write-Host "     rollback: .\Restore-TalimiAcl.ps1 -Apply   (verifies every DACL and owner; never writes through a link). An existing backup is never overwritten, deleted or repaired."
if ($Apply) {
  $res = Resolve-SetupBackup $Root $aclBackupDir $Roots $AllowedLinks -AclPhaseStarted:$aclStartedBefore
  $bkDir = $res.Dir
  Write-Host ("     baseline: {0} -> {1}  ({2})" -f $res.Action, $bkDir, $res.Reason) -ForegroundColor $(if ($res.Action -eq 'recover') { 'Yellow' } else { 'Green' })
  foreach ($iv in @($res.Invalid)) { if ($iv) { Write-Host ("     NOTE: '{0}' is INVALID ({1}); it was left exactly as it is and is NOT used." -f $iv.dir, $iv.reason) -ForegroundColor Yellow } }
  if ($res.PSObject.Properties.Name -contains 'CrossCheck' -and $res.CrossCheck) { Write-Host ("     cross-check against the invalid earlier attempt: {0} of {1} descriptors identical ({2})" -f $res.CrossCheck.Identical, $res.CrossCheck.Compared, $(if ($res.CrossCheck.Unchanged) { 'the tree is unchanged since that attempt' } else { 'the tree differs from that attempt - review before continuing' })) -ForegroundColor $(if ($res.CrossCheck.Unchanged) { 'Green' } else { 'Yellow' }) }
  $m = Test-AclBackup $bkDir
  Write-Host ("     backup OK: {0} objects, {1} reparse point(s), manifest + {0} entries validated" -f $m.objects, $m.reparsePoints) -ForegroundColor Green
  Invoke-Icacls @($bkDir, '/inheritance:r', '/grant:r', 'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F') $Roots | Out-Null
  New-Item -ItemType Directory -Force -Path "$Root\releases", "$Root\backups", "$Root\deploy-logs", "$Root\logs" | Out-Null      # only AFTER the backup
}
Exit-Phase 'backup'

# ---------------- 4. ACLs ----------------
Enter-Phase 'acl-changes'
Step 'Stop inheriting from C:\ (keep copies of current entries first)' icacls.exe @($Root, '/inheritance:d')
$stripSids = @('S-1-5-32-545', 'S-1-5-11', 'S-1-1-0', 'S-1-5-32-568', 'S-1-5-17')
$step++; Write-Host ("[{0:00}] Remove explicit entries of Users, Authenticated Users, Everyone, IIS_IUSRS and IUSR from every object of the Talimi tree (link-safe walker; links are never entered)" -f $step) -ForegroundColor Cyan
Write-Host "     Remove-LinkSafeGrants $Root  (SIDs: $($stripSids -join ', '); replaces 'icacls /remove:g ... /T', which follows junctions)"
if ($Apply) { $n = Remove-LinkSafeGrants $Root $stripSids $Roots $AllowedLinks; Write-Host ("     explicit entries removed on {0} object(s); verified none remain" -f $n) }
Enter-Phase 'owners'
Write-Host ("[--] Owner = Administrators ONLY for the {0} object(s) owned by Users/Everyone/Authenticated Users/IIS_IUSRS/IUSR/pool/worker (original owners are in owners.csv)" -f $riskyRows.Count) -ForegroundColor Cyan
if ($Apply) {
  $ownRows = @(Import-Csv (Join-Path $bkDir 'owners.csv') | Where-Object { $_.Reparse -ne 'True' -and $risky -contains $_.OwnerSid })
  foreach ($r in $ownRows) { Invoke-Icacls @($r.Path, '/setowner', 'BUILTIN\Administrators') $Roots | Out-Null }
  Write-Host ("     changed owner of {0} object(s)" -f $ownRows.Count)
}
Exit-Phase 'owners'
Enter-Phase 'acl-changes'
Step 'Base rights: SYSTEM+Administrators full; IIS pool, deploy and worker accounts read/execute only' icacls.exe @($Root, '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${poolAcct}:(OI)(CI)RX", "${DeployUser}:(OI)(CI)RX", "${WorkerUser}:(OI)(CI)RX")
foreach ($w in @(@('storage', "$B\storage"), @('bootstrap\cache', "$B\bootstrap\cache"))) {
  $step++; Write-Host ("[{0:00}] Application writes: {1} = Modify for pool, deploy, worker (link-safe walker; replaces 'icacls ... /T')" -f $step, $w[0]) -ForegroundColor Cyan
  Write-Host "     Add-LinkSafeGrant $($w[1])  ($poolAcct, $DeployUser, $WorkerUser : Modify)"
  if ($Apply) { foreach ($acct in $poolAcct, $DeployUser, $WorkerUser) { $n = Add-LinkSafeGrant $w[1] (Get-SidString $acct) ([Security.AccessControl.FileSystemRights]::Modify) $Roots $AllowedLinks; Write-Host ("     {0}: {1} object(s) updated" -f $acct, $n) } }
}
Step 'Deploy account may replace application code (the pool and worker may NOT)' icacls.exe @($B, '/grant', "${DeployUser}:(OI)(CI)M")
Step 'IIS static files (public) readable by IUSR (read only; unused once anonymous = pool identity)' icacls.exe @("$B\public", '/grant', 'IUSR:(OI)(CI)RX')
Step 'Deploy history, releases, worker logs' icacls.exe @("$Root\releases", '/grant', "${DeployUser}:(OI)(CI)M")
Step 'deploy-logs' icacls.exe @("$Root\deploy-logs", '/grant', "${DeployUser}:(OI)(CI)M")
if ($Apply -and -not (Test-Path "$Root\pull.lock")) { New-Item -ItemType File -Path "$Root\pull.lock" | Out-Null }      # the poller's single-instance lock: the deploy account cannot create files in $Root itself
Step 'pull.lock (single-instance lock of the Pull-Deploy poller; the deploy account needs Modify on THIS file)' icacls.exe @("$Root\pull.lock", '/grant', "${DeployUser}:M")
if ($Apply -and -not (Test-Path "$Root\deploy.lock")) { New-Item -ItemType File -Path "$Root\deploy.lock" | Out-Null }      # Deploy-Backend.ps1's single-flight lock (same reason as pull.lock; without it EVERY deployment failed before logging anything)
Step 'deploy.lock (single-flight lock of Deploy-Backend.ps1; the deploy account needs Modify on THIS file)' icacls.exe @("$Root\deploy.lock", '/grant', "${DeployUser}:M")
if ($Apply -and -not (Test-Path "$Root\tmp")) { New-Item -ItemType Directory -Path "$Root\tmp" | Out-Null }      # Talimi-only PHP temp folder (php.ini upload_tmp_dir / sys_temp_dir; see Set-TalimiPhpTemp.ps1)
if (-not $Apply -or (Test-Path "$Root\tmp")) { Step 'tmp (Talimi-only PHP temp folder: inheritance removed; SYSTEM + Administrators Full, the pool Modify, nobody else; the shared C:\Windows\Temp is never granted)' icacls.exe @("$Root\tmp", '/inheritance:r', '/grant:r', '*S-1-5-18:(OI)(CI)F', '/grant:r', '*S-1-5-32-544:(OI)(CI)F', '/grant:r', "${poolAcct}:(OI)(CI)M") }
Step 'logs (worker + deploy)' icacls.exe @("$Root\logs", '/grant', "${DeployUser}:(OI)(CI)M", "${WorkerUser}:(OI)(CI)M")
Step '.env: only SYSTEM, Administrators, the pool, deploy (migrate) and worker (queue) may read; nobody else' icacls.exe @("$B\.env", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:F', 'BUILTIN\Administrators:F', "${poolAcct}:R", "${DeployUser}:R", "${WorkerUser}:R")
Step 'backups (database dumps): Administrators, SYSTEM and the deploy account only' icacls.exe @("$Root\backups", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)M")
Step 'web.config: copy inherited entries so a deny can be added' icacls.exe @("$B\public\web.config", '/inheritance:d')
Step 'web.config deny-write for the deploy account (it cannot rewrite IIS config)' icacls.exe @("$B\public\web.config", '/deny', "${DeployUser}:(W,D,WDAC,WO)")

Exit-Phase 'acl-changes'

# ---------------- 5. scripts + tasks ----------------
Enter-Phase 'scripts'
$copy = 'Deploy-Backend.ps1', 'Invoke-PullDeploy.ps1', 'PullDeployState.ps1', 'MigrationGate.ps1', 'RestoreDrill.ps1', 'Recycle-Staging-Pool.ps1', 'Run-QueueWorker.ps1', 'Run-Scheduler.ps1', 'Run-Reverb.ps1', 'AclTools.ps1', 'Restore-TalimiAcl.ps1'
if ($Apply) {
  foreach ($f in $copy) { Copy-Item "$PSScriptRoot\$f" "$Admin\$f" -Force }
  if (-not (Test-Path "$Admin\allowed-actors.txt")) { Set-Content "$Admin\allowed-actors.txt" "# GitHub logins allowed to trigger staging backend deploys (one per line, admin-edited only)" -Encoding ascii }
  $ex = "$Root\source\.git\info\exclude"
  if ((Test-Path $ex) -and -not (Select-String -Path $ex -Pattern 'backend/public/version.json' -Quiet)) { Add-Content $ex "`nbackend/public/version.json" }
} else { Write-Host "[--] Copy $($copy -join ', ') into C:\Talimi-Admin (admin-reviewed copy; re-copy after any change)" -ForegroundColor Cyan }

Exit-Phase 'scripts'
Enter-Phase 'tasks'
$recycleExists = [bool](Get-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Recycle-Staging-Pool' -ErrorAction SilentlyContinue)
$pullExists = [bool](Get-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy' -ErrorAction SilentlyContinue)
Write-Host ('[06] Scheduled task \Talimi\Recycle-Staging-Pool (SYSTEM; deploy user = read+execute only): ' + $(if ($recycleExists -and -not $ReregisterTasks) { 'EXISTS -> kept' } else { 'will be registered' })) -ForegroundColor Cyan
Write-Host '     SDDL  D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;GRGX;;;<SID of svc-talimi-deploy>)'
if ($Apply -and ($ReregisterTasks -or -not $recycleExists)) {
  $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Admin\Recycle-Staging-Pool.ps1`""
  Register-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Recycle-Staging-Pool' -Action $action -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
  $sid = (Get-LocalUser $DeployUser).SID.Value
  $svc = New-Object -ComObject Schedule.Service; $svc.Connect()
  $svc.GetFolder('\Talimi').GetTask('Recycle-Staging-Pool').SetSecurityDescriptor("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;GRGX;;;$sid)", 0)
}
Write-Host ('[07] Scheduled task \Talimi\Pull-Deploy as svc-talimi-deploy (registered DISABLED): ' + $(if ($pullExists -and -not $ReregisterTasks) { 'EXISTS -> kept (no password prompt)' } else { 'will be registered (prompts for the account password)' })) -ForegroundColor Cyan
if ($Apply -and ($ReregisterTasks -or -not $pullExists)) {
  $cred = Get-Credential -UserName $DeployUser -Message 'Password of svc-talimi-deploy'
  $a = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Admin\Invoke-PullDeploy.ps1`""
  $t = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)
  $s = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 40) -StartWhenAvailable
  Register-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy' -Action $a -Trigger $t -Settings $s -User $cred.UserName -Password $cred.GetNetworkCredential().Password -RunLevel Limited -Force | Out-Null
  Disable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy' | Out-Null
  Write-Host 'Pull-Deploy is registered DISABLED. Enable it only after the token file exists (docs/release/SERVER-SECURITY.md step 6).' -ForegroundColor Yellow
}
if ($Apply) {
  Exit-Phase 'tasks'
  Complete-SetupState $Admin          # throws unless EVERY phase is done: partial setup can never be reported as complete
  Write-Host "`nSETUP COMPLETE (all $($script:SetupPhases.Count) phases done, $step icacls steps). Next: Audit-Isolation.ps1 (read-only), then Harden-TalimiPool.ps1 (preflight must pass). Rollback: Restore-TalimiAcl.ps1 -Apply" -ForegroundColor Green
} else { Write-Host "`nDry run finished ($step icacls steps listed). Changes: none. This is a plan, not a result." -ForegroundColor Green }
} catch {
  $msg = $_.Exception.Message
  if ($Apply) {
    try { Set-SetupFailed $Admin $script:currentPhase $msg } catch { }
    Write-Host "`nSETUP INCOMPLETE - failed in phase '$($script:currentPhase)'. NOTHING is reported as complete." -ForegroundColor Red
    Write-Host "Reason: $msg" -ForegroundColor Red
    Write-Host "State: $Admin\setup-state.json (no secrets). Existing backups were not modified. Fix the cause, then re-run  .\Setup-Server.ps1 -Apply  to RESUME (validated steps are reused, idempotent steps re-run)." -ForegroundColor Yellow
    exit 1
  }
  throw
}
