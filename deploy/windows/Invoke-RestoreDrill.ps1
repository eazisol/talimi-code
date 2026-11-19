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
if ($Root -ne 'C:\Talimi-Staging') { throw "Refusing: Root must be C:\Talimi-Staging (got '$Root')." }
. (Join-Path $PSScriptRoot 'RestoreDrill.ps1')
$p = @{ Root = $Root; BackupFile = $BackupFile; CreateBackup = $CreateBackup; Execute = $Execute; ApprovalRef = $ApprovalRef
        ApproveCreateDropTempDatabase = $ApproveCreateDropTempDatabase; KeepDatabase = $KeepDatabase; SkipLiveCompare = $SkipLiveCompare
        DrillDefaultsFile = $DrillDefaultsFile; Mysql = $Mysql; MysqlDump = $MysqlDump }
$r = Invoke-RestoreDrill @p
if ($r.result -in 'PASSED', 'PLAN') { exit 0 } else { exit 1 }
