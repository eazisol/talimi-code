<#
.SYNOPSIS
  ONE deterministic validation command for the real Windows VPS. Run it elevated BEFORE any real ACL or IIS change:
      .\Invoke-AdminValidation.ps1
  It changes NOTHING on the server: tests run on disposable folders under %TEMP% only; server checks are dry runs / read-only.
  The ONLY exception is the explicit switch -InstallPortableNode, which (only if Node.js is missing) places a hash-verified portable Node.js under
  C:\Talimi-Staging\tools\node (Talimi-only: no installer, no PATH/registry/service change, nothing for CPA or IIS).
  Every part always runs, so ONE execution diagnoses every failure; the verdict is the exit code.
  Exit code 0 = every code validation passed (the server may proceed to the approved activation steps); 1 = at least one failed.

.DESCRIPTION
  Part A  CODE VALIDATION (must all pass, any failure = exit 1, STOP):
          A1 elevation, A2 PowerShell syntax + control characters + alias collisions for every script,
          A3 Harden-TalimiPool.ps1 -SelfTest, A4 Test-AclRollback.ps1 -RequireAdministrator (owner write, native icacls restore,
          exact DACL/owner restore, storage-link safety) on the REAL Windows,
          A4b the same suite under the simulated Windows Server 2025 inheritance behaviour, A5 Test-DeployBackend.ps1 (robocopy vs the storage junction),
          A6 deploy\scripts\security-regression.mjs (Node.js from PATH or the Talimi portable runtime; if neither exists it is SKIPPED and clearly NOT a pass;
          -RequireNode makes that a failure; it is mandatory in GitHub Actions).
  Part B  SERVER STATE (informational; read-only; never changes the verdict):
          B1 Setup-Server.ps1 dry run, B2 Harden-TalimiPool.ps1 preflight, B3 Audit-Isolation.ps1.
          A failing preflight here is EXPECTED until Setup-Server.ps1 -Apply has been approved and run.
  The full output is written to a log under %TEMP%; no password, token or key is read or printed.
#>
[CmdletBinding()]
param(
  [switch]$InstallPortableNode,             # if Node.js is missing: download+verify the pinned PORTABLE Node into C:\Talimi-Staging\tools\node (Talimi-only, nothing system-wide)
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
# A4b: the same suite under the SIMULATED Windows Server 2025 behaviour (no flag at creation; a protected DACL written through the OS path comes back without the flag)
if ($isAdmin) {
  $r = Invoke-Child 'Test-AclRollback.ps1' @('-RequireAdministrator', '-SimulateWindowsServer2025')
  $summary = ($r.Out | Where-Object { $_ -match 'Offline ACL rollback test' } | Select-Object -Last 1)
  $fails = @($r.Out | Where-Object { $_ -match '^FAIL' })
  Record 'A4b' 'Test-AclRollback.ps1 under simulated Windows Server 2025 inheritance behaviour' $(if ($r.Code -eq 0 -and -not $fails.Count -and $summary -match 'skipped \(need Administrator\): 0') { 'PASS' } else { 'FAIL' }) $(if ($fails.Count) { "$($fails.Count) failing check(s): " + (($fails | ForEach-Object { ($_ -replace '^FAIL\s+', '').Substring(0, [Math]::Min(230, ($_ -replace '^FAIL\s+', '').Length)) }) -join ' || ') } else { [string]$summary })
}
# A5
$r = Invoke-Child 'Test-DeployBackend.ps1'
Record 'A5' 'Test-DeployBackend.ps1 (robocopy vs the storage junction, .env/web.config preserved)' $(if ($r.Code -eq 0) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | ForEach-Object { $_.Substring(0, [Math]::Min(230, $_.Length)) }) -join ' || ')
# A5b IIS hardening: snapshot/restore, bounded start/health, rollback and critical outcome against a simulator (no IIS is touched)
$r = Invoke-Child 'Test-IisHardening.ps1'
Record 'A5b' 'Test-IisHardening.ps1 (site-scoped apphost snapshot/restore, bounded start + health, verified rollback, critical outcome; simulator)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | ForEach-Object { $_.Substring(0, [Math]::Min(230, $_.Length)) }) -join ' || ')
# A5c CPA isolation: plan, apply, verification, rollback and critical outcome on DISPOSABLE folders (no real CPA path is touched)
$r = Invoke-Child 'Test-CpaIsolation.ps1'
Record 'A5c' 'Test-CpaIsolation.ps1 (CPA least-privilege isolation: preflight, link refusal, apply, verification, exact rollback, critical outcome; disposable folders)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | ForEach-Object { $_.Substring(0, [Math]::Min(230, $_.Length)) }) -join ' || ')
# A5d Staging database restore drill: mock MySQL server, allowlisted SQL, approval gates, failure handling (no MySQL, no real database)
$r = Invoke-Child 'Test-RestoreDrill.ps1'
Record 'A5d' 'Test-RestoreDrill.ps1 (restore-drill allowlist, backup verification, approval gates, cleanup, failure handling; mock MySQL, no real database)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
# A5e Migration gate: baseline, pending-vs-approved, backup assertion, bootstrap evidence (offline mocks, no database)
$r = Invoke-Child 'Test-MigrationGate.ps1'
Record 'A5e' 'Test-MigrationGate.ps1 (approved-migration gate, trusted baseline, migration backup assertion, read-only bootstrap evidence; offline)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
# A5f Pull-Deploy poller: artifact timing, bounded retries, duplicate/concurrent runs, lock + permission diagnosis (mocked GitHub, fake deploy script)
$r = Invoke-Child 'Test-PullDeploy.ps1'
Record 'A5f' 'Test-PullDeploy.ps1 (poller defers runs whose artifact is not ready, bounded retries, one attempt per run, lock/permission handling; mocked GitHub, no deploy)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
# A5g Deploy-Backend failure reporting: sinks that cannot hide an error, structured DEPLOY_ERROR, lock diagnosis (stops at the first guard; deploys nothing)
$r = Invoke-Child 'Test-DeployDiagnostics.ps1'
Record 'A5g' 'Test-DeployDiagnostics.ps1 (Deploy-Backend early-failure reporting: console/log/fallback sinks, sanitized DEPLOY_ERROR, deploy.lock diagnosis; no deployment)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
# A5h Talimi-only PHP temp folder (the fix for the IIS full-hardening blocker): php.ini edit, folder ACL, apply/rollback flows; disposable folders, simulated pool/health
$r = Invoke-Child 'Test-PhpTemp.ps1'
Record 'A5h' 'Test-PhpTemp.ps1 (Talimi-only PHP temp folder: php.ini edit, real folder ACL, apply/rollback/health flows, hardening premise; disposable, simulated IIS)' $(if ($r.Code -eq 0 -and -not @($r.Out | Where-Object { $_ -match '^FAIL' }).Count) { 'PASS' } else { 'FAIL' }) (($r.Out | Where-Object { $_ -match '^FAIL' } | Select-Object -First 3) -join ' | ')
# A6  (Node.js: PATH first; else the Talimi-only portable runtime (verified by Get-PortableNode.ps1); installed only with -InstallPortableNode)
$sr = Join-Path $repo 'deploy\scripts\security-regression.mjs'
$nodeExe = $null; $nodeSource = ''
$nodeCmd = Get-Command node -ErrorAction SilentlyContinue
if ($nodeCmd) { $nodeExe = $nodeCmd.Source; $nodeSource = 'Node.js found on PATH' }
else {
  $portableDir = 'C:\Talimi-Staging\tools\node'
  if (Test-Path (Join-Path $portableDir 'node.verified.json')) {
    $g = Invoke-Child 'Get-PortableNode.ps1' @('-Destination', $portableDir)               # idempotent: re-verifies version + hash against the record, downloads nothing
    if ($g.Code -eq 0) { $nodeExe = Join-Path $portableDir 'node.exe'; $nodeSource = 'Talimi portable Node.js (hash-verified)' }
  }
  if (-not $nodeExe -and $InstallPortableNode) {
    $g = Invoke-Child 'Get-PortableNode.ps1' @('-Destination', $portableDir)               # downloads the pinned archive, verifies SHA-256 twice, extracts under C:\Talimi-Staging\tools only
    if ($g.Code -eq 0) { $nodeExe = Join-Path $portableDir 'node.exe'; $nodeSource = 'Talimi portable Node.js (downloaded and hash-verified now)' }
    else { Record 'A6' 'Talimi portable Node.js provisioning' 'FAIL' (($g.Out | Select-Object -Last 3) -join ' | ') }
  }
}
if ($nodeExe -and (Test-Path $sr)) {
  $out = & $nodeExe $sr 2>&1 | ForEach-Object { "$_" }; $code = $LASTEXITCODE; Log "----- security-regression.mjs via $nodeSource (exit $code)"; $out | ForEach-Object { Log $_ }
  Record 'A6' "security-regression.mjs ($nodeSource)" $(if ($code -eq 0) { 'PASS' } else { 'FAIL' }) ((($out | Where-Object { $_ -match '^FAIL' } | ForEach-Object { $_.Substring(0, [Math]::Min(230, $_.Length)) }) -join ' || ') + $(if ($code -eq 0) { ($out | Select-Object -Last 1) }))
} elseif (-not ($results | Where-Object { $_.Id -eq 'A6' })) {
  if ($RequireNode) { Record 'A6' 'security-regression.mjs (-RequireNode)' 'FAIL' 'no Node.js available. Run with -InstallPortableNode (Talimi-only, hash-verified, nothing system-wide) or install Node yourself' }
  else { Record 'A6' 'security-regression.mjs NOT EXECUTED' 'SKIPPED' 'no Node.js on this host. NOT a pass. Options: re-run with -InstallPortableNode (Talimi-only portable runtime under C:\Talimi-Staging\tools\node, SHA-256 pinned, no PATH/registry/installer), or rely on GitHub Actions where it is MANDATORY (checks.yml, job Dependency audit, required by the staging deploy)' }
}

Write-Host "`n== Part B: server state (informational, read-only) ==" -ForegroundColor Cyan
if (Test-Path 'C:\Talimi-Staging') {
  $r = Invoke-Child 'Setup-Server.ps1'
  $line = ($r.Out | Where-Object { $_ -match 'Dry run finished' } | Select-Object -Last 1)
  Record 'B1' 'Setup-Server.ps1 dry run (accounts kept, links allowed, owners, backup target)' $(if ($r.Code -eq 0 -and $line) { 'PASS' } else { 'FAIL' }) ((($r.Out | Where-Object { $_ -match 'link (ALLOWED|NOT ALLOWED)|object\(s\) owned|account .*: (EXISTS|missing)|anonymous identity|previous setup attempt|ACL backup plan' }) | Select-Object -First 6 | ForEach-Object { $_.Trim() }) -join ' | ')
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
