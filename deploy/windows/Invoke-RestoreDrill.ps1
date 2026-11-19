<#
.SYNOPSIS
  Staging database restore drill: restores a SQL backup of talimi_staging into a unique TEMPORARY database, verifies it, drops it.
  Never modifies talimi_staging, never touches CPA, never deletes or alters the backup file. Library: RestoreDrill.ps1.

.EXAMPLE
  # Plan only (default): verifies the newest backup file offline, makes no database connection, creates nothing.
  powershell -ExecutionPolicy Bypass -File C:\Talimi-Admin\Invoke-RestoreDrill.ps1

.EXAMPLE
  # Real drill (needs explicit approval of creating + dropping ONE temporary database): fresh read-only dump, restore, verify, drop.
  powershell -ExecutionPolicy Bypass -File C:\Talimi-Admin\Invoke-RestoreDrill.ps1 -CreateBackup -Execute -ApprovalRef "owner-2026-11-19" -ApproveCreateDropTempDatabase
#>
[CmdletBinding()]
param(
  [string]$Root = 'C:\Talimi-Staging',
  [string]$BackupFile = '',
  [switch]$CreateBackup,
  [switch]$Execute,
  [string]$ApprovalRef = '',
  [switch]$ApproveCreateDropTempDatabase,
  [switch]$KeepDatabase,
  [switch]$SkipLiveCompare,
  [string]$DrillDefaultsFile = '',
  [string]$Mysql = '',
  [string]$MysqlDump = ''
)
$ErrorActionPreference = 'Stop'
# Exit code contract (also when started with `&` or -Command): 0 only for a PASSED drill or a PLAN; 1 for everything else, including any
# unexpected error and a result that cannot be determined. Nothing here can end the script with a success code by accident.
try {
  if ($Root -ne 'C:\Talimi-Staging') { throw "Refusing: Root must be C:\Talimi-Staging (got '$Root')." }
  . (Join-Path $PSScriptRoot 'RestoreDrill.ps1')
  $p = @{ Root = $Root; BackupFile = $BackupFile; CreateBackup = $CreateBackup; Execute = $Execute; ApprovalRef = $ApprovalRef
          ApproveCreateDropTempDatabase = $ApproveCreateDropTempDatabase; KeepDatabase = $KeepDatabase; SkipLiveCompare = $SkipLiveCompare
          DrillDefaultsFile = $DrillDefaultsFile; Mysql = $Mysql; MysqlDump = $MysqlDump }
  $r = @(Invoke-RestoreDrill @p | Where-Object { $_ -and $_.PSObject.Properties['result'] }) | Select-Object -Last 1
  if ($null -eq $r) { Write-Host 'RESULT: FAILED (the drill returned no result object)'; exit 1 }
  if ($r.result -eq 'PASSED' -or $r.result -eq 'PLAN') { exit 0 }
  exit 1
} catch {
  Write-Host ("RESULT: FAILED - " + $_.Exception.Message)
  exit 1
}
