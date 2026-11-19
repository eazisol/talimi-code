<#
.SYNOPSIS
  Gives Talimi PHP its OWN temp folder (C:\Talimi-Staging\tmp) so the IIS hardening (processModel.manualGroupMembership=true) no longer depends on
  write access to the shared C:\Windows\Temp. DEFAULT IS A DRY RUN. Talimi-only: C:\Windows\Temp, IIS_IUSRS, CPA and applicationHost.config are never touched.

.DESCRIPTION
  Apply (-Apply -AcceptPoolRecycle, Administrator):
    1. fail-closed preflight (also in the dry run): pool SID resolves, php.ini exists and is parseable, php-cgi.exe -i reports that it loads THAT php.ini,
       open_basedir (if set) allows the folder, an existing C:\Talimi-Staging\tmp is either correct or left alone and reported.
    2. immutable run record + byte copy of php.ini under C:\Talimi-Admin\php-temp\run-<id>\ (SHA-256 recorded)
    3. creates C:\Talimi-Staging\tmp: inheritance removed, SYSTEM Full, Administrators Full, pool identity Modify (no WRITE_DAC / WRITE_OWNER), nobody else; verifies the ACL
    4. php.ini: upload_tmp_dir and sys_temp_dir = C:\Talimi-Staging\tmp (everything else untouched); verifies by re-reading it
    5. recycles ONLY the Talimi pool (the existing narrow SYSTEM task), bounded health (/up, /api/v1/plans), php-cgi.exe -i must report the new values
    On any failure the run restores php.ini byte for byte (hash checked), removes the folder if this run created it and it is empty, recycles and checks health again.
  Rollback (-Rollback -AcceptPoolRecycle [-RunId]): the same restore for a finished run. REFUSES while the pool has manualGroupMembership=true: roll the IIS hardening back
  first (Harden-TalimiPool.ps1 -Rollback), otherwise PHP would lose its temp folder.
  Exit codes: 0 ok | 1 refused, or failed-but-restored-and-healthy | 2 CRITICAL (site not healthy) | 3 dry-run preflight found problems.

.EXAMPLE
  .\Set-TalimiPhpTemp.ps1                                  # dry run: preflight + exact commands, changes nothing
  .\Set-TalimiPhpTemp.ps1 -Apply -AcceptPoolRecycle        # administrator, after review and approval
  .\Set-TalimiPhpTemp.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$Rollback,
  [switch]$AcceptPoolRecycle,
  [string]$RunId = '',
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [string]$Root = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$ApiUrl = 'https://api-staging.talimi.co'
)
$ErrorActionPreference = 'Stop'
if ($Root -ne 'C:\Talimi-Staging' -or $Admin -ne 'C:\Talimi-Admin') { throw 'Roots are fixed to C:\Talimi-Staging and C:\Talimi-Admin.' }
. (Join-Path $PSScriptRoot 'PhpTemp.ps1')
function Assert-Administrator { if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' } }
$poolSid = try { (New-Object Security.Principal.NTAccount("IIS APPPOOL\$Pool")).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
if (-not $poolSid) { throw "Cannot resolve IIS APPPOOL\$Pool to a SID (is the pool created?). Nothing was changed." }
if ($Apply -and $Rollback) { throw 'Use -Apply or -Rollback, not both.' }

if ($Rollback) {
  Assert-Administrator
  if (-not $AcceptPoolRecycle) { throw 'Rollback recycles the Talimi pool. Re-run with -AcceptPoolRecycle.' }
  $mgm = Get-PoolManualGroupMembership $Pool
  if ($mgm -ne 'false') { Write-Host "REFUSED: the pool has manualGroupMembership=$mgm. Roll the IIS hardening back first (.\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle); otherwise PHP loses its temp folder. Nothing was changed." -ForegroundColor Yellow; exit 1 }
  $paths = Get-PhpTempPaths $Root $Admin
  $run = Get-PhpTempRun $paths.RunsDir $RunId
  Write-Host "Rolling back php-temp run $($run.id) (status $($run.status))." -ForegroundColor Yellow
  try { $rb = Invoke-PhpTempRollback $Root $Admin $run $ApiUrl } catch { Write-Host "CRITICAL: $($_.Exception.Message)" -ForegroundColor Red; exit 2 }
  $rb.Notes | ForEach-Object { Write-Host "  $_" }
  if ($rb.Ok) { $run.status = 'rolled-back'; Save-PhpTempRun $paths.RunsDir $run; Write-Host "Rollback verified; health: $($rb.Health.Detail)." -ForegroundColor Green; exit 0 }
  Write-Host "CRITICAL: php.ini restored but the site is not healthy ($($rb.Health.Detail)). Check the pool and the Talimi PHP error log." -ForegroundColor Red; exit 2
}

if ($Apply) {
  Assert-Administrator
  if (-not $AcceptPoolRecycle) { throw 'Apply recycles the Talimi pool. Re-run with -AcceptPoolRecycle.' }
  Write-Host '*** APPLYING ***' -ForegroundColor Yellow
  $r = Invoke-PhpTempApply $Root $Admin $Pool $poolSid $ApiUrl
  $r.Notes | ForEach-Object { Write-Host "  $_" }
  switch ($r.Outcome) {
    'success'     { Write-Host "OK (run $($r.RunId)). Next: .\Harden-TalimiPool.ps1 (dry run) - the Windows Temp blocker should be gone." -ForegroundColor Green; exit 0 }
    'refused'     { Write-Host "REFUSED, nothing was changed: $($r.Error)" -ForegroundColor Yellow; exit 1 }
    'rolled-back' { Write-Host "FAILED and ROLLED BACK (run $($r.RunId)); php.ini restored, site healthy. Reason: $($r.Error)" -ForegroundColor Yellow; exit 1 }
    default       { Write-Host "CRITICAL (run $($r.RunId)): $($r.Error)" -ForegroundColor Red; exit 2 }
  }
}

Write-Host '*** DRY RUN: read-only, nothing is changed ***' -ForegroundColor Yellow
$pre = Get-PhpTempPreflight $Root $Admin $poolSid
$p = $pre.Paths
Write-Host "Pool SID: $poolSid"
Write-Host "php.ini : $($p.Ini)  (exists: $($pre.State.IniExists))"
foreach ($k in @(Get-PhpIniPaths $p.Ini)) { Write-Host ("  current {0} = {1}" -f $k.Key, $k.Path) }
Write-Host "Temp dir: $($p.Dir)  (exists: $($pre.State.DirExists), ACL correct: $($pre.State.DirOk))"
Write-Host "`nPlanned changes:" -ForegroundColor Cyan
if ($pre.State.Applied) { Write-Host '  none: already configured.' -ForegroundColor Green }
else {
  if (-not $pre.State.DirExists) { New-TalimiTempDir $Root $poolSid -WhatIfOnly | ForEach-Object { Write-Host "  $_" } }
  $pre.State.IniChanges | ForEach-Object { Write-Host "  php.ini $_" }
  Write-Host '  backup of php.ini + run record under C:\Talimi-Admin\php-temp\run-<id>\; recycle ONLY the Talimi pool; health check; automatic restore on failure.'
}
if ($pre.Problems.Count) { Write-Host "`nPREFLIGHT FAILED (fail closed):" -ForegroundColor Red; $pre.Problems | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red }; exit 3 }
Write-Host "`nPreflight OK. Apply with: .\Set-TalimiPhpTemp.ps1 -Apply -AcceptPoolRecycle" -ForegroundColor Green
exit 0
