<#
.SYNOPSIS
  Talimi-ONLY minimum permission fix for manualGroupMembership=true: gives the Talimi pool identity READ on its OWN generated IIS configuration
  directory C:\inetpub\temp\appPools\Talimi-Staging (one explicit, inheritable ACE). DEFAULT IS A DRY RUN.

.DESCRIPTION
  Why: with manualGroupMembership=true the worker no longer holds IIS_IUSRS. The generated file Talimi-Staging.config already grants the pool Read, but its
  directory only grants IIS_IUSRS, so the worker cannot open it: WAS event 2307 -> 5203 -> Rapid-Fail 5002 -> HTTP 503 (seen on the VPS).
  What it changes (with -Apply, Administrator): exactly ONE ACL, on exactly ONE directory, ONE principal, Read only, no /T, after an icacls /save backup.
  What it never does: touch C:\inetpub, ...\temp or ...\appPools (shared with other pools), C:\Windows\Temp, any other pool directory, CPA, IIS settings;
  it does not start, stop or recycle anything.
  Persistence: the ACE is inheritable, so a config file that WAS replaces or regenerates inside the directory inherits it. If WAS ever deletes and recreates
  the DIRECTORY itself the ACE is lost: Harden-TalimiPool.ps1 preflight 5e detects that before any IIS change, and this script re-applies it.
  Undo: icacls "<dir>" /remove:g *<pool SID>   (the saved ACL is in <Admin>\iis-backup\).
.EXAMPLE
  .\Fix-PoolConfigAccess.ps1            # dry run: current gaps + the exact commands
  .\Fix-PoolConfigAccess.ps1 -Apply     # Administrator, after review and approval
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin'
)
$ErrorActionPreference = 'Stop'
if ($Admin -ne 'C:\Talimi-Admin') { throw 'Admin root is fixed to C:\Talimi-Admin.' }
. "$PSScriptRoot\IisHardening.ps1"
Write-Host ($(if ($Apply) { '*** APPLYING (one ACL on one directory) ***' } else { '*** DRY RUN: read-only ***' })) -ForegroundColor Yellow
$poolSid = try { (New-Object Security.Principal.NTAccount("IIS APPPOOL\$Pool")).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
if (-not $poolSid) { throw "Cannot resolve IIS APPPOOL\$Pool to a SID (does the pool exist?)." }
$tokenAfter = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $poolSid)          # token once IIS_IUSRS is gone
$cp = Get-PoolConfigPaths $Pool
Write-Host "Pool SID: $poolSid`nDirectory : $($cp.Dir)`nFile      : $($cp.File)"
$before = Test-PoolConfigAccess $Pool $tokenAfter
if ($before.Ok) { Write-Host 'Nothing to do: the pool token can already list/read its generated configuration directory and file.' -ForegroundColor Green; exit 0 }
$before.Gaps | ForEach-Object { Write-Host "  gap: $_" -ForegroundColor Yellow }
if (-not (Test-Path -LiteralPath $cp.Dir)) { Write-Host 'Cannot fix a missing directory (WAS creates it when the pool starts). Nothing changed.' -ForegroundColor Red; exit 3 }
$backup = "$Admin\iis-backup"
Write-Host 'Commands:' -ForegroundColor Cyan
Grant-PoolConfigAccess $Pool $poolSid $backup -WhatIfOnly | ForEach-Object { Write-Host "  $_" }
if (-not $Apply) { Write-Host "`nDry run finished. Changes: none." -ForegroundColor Green; exit 0 }
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' }
[void](Grant-PoolConfigAccess $Pool $poolSid $backup)
$after = Test-PoolConfigAccess $Pool $tokenAfter
if (-not $after.Ok) { $after.Gaps | ForEach-Object { Write-Host "  still: $_" -ForegroundColor Red }; Write-Host 'The grant did not close the gap. Undo: icacls on the directory /remove:g *<pool SID>.' -ForegroundColor Red; exit 1 }
Write-Host 'Done: the pool token can list/read its generated configuration directory and file. Nothing was started, stopped or recycled.' -ForegroundColor Green
exit 0
