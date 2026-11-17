<#
.SYNOPSIS
  Rolls the Talimi tree back to the ACLs AND owners saved by Setup-Server.ps1 -Apply. DRY RUN by default.
  Touches only C:\Talimi-Staging (objects named in the backup). Verifies the result against the backup.

.DESCRIPTION
  Why not just `icacls C:\Talimi-Staging /restore`?  `icacls /save` stores names relative to the PARENT folder and does not
  store owners, so (a) the restore base must be the PARENT (C:\) and (b) owners need a separate step. This script does both
  and then compares every restored DACL and owner with the backup (fails closed on any difference).

  -UseIcacls  additionally runs the native `icacls C:\ /restore <acl.txt>` first (needs Administrator) so that command can be
              proven once on the real server; the per-object restore + verification then runs on top (idempotent).
  The first (original) backup is never overwritten: C:\Talimi-Admin\acl-backup\original.

.EXAMPLE
  .\Restore-TalimiAcl.ps1                      # shows the plan, changes nothing
  .\Restore-TalimiAcl.ps1 -Apply               # administrator: restore the ORIGINAL ACLs and owners and verify
  .\Restore-TalimiAcl.ps1 -BackupDir C:\Talimi-Admin\acl-backup\run-20261116-120000 -Apply
#>
[CmdletBinding()]
param(
  [string]$BackupDir = '',          # default: the validated baseline named by C:\Talimi-Admin\acl-backup\baseline.json (else ...\original)
  [switch]$Apply,
  [switch]$UseIcacls
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
$roots = @('C:\Talimi-Staging', 'C:\Talimi-Admin')
if (-not $BackupDir) {
  $ptr = Read-BaselinePointer 'C:\Talimi-Admin\acl-backup'
  $BackupDir = if ($ptr) { [string]$ptr.dir } else { 'C:\Talimi-Admin\acl-backup\original' }
  Write-Host "Using the rollback baseline: $BackupDir$(if ($ptr) { '  (named by baseline.json)' } else { '  (no pointer file; default)' })"
}
Assert-UnderRoots $BackupDir @('C:\Talimi-Admin')
$m = Test-AclBackup $BackupDir
if ($m.root -ne 'C:\Talimi-Staging') { throw "Backup root is '$($m.root)', expected C:\Talimi-Staging. Refusing." }
Write-Host ("Backup: {0} objects, created {1} on {2} by {3}" -f $m.objects, $m.created, $m.host, $m.by)
if ($Apply) {
  if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' }
  if ($UseIcacls) {
    $out = (& icacls.exe 'C:\' /restore (Join-Path $BackupDir 'acl.txt') 2>&1 | Out-String)
    if ($LASTEXITCODE -ne 0 -or $out -notmatch 'Successfully processed (\d+) files' -or ($out -match 'Failed processing (\d+) files' -and [int]$Matches[1] -gt 0)) { throw "native icacls restore failed: $out" }
    Write-Host 'Native icacls /restore (parent base C:\) succeeded.' -ForegroundColor Green
  }
  Restore-AclBackup $BackupDir $roots -Apply | Out-Null
} else {
  Restore-AclBackup $BackupDir $roots | Out-Null
  Write-Host 'Dry run: nothing changed. Re-run with -Apply (Administrator) to restore.' -ForegroundColor Yellow
}
