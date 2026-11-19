<#
.SYNOPSIS
  READ-ONLY evidence for the first-release bootstrap: writes the migration names recorded in the staging database to a text file.

.DESCRIPTION
  Sends exactly one statement (SELECT migration FROM migrations ORDER BY id) to the database named in backend\.env. Writes nothing
  to the database, the application, IIS or any other path than deploy-logs\ran-migrations-<stamp>.txt. Credentials only via a
  temporary --defaults-extra-file (removed in finally). Copy the file to a machine with the repository and run
  deploy/scripts/bootstrap-baseline.sh (see docs/release/FIRST-RELEASE-BOOTSTRAP.md).
#>
[CmdletBinding()]
param([string]$Root = 'C:\Talimi-Staging', [string]$Mysql = '')
$ErrorActionPreference = 'Stop'
try {
  if ($Root -ne 'C:\Talimi-Staging') { throw "Refusing: Root must be C:\Talimi-Staging (got '$Root')." }
  . (Join-Path $PSScriptRoot 'RestoreDrill.ps1')
  . (Join-Path $PSScriptRoot 'MigrationGate.ps1')
  $e = Get-RanMigrationEvidence -Root $Root -Mysql $Mysql
  Write-Host "Migrations recorded in the staging database: $($e.Count)"
  Write-Host "Evidence file: $($e.File)"
  Write-Host "SHA-256:       $($e.Sha256)"
  Write-Host "releases\current.json present: $($e.CurrentJsonPresent)  (a bootstrap baseline is only valid while this is False)"
  Write-Host 'Next: copy the evidence file next to the repository and run: bash deploy/scripts/bootstrap-baseline.sh <target-sha> <evidence-file>'
  exit 0
} catch {
  Write-Host ("EVIDENCE FAILED: " + $_.Exception.Message)
  exit 1
}
