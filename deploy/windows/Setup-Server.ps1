<#
.SYNOPSIS
  ONE-TIME hardening + install for the Talimi staging pull-deployer. Run as Administrator, after review.
  DEFAULT IS A DRY RUN: it only prints the exact commands. Nothing changes unless -Apply is passed.

.DESCRIPTION
  Design (see docs/release/SERVER-SECURITY.md):
   * No GitHub runner on the VPS. GitHub-hosted runners build/test; this server PULLS a verified artifact.
   * svc-talimi-deploy (standard user) runs only the fixed scripts in C:\Talimi-Admin, which it cannot modify.
   * Pool recycling = one parameterless SYSTEM task that can only recycle 'Talimi-Staging'.
   * Every ACL change is confined to C:\Talimi-Staging and C:\Talimi-Admin. CPA paths, pool, bindings, certificate
     and database are never referenced, read or modified. A guard rejects any target outside those two roots.
   * ACLs are saved first (icacls /save) so every change can be undone with icacls /restore.
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [string]$DeployUser = 'svc-talimi-deploy',
  [string]$Root  = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$Pool  = 'Talimi-Staging'
)
$ErrorActionPreference = 'Stop'
if ($Root -ne 'C:\Talimi-Staging' -or $Admin -ne 'C:\Talimi-Admin') { throw 'Roots are fixed to C:\Talimi-Staging and C:\Talimi-Admin.' }
if ($Apply -and -not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' }

$B   = "$Root\source\backend"
$pool = "IIS AppPool\$Pool"
$step = 0
function Step([string]$why, [string]$exe, [string[]]$a) {
  $script:step++
  foreach ($t in $a) { if ($t -match '^[A-Za-z]:\\' -and $t -notlike 'C:\Talimi-Staging*' -and $t -notlike 'C:\Talimi-Admin*') { throw "Guard: refusing target outside Talimi roots: $t" } }
  Write-Host ("[{0:00}] {1}" -f $script:step, $why) -ForegroundColor Cyan
  Write-Host ("     {0} {1}" -f $exe, ($a -join ' '))
  if ($Apply) { & $exe @a | Out-Null; if ($LASTEXITCODE -ne 0 -and $exe -ne 'icacls.exe') { throw "failed: $exe" } }
}
Write-Host ($(if ($Apply) { '*** APPLYING ***' } else { '*** DRY RUN: nothing is changed. Re-run with -Apply to execute. ***' })) -ForegroundColor Yellow

# 0. Accounts (standard users, not administrators)
if ($Apply) {
  Add-Type -AssemblyName System.Web
  foreach ($u in $DeployUser, 'svc-talimi-worker') {
    if (-not (Get-LocalUser -Name $u -ErrorAction SilentlyContinue)) {
      $pw = [System.Web.Security.Membership]::GeneratePassword(40, 8)
      New-LocalUser -Name $u -Password (ConvertTo-SecureString $pw -AsPlainText -Force) -PasswordNeverExpires -UserMayNotChangePassword -Description 'Talimi staging service account' | Out-Null
      Write-Host "Created $u. Password (shown once; needed for Register-ScheduledTask; keep in a password manager):`n$pw" -ForegroundColor Yellow
    }
  }
} else { Write-Host "[00] New-LocalUser $DeployUser, svc-talimi-worker (standard users, random 40-char passwords, shown once)" -ForegroundColor Cyan }

if ($Apply) { New-Item -ItemType Directory -Force -Path "$Root\releases", "$Root\backups", "$Root\deploy-logs", "$Root\logs", "$Admin\secrets", "$Admin\acl-backup" | Out-Null }

# 1. Safety net: save current ACLs
Step 'Save current ACLs of the Talimi tree (undo: icacls C:\Talimi-Staging /restore <file>)' icacls.exe @($Root, '/save', "$Admin\acl-backup\talimi-staging-$(Get-Date -Format yyyyMMdd-HHmmss).acl", '/T', '/C')

# 2. Close the broad inheritance: no Users / Authenticated Users / Everyone anywhere under the Talimi root
Step 'Stop inheriting from C:\ (keep copies of current entries first)' icacls.exe @($Root, '/inheritance:d')
foreach ($grp in 'BUILTIN\Users', 'NT AUTHORITY\Authenticated Users', 'Everyone', 'BUILTIN\IIS_IUSRS', 'NT AUTHORITY\IUSR') {
  Step "Remove $grp from the Talimi tree (read, create, write, everything)" icacls.exe @($Root, '/remove:g', $grp, '/T', '/C')
}
Step 'Owner of the Talimi tree = Administrators (an owner can rewrite ACLs, so neither the pool nor Users may own application code)' icacls.exe @($Root, '/setowner', 'BUILTIN\Administrators', '/T', '/C')
Step 'Base rights: SYSTEM+Administrators full; IIS pool, deploy and worker accounts read/execute only' icacls.exe @($Root, '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${pool}:(OI)(CI)RX", "${DeployUser}:(OI)(CI)RX", 'svc-talimi-worker:(OI)(CI)RX')
# tools, php83, git, runner folders: nobody but Administrators can write (already true after the above)

# 3. Writable places, each minimal
Step 'Application writes: storage + bootstrap\cache (pool, deploy, worker)' icacls.exe @("$B\storage", '/grant', "${pool}:(OI)(CI)M", "${DeployUser}:(OI)(CI)M", 'svc-talimi-worker:(OI)(CI)M', '/T')
Step 'bootstrap\cache' icacls.exe @("$B\bootstrap\cache", '/grant', "${pool}:(OI)(CI)M", "${DeployUser}:(OI)(CI)M", 'svc-talimi-worker:(OI)(CI)M', '/T')
Step 'Deploy account may replace application code (the pool and worker may NOT)' icacls.exe @($B, '/grant', "${DeployUser}:(OI)(CI)M")
Step 'IIS anonymous static files (public) need read for IUSR' icacls.exe @("$B\public", '/grant', 'IUSR:(OI)(CI)RX')
Step 'Deploy history, releases, worker logs' icacls.exe @("$Root\releases", '/grant', "${DeployUser}:(OI)(CI)M")
Step 'deploy-logs' icacls.exe @("$Root\deploy-logs", '/grant', "${DeployUser}:(OI)(CI)M")
Step 'logs (worker + deploy)' icacls.exe @("$Root\logs", '/grant', "${DeployUser}:(OI)(CI)M", 'svc-talimi-worker:(OI)(CI)M')

# 4. Secrets: .env and DB dumps readable only by the identities that need them
Step '.env: only SYSTEM, Administrators, the pool, deploy (migrate) and worker (queue) may read; nobody else' icacls.exe @("$B\.env", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:F', 'BUILTIN\Administrators:F', "${pool}:R", "${DeployUser}:R", 'svc-talimi-worker:R')
Step 'backups (database dumps): Administrators, SYSTEM and the deploy account only' icacls.exe @("$Root\backups", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)M")
Step 'web.config: deploy account read-only (it cannot rewrite IIS config)' icacls.exe @("$B\public\web.config", '/inheritance:d')
Step 'web.config deny-write for deploy account' icacls.exe @("$B\public\web.config", '/deny', "${DeployUser}:(W,D,WDAC,WO)")

# 5. Admin-owned code + secrets folder
Step 'C:\Talimi-Admin: only SYSTEM+Administrators can write; deploy account read/execute' icacls.exe @($Admin, '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)RX")
Step 'secrets folder: Administrators+SYSTEM full, deploy read' icacls.exe @("$Admin\secrets", '/inheritance:r', '/grant:r',
  'NT AUTHORITY\SYSTEM:(OI)(CI)F', 'BUILTIN\Administrators:(OI)(CI)F', "${DeployUser}:(OI)(CI)R")

if ($Apply) {
  foreach ($f in 'Deploy-Backend.ps1', 'Invoke-PullDeploy.ps1', 'Recycle-Staging-Pool.ps1', 'Run-QueueWorker.ps1', 'Run-Scheduler.ps1', 'Run-Reverb.ps1') { Copy-Item "$PSScriptRoot\$f" "$Admin\$f" -Force }
  if (-not (Test-Path "$Admin\allowed-actors.txt")) { Set-Content "$Admin\allowed-actors.txt" "# GitHub logins allowed to trigger staging backend deploys (one per line, admin-edited only)" -Encoding ascii }
  $ex = "$Root\source\.git\info\exclude"
  if ((Test-Path $ex) -and -not (Select-String -Path $ex -Pattern 'backend/public/version.json' -Quiet)) { Add-Content $ex "`nbackend/public/version.json" }
} else { Write-Host '[--] Copy the six deploy/worker scripts from the repo into C:\Talimi-Admin (admin-reviewed copy; re-copy after any change)' -ForegroundColor Cyan }

# 6. Narrow elevation: parameterless SYSTEM task that can only recycle Talimi-Staging; deploy user may only RUN it
Write-Host '[06] Register scheduled task \Talimi\Recycle-Staging-Pool (SYSTEM) + SDDL: deploy user = read+execute only' -ForegroundColor Cyan
Write-Host '     SDDL  D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;GRGX;;;<SID of svc-talimi-deploy>)'
if ($Apply) {
  $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Admin\Recycle-Staging-Pool.ps1`""
  Register-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Recycle-Staging-Pool' -Action $action -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
  $sid = (Get-LocalUser $DeployUser).SID.Value
  $svc = New-Object -ComObject Schedule.Service; $svc.Connect()
  $svc.GetFolder('\Talimi').GetTask('Recycle-Staging-Pool').SetSecurityDescriptor("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;GRGX;;;$sid)", 0)
}

# 7. The pull-deployer itself (runs as the deploy account, every minute, never overlaps)
Write-Host '[07] Register scheduled task \Talimi\Pull-Deploy as svc-talimi-deploy (prompts for its password)' -ForegroundColor Cyan
if ($Apply) {
  $cred = Get-Credential -UserName $DeployUser -Message 'Password of svc-talimi-deploy (from step 0)'
  $a = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Admin\Invoke-PullDeploy.ps1`""
  $t = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)
  $s = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 40) -StartWhenAvailable
  Register-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy' -Action $a -Trigger $t -Settings $s -User $cred.UserName -Password $cred.GetNetworkCredential().Password -RunLevel Limited -Force | Out-Null
  Disable-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Pull-Deploy' | Out-Null
  Write-Host 'Pull-Deploy is registered DISABLED. Enable it only after the token file exists (docs/release/SERVER-SECURITY.md step 6).' -ForegroundColor Yellow
}
Write-Host "`nDone ($step steps). Then run deploy\windows\Audit-Isolation.ps1 (read-only) to confirm." -ForegroundColor Green
