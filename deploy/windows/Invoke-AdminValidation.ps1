<#
.SYNOPSIS
  ONE deterministic validation command for the real Windows VPS. Run it elevated BEFORE any real ACL or IIS change:
      .\Invoke-AdminValidation.ps1
  It changes NOTHING on the server: tests run on disposable folders under %TEMP% only; server checks are dry runs / read-only.
  Exit code 0 = every code validation passed (the server may proceed to the approved activation steps); 1 = at least one failed.

.DESCRIPTION
  Part A  CODE VALIDATION (must all pass, any failure = exit 1, STOP):
          A1 elevation, A2 PowerShell syntax + control characters + alias collisions for every script,
          A3 Harden-TalimiPool.ps1 -SelfTest, A4 Test-AclRollback.ps1 -RequireAdministrator (owner write, native icacls restore,
          exact DACL/owner restore, storage-link safety), A5 Test-DeployBackend.ps1 (robocopy vs the storage junction),
          A6 deploy\scripts\security-regression.mjs (when node is installed; otherwise reported as SKIPPED, not PASS).
  Part B  SERVER STATE (informational; read-only; never changes the verdict):
          B1 Setup-Server.ps1 dry run, B2 Harden-TalimiPool.ps1 preflight, B3 Audit-Isolation.ps1.
          A failing preflight here is EXPECTED until Setup-Server.ps1 -Apply has been approved and run.
  The full output is written to a log under %TEMP%; no password, token or key is read or printed.
#>
[CmdletBinding()]
param(
  [switch]$RequireNode,                     # make a missing Node.js a FAILURE here (it is mandatory in GitHub Actions regardless)
  [string[]]$OtherSitePaths = @(),          # optional: paths of another site to report on (read-only), e.g. the CPA web.config
  [string]$LogPath = (Join-Path ([IO.Path]::GetTempPath()) ("talimi-validation-{0}.log" -f (Get-Date -Format yyyyMMdd-HHmmss)))
)
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$repo = Split-Path (Split-Path $here -Parent) -Parent
$results = New-Object System.Collections.Generic.List[object]
function Log([string]$m) { Add-Content -LiteralPath $LogPath -Value $m -Encoding UTF8 }
function Record([string]$id, [string]$name, [string]$status, [string]$detail = '') {
  $results.Add([pscustomobject]@{ Id = $id; Name = $name; Status = $status; Detail = $detail })
  $color = switch ($status) { 'PASS' { 'Green' } 'FAIL' { 'Red' } 'SKIPPED' { 'Yellow' } default { 'Cyan' } }
  Write-Host ("{0,-4} {1,-8} {2}{3}" -f $id, $status, $name, $(if ($detail) { "  ($detail)" } else { '' })) -ForegroundColor $color
  Log ("{0} {1} {2} {3}" -f $id, $status, $name, $detail)
}
function Invoke-Child([string]$file, [string[]]$more = @()) {
  $out = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $here $file) @more 2>&1 | ForEach-Object { "$_" }
  $code = $LASTEXITCODE
  Log "----- $file $($more -join ' ') (exit $code)"; $out | ForEach-Object { Log $_ }
  [pscustomobject]@{ Code = $code; Out = @($out) }
}
New-Item -ItemType File -Force -Path $LogPath | Out-Null
Write-Host "Talimi Windows validation  host=$env:COMPUTERNAME  log=$LogPath" -ForegroundColor Cyan
Write-Host 'This run changes nothing on the server (disposable %TEMP% folders, dry runs and read-only checks only).' -ForegroundColor Cyan

Write-Host "`n== Part A: code validation (all must pass) ==" -ForegroundColor Cyan
# A1
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
Record 'A1' 'Administrator elevation' $(if ($isAdmin) { 'PASS' } else { 'FAIL' }) $(if (-not $isAdmin) { 'open an elevated PowerShell (Run as administrator)' })
# A2
$bad = @()
foreach ($f in Get-ChildItem -LiteralPath $here -Filter *.ps1) {
  $e = $null; [void][System.Management.Automation.Language.Parser]::ParseFile($f.FullName, [ref]$null, [ref]$e)
  if ($e.Count) { $bad += "$($f.Name): $($e.Count) parse error(s)" }
  if (Select-String -LiteralPath $f.FullName -Pattern '[\x00-\x08\x0B\x0C\x0E-\x1F]' -Quiet) { $bad += "$($f.Name): control character" }
  $ast = [System.Management.Automation.Language.Parser]::ParseFile($f.FullName, [ref]$null, [ref]$null)
  foreach ($fn in $ast.FindAll({ $args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] }, $true)) {
    $c = Get-Command $fn.Name -ErrorAction SilentlyContinue
    if ($c -and $c.CommandType -in 'Alias', 'Cmdlet') { $bad += "$($f.Name): function '$($fn.Name)' collides with $($c.CommandType) $($c.Name)" }
  }
}
Record 'A2' 'PowerShell syntax, control characters and alias collisions in every script' $(if ($bad.Count) { 'FAIL' } else { 'PASS' }) ($bad -join '; ')
# A3
$r = Invoke-Child 'Harden-TalimiPool.ps1' @('-SelfTest')
Record 'A3' 'Harden-TalimiPool.ps1 -SelfTest (permission model, link walker, static asset selection)' $(if ($r.Code -eq 0) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^(FAIL|Self test)' } | Select-Object -First 3) -join ' | ')
# A4
if ($isAdmin) {
  $r = Invoke-Child 'Test-AclRollback.ps1' @('-RequireAdministrator')
  $summary = ($r.Out | Where-Object { $_ -match 'Offline ACL rollback test' } | Select-Object -Last 1)
  $fails = @($r.Out | Where-Object { $_ -match '^FAIL' })
  Record 'A4' 'Test-AclRollback.ps1 -RequireAdministrator (exact DACL/owner restore, native icacls restore, link safety)' $(if ($r.Code -eq 0 -and -not $fails.Count -and $summary -match 'skipped \(need Administrator\): 0') { 'PASS' } else { 'FAIL' }) $(if ($fails.Count) { "$($fails.Count) failing check(s): " + (($fails | ForEach-Object { ($_ -replace '^FAIL\s+', '').Substring(0, [Math]::Min(230, ($_ -replace '^FAIL\s+', '').Length)) }) -join ' || ') } else { [string]$summary })
} else { Record 'A4' 'Test-AclRollback.ps1 -RequireAdministrator' 'FAIL' 'needs elevation' }
# A5
$r = Invoke-Child 'Test-DeployBackend.ps1'
Record 'A5' 'Test-DeployBackend.ps1 (robocopy vs the storage junction, .env/web.config preserved)' $(if ($r.Code -eq 0) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | ForEach-Object { $_.Substring(0, [Math]::Min(230, $_.Length)) }) -join ' || ')
# A6
$node = Get-Command node -ErrorAction SilentlyContinue
$sr = Join-Path $repo 'deploy\scripts\security-regression.mjs'
if ($node -and (Test-Path $sr)) {
  $out = & $node.Source $sr 2>&1 | ForEach-Object { "$_" }; $code = $LASTEXITCODE; Log "----- security-regression.mjs (exit $code)"; $out | ForEach-Object { Log $_ }
  Record 'A6' 'security-regression.mjs (workflows, scripts, secrets, CPA/IIS/DB guards)' $(if ($code -eq 0) { 'PASS' } else { 'FAIL' }) (($out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
} elseif ($RequireNode) { Record 'A6' 'security-regression.mjs (-RequireNode)' 'FAIL' 'Node.js is not installed on this host' }
else { Record 'A6' 'security-regression.mjs' 'SKIPPED' 'Node.js is not installed on this host. This is reported separately and does NOT replace the check: it is MANDATORY in GitHub Actions (checks.yml, job Dependency audit, which the staging deploy requires). Run it anywhere with Node: node deploy/scripts/security-regression.mjs' }

Write-Host "`n== Part B: server state (informational, read-only) ==" -ForegroundColor Cyan
if (Test-Path 'C:\Talimi-Staging') {
  $r = Invoke-Child 'Setup-Server.ps1'
  $line = ($r.Out | Where-Object { $_ -match 'Dry run finished' } | Select-Object -Last 1)
  Record 'B1' 'Setup-Server.ps1 dry run (accounts kept, links allowed, owners, backup target)' $(if ($r.Code -eq 0 -and $line) { 'PASS' } else { 'FAIL' }) ((($r.Out | Where-Object { $_ -match 'link (ALLOWED|NOT ALLOWED)|object\(s\) owned|account .*: (EXISTS|missing)|anonymous identity' }) | Select-Object -First 6 | ForEach-Object { $_.Trim() }) -join ' | ')
  $r = Invoke-Child 'Harden-TalimiPool.ps1'
  Record 'B2' 'Harden-TalimiPool.ps1 preflight' $(if ($r.Code -eq 0) { 'PASS' } elseif ($r.Code -eq 3) { 'INFO' } else { 'FAIL' }) $(if ($r.Code -eq 3) { 'preflight fails closed today (expected before Setup-Server -Apply): ' + ((($r.Out | Where-Object { $_ -match 'problem\(s\) in|^\s+- ' }) | Select-Object -First 4 | ForEach-Object { $_.Trim() }) -join ' | ') } else { "exit $($r.Code)" })
  $am = @(); if ($OtherSitePaths.Count) { $am = @('-OtherSitePaths') + @($OtherSitePaths) }
  $r = Invoke-Child 'Audit-Isolation.ps1' $am
  Record 'B3' 'Audit-Isolation.ps1 (read-only)' 'INFO' "exit $($r.Code) (1 = read exposure, 2 = write exposure of another site, recorded as an unresolved isolation blocker)"
} else { Record 'B0' 'Server state' 'SKIPPED' 'C:\Talimi-Staging not present on this host' }

$fail = @($results | Where-Object { $_.Status -eq 'FAIL' })
$skip = @($results | Where-Object { $_.Status -eq 'SKIPPED' })
Write-Host ''
if ($fail.Count) {
  Write-Host ("VALIDATION FAILED: {0} check(s). STOP: do not run Setup-Server.ps1 -Apply or Harden-TalimiPool.ps1 -Apply. Send the log: {1}" -f $fail.Count, $LogPath) -ForegroundColor Red
  $fail | ForEach-Object { Write-Host ("  {0} {1}: {2}" -f $_.Id, $_.Name, $_.Detail) -ForegroundColor Red }
  exit 1
}
Write-Host ("VALIDATION PASSED (code). {0} check(s) skipped. This does NOT approve the activation: owner approval, the CPA decision and the GitHub prerequisites are separate gates (docs/release/ACTIVATION-RUNBOOK.md). Log: {1}" -f $skip.Count, $LogPath) -ForegroundColor Green
exit 0
