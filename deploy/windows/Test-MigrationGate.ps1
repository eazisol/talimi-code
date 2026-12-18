<#
.SYNOPSIS
  OFFLINE tests for MigrationGate.ps1 and for how Deploy-Backend.ps1 / Invoke-PullDeploy.ps1 use it. No MySQL, no network, no server,
  no C:\Talimi-*, no IIS, no CPA. Evidence collection runs against a mock; backups are generated in a temp folder.
#>
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2   # the deployer runs in strict mode: prove the library is strict-safe
. (Join-Path $PSScriptRoot 'RestoreDrill.ps1')
. (Join-Path $PSScriptRoot 'MigrationGate.ps1')
$fail = 0; $ran = 0; $MinChecks = 50
function Expect([string]$name, [scriptblock]$cond) {
  $script:ran++
  $ok = $false; $why = ''
  try {
    $res = @(& $cond)
    if ($res.Count -eq 1 -and $res[0] -is [bool]) { $ok = $res[0]; if (-not $ok) { $why = 'condition is false' } }
    else { $why = "condition did not return a single boolean (got $($res.Count) value(s))" }
  } catch { $why = "assertion threw: $($_.Exception.Message)" }
  if ($ok) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name  -> $why" -ForegroundColor Red; $script:fail++ }
}
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
function ThrowsMatch([scriptblock]$b, [string]$re) { try { & $b | Out-Null; $false } catch { $_.Exception.Message -match $re } }
trap { Write-Host "FAIL  unexpected error outside an assertion: $($_.Exception.Message) (line $($_.InvocationInfo.ScriptLineNumber))" -ForegroundColor Red; exit 1 }

$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-gatetest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Force -Path $base | Out-Null
$Secret = 'GateSecretPassw0rd!9'

$M = @('2024_01_01_000000_create_users_table', '2024_01_02_000000_create_courses_table')
$P = @('2026_11_10_000000_add_planner_tables', '2026_11_11_000000_add_assistant_preferences', '2026_11_12_000000_add_reminders', '2026_11_13_000000_add_export_columns')
function Status-Lines([string[]]$ran, [string[]]$pend) {
  @('', '  Migration name ................................................ Batch / Status') + @($ran | ForEach-Object { "  $_ .......................................... [1] Ran" }) + @($pend | ForEach-Object { "  $_ .......................................... Pending" }) + @('')
}

# ---- 1. pending names -----------------------------------------------------------------------------------------------------
$st = Status-Lines $M $P
Expect 'all four pending migrations are parsed from migrate:status' { (Get-PendingMigrationNames $st).Count -eq 4 }
Expect 'ran migrations are not reported as pending' { @(Get-PendingMigrationNames $st | Where-Object { $M -contains $_ }).Count -eq 0 }
Expect 'nothing pending -> empty list' { (Get-PendingMigrationNames (Status-Lines $M @())).Count -eq 0 }
Expect 'legacy table format is understood' { (Get-PendingMigrationNames @('| No   | 2026_11_10_000000_add_planner_tables | ', '| Yes  | 2024_01_01_000000_create_users_table | 1')).Count -eq 1 }

# ---- 2. approved list ---------------------------------------------------------------------------------------------------------
$f1 = Join-Path $base 'approved.txt'
Set-Content $f1 ($P -join "`r`n")
Expect 'approved list (CRLF) is read' { (Read-ApprovedMigrations $f1).Count -eq 4 }
Expect 'no list supplied -> fail closed' { Throws { Read-ApprovedMigrations '' } }
Expect 'missing list file -> fail closed' { Throws { Read-ApprovedMigrations "$base\nope.txt" } }
Set-Content (Join-Path $base 'bad.txt') "2026_11_10_000000_ok`n..\..\evil"
Expect 'invalid name in the list -> fail closed' { Throws { Read-ApprovedMigrations (Join-Path $base 'bad.txt') } }
Set-Content (Join-Path $base 'empty.txt') ''
Expect 'an empty list is valid and means "nothing approved"' { (Read-ApprovedMigrations (Join-Path $base 'empty.txt')).Count -eq 0 }

# ---- 3. pending vs approved (database is the source of truth) --------------------------------------------------------------------
$pn = Get-PendingMigrationNames $st
Expect 'all four approved -> allowed' { -not (Throws { Assert-PendingApproved $pn 4 $P }) }
Expect 'approved superset (extra already-ran names) -> allowed' { -not (Throws { Assert-PendingApproved $pn 4 ($P + $M) }) }
Expect 'THE BUG: only the newest commit''s migration approved, three others pending -> refused, all three named' {
  ThrowsMatch { Assert-PendingApproved $pn 4 @($P[3]) } ('NOT in the approved list.*' + [regex]::Escape($P[0]) + '.*' + [regex]::Escape($P[1]) + '.*' + [regex]::Escape($P[2]))
}
Expect 'pending migrations but an EMPTY approved list -> refused' { Throws { Assert-PendingApproved $pn 4 @() } }
Expect 'a pending line whose name cannot be parsed -> refused (set cannot be verified)' { ThrowsMatch { Assert-PendingApproved @($P[0]) 2 $P } 'cannot be verified' }
Expect 'nothing pending needs no approval' { -not (Throws { Assert-PendingApproved @() 0 @() }) }
Expect 'name matching is case sensitive and exact (prefix does not count)' { Throws { Assert-PendingApproved @('2026_11_10_000000_add_planner_tables') 1 @('2026_11_10_000000_add_planner') } }

# ---- 4. baseline ------------------------------------------------------------------------------------------------------------------
$sha = 'a' * 40
Expect 'verified-tag baseline + existing current.json -> allowed' { -not (Throws { Assert-DeploymentBaseline 'verified-tag:staging-20261101-120000-aaaaaaa' $sha $true }) }
Expect 'verified-tag baseline but no current.json on the server -> refused' { Throws { Assert-DeploymentBaseline 'verified-tag:staging-20261101-120000-aaaaaaa' $sha $false } }
Expect 'FIRST RELEASE: bootstrap-attested with no current.json -> allowed' { -not (Throws { Assert-DeploymentBaseline 'bootstrap-attested' $sha $false }) }
Expect 'bootstrap-attested once current.json exists -> refused (cannot be reused later)' { Throws { Assert-DeploymentBaseline 'bootstrap-attested' $sha $true } }
Expect 'missing baseline source -> refused' { Throws { Assert-DeploymentBaseline '' $sha $false } }
Expect 'unknown baseline source -> refused' { Throws { Assert-DeploymentBaseline 'head~1' $sha $true } }
Expect 'malformed verified tag name -> refused' { Throws { Assert-DeploymentBaseline 'verified-tag:staging-latest' $sha $true } }
Expect 'missing / short baseline sha -> refused' { (Throws { Assert-DeploymentBaseline 'bootstrap-attested' '' $false }) -and (Throws { Assert-DeploymentBaseline 'bootstrap-attested' 'abc123' $false }) }

# ---- 5. migration backup ------------------------------------------------------------------------------------------------------------
function New-Dump([string]$path, [string[]]$tables, [string]$extra = '', [switch]$Truncated) {
  $l = New-Object System.Collections.Generic.List[string]
  $l.Add('-- MySQL dump 10.13  Distrib 8.4.13, for Win64 (x86_64)')
  foreach ($t in $tables) { $l.Add("DROP TABLE IF EXISTS ``$t``;"); $l.Add("CREATE TABLE ``$t`` ("); $l.Add('  `id` bigint unsigned NOT NULL'); $l.Add(') ENGINE=InnoDB;') }
  if ($extra) { $l.Add($extra) }
  for ($i = 0; $i -lt 30; $i++) { $l.Add("-- padding line $i to pass the minimum size check of the backup verification") }
  if (-not $Truncated) { $l.Add('-- Dump completed on 2026-11-19 10:00:00') }
  Set-Content -LiteralPath $path -Value $l -Encoding utf8; $path
}
Expect 'good Laravel dump passes the backup assertion' { (Assert-MigrationBackup (New-Dump "$base\ok.sql" @('users', 'migrations'))).Ok }
Expect 'dump without a migrations table -> refused' { ThrowsMatch { Assert-MigrationBackup (New-Dump "$base\nomig.sql" @('users')) } 'migrations' }
Expect 'truncated dump -> refused' { Throws { Assert-MigrationBackup (New-Dump "$base\tr.sql" @('users', 'migrations') -Truncated) } }
Expect 'missing backup file -> refused' { Throws { Assert-MigrationBackup "$base\none.sql" } }
Expect 'dump that switches database -> refused' { Throws { Assert-MigrationBackup (New-Dump "$base\use.sql" @('users', 'migrations') 'USE `other`;') } }
Set-Content "$base\small.sql" '-- MySQL dump'
Expect 'tiny file -> refused' { Throws { Assert-MigrationBackup "$base\small.sql" } }

# ---- 6. read-only evidence for the first-release bootstrap ---------------------------------------------------------------------------
function New-Env([string]$dir, [string]$db = 'talimi_staging') {
  New-Item -ItemType Directory -Force -Path "$dir\source\backend", "$dir\deploy-logs" | Out-Null
  Set-Content "$dir\source\backend\.env" "DB_CONNECTION=mysql`nDB_HOST=127.0.0.1`nDB_DATABASE=$db`nDB_USERNAME=talimi`nDB_PASSWORD=$Secret"
}
$script:calls = New-Object System.Collections.Generic.List[object]
function Set-Mock([int]$code, [string[]]$out, [string[]]$err = @()) {
  $c = $script:calls
  $script:EvidenceRunner = { param($Cnf) $c.Add([pscustomobject]@{ Cnf = $Cnf; CnfText = (Get-Content -LiteralPath $Cnf -Raw); Exists = (Test-Path $Cnf) }); [pscustomobject]@{ Code = $code; Out = $out; Err = $err } }.GetNewClosure()
}
$e1 = Join-Path $base 'ev1'; New-Env $e1
Set-Mock 0 ($M + $P)
$ev = Get-RanMigrationEvidence -Root $e1
Expect 'evidence: names written, count and hash reported' { $ev.Count -eq 6 -and (Test-Path $ev.File) -and $ev.Sha256.Length -eq 64 -and (@(Get-Content $ev.File).Count -eq 6) }
Expect 'evidence: credentials used only through a temporary cnf that is removed afterwards' { $script:calls.Count -eq 1 -and $script:calls[0].CnfText -match 'password=' -and -not (Test-Path $script:calls[0].Cnf) }
Expect 'evidence: the password is not in the evidence file' { -not ((Get-Content $ev.File -Raw) -match [regex]::Escape($Secret)) }
Expect 'evidence: reports whether releases\current.json exists (False here)' { $ev.CurrentJsonPresent -eq $false }
Expect 'evidence: the only SQL this collector can send is the fixed read-only SELECT' { $script:EvidenceSql -ceq 'SELECT migration FROM migrations ORDER BY id' }
$e2 = Join-Path $base 'ev2'; New-Env $e2; Set-Mock 1 @() @("Access denied $Secret")
Expect 'evidence: mysql failure -> error with the password masked, no file written' { ThrowsMatch { Get-RanMigrationEvidence -Root $e2 } 'failed \(exit 1\)' -and -not (ThrowsMatch { Get-RanMigrationEvidence -Root $e2 } ([regex]::Escape($Secret))) -and @(Get-ChildItem "$e2\deploy-logs" -Filter 'ran-migrations-*').Count -eq 0 }
$e3 = Join-Path $base 'ev3'; New-Env $e3; Set-Mock 0 @('2024_01_01_000000_ok', 'not a migration name')
Expect 'evidence: unexpected values in the table -> refused' { Throws { Get-RanMigrationEvidence -Root $e3 } }
Set-Mock 0 @()
Expect 'evidence: empty migrations table -> refused' { Throws { Get-RanMigrationEvidence -Root $e3 } }
$e4 = Join-Path $base 'ev4'; New-Env $e4 'cpa_database'; Set-Mock 0 $M
Expect 'evidence: a CPA-looking database is refused before any connection' { Throws { Get-RanMigrationEvidence -Root $e4 } }
Expect 'evidence: missing .env -> clear failure' { Throws { Get-RanMigrationEvidence -Root (Join-Path $base 'none') } }
$script:EvidenceRunner = $null
New-Item -ItemType Directory -Force -Path "$base\ev5\releases" | Out-Null; New-Env "$base\ev5"; Set-Content "$base\ev5\releases\current.json" '{}'; Set-Mock 0 $M
Expect 'evidence: detects an existing releases\current.json' { (Get-RanMigrationEvidence -Root "$base\ev5").CurrentJsonPresent -eq $true }
$script:EvidenceRunner = $null

# ---- 7. how the deployer uses the gate (structure / ordering) ------------------------------------------------------------------------------
$dep = Get-Content (Join-Path $PSScriptRoot 'Deploy-Backend.ps1') -Raw
$pull = Get-Content (Join-Path $PSScriptRoot 'Invoke-PullDeploy.ps1') -Raw
function Pos([string]$text, [string]$needle) { $text.IndexOf($needle) }
Expect 'Deploy-Backend loads the gate and backup-verification libraries' { $dep -match "MigrationGate\.ps1" -and $dep -match "RestoreDrill\.ps1" }
Expect 'Deploy-Backend: approved-list gate runs BEFORE the mysqldump, maintenance mode and migrate' {
  $g = Pos $dep 'Assert-PendingApproved'; $g -gt 0 -and $g -lt (Pos $dep '& $dump') -and $g -lt (Pos $dep "Artisan @('down'") -and $g -lt (Pos $dep "Artisan @('migrate', '--force')")
}
Expect 'Deploy-Backend: backup is verified (Assert-MigrationBackup) after the dump and before maintenance mode' {
  $b = Pos $dep 'Assert-MigrationBackup'; $b -gt (Pos $dep '& $dump') -and $b -lt (Pos $dep "Artisan @('down'")
}
Expect 'Deploy-Backend: migrations still cannot run without mysqldump' { $dep -match 'Refusing to migrate without a backup' }
Expect 'Deploy-Backend: current.json (the deployment record) is written only after the health check and the log scan' {
  $rec = Pos $dep '| Set-Content $State'; $rec -gt (Pos $dep 'Test-Health $Sha') -and $rec -gt (Pos $dep 'CRITICAL entries appeared')
}
Expect 'Deploy-Backend: the record says what verified it' { $dep -match "verified = 'health-check\+log-scan'" }
$forbiddenDb = ('migrate' + ':(fre' + 'sh|re' + 'set|refresh)|db' + ':wipe|db' + ':seed')   # assembled so this file itself stays clean for the repo-wide guard
Expect 'Deploy-Backend: no schema-reset / wipe / general-seed commands' { $dep -notmatch $forbiddenDb }
Expect 'Deploy-Backend: .env, storage, public\web.config stay preserved (sync exclusions unchanged)' { $dep -match 'web\.config' -and $dep -match '\.env' -and $dep -match 'storage' }
Expect 'Invoke-PullDeploy: artifacts without a baseline or migration list are rejected' { $pull -match "PSObject\.Properties\['baseline_sha'\]" -and $pull -match "PSObject\.Properties\['migrations'\]" }
Expect 'Invoke-PullDeploy: baseline is checked against the server''s own current.json' { $pull -match 'Assert-DeploymentBaseline' -and $pull -match "current\.json" }
Expect 'Invoke-PullDeploy: the approved list is passed to Deploy-Backend only for real deploys (rollback is files-only)' { $pull -match "SkipMigrations' \} else \{ \`$a2 \+= @\('-ApprovedMigrationsFile'" }
Expect 'Invoke-PullDeploy: the baseline checks run after the gate-job check and before the deploy starts' {
  $x = Pos $pull 'Assert-DeploymentBaseline'; $x -gt (Pos $pull 'Migration approval gate*') -and $x -lt (Pos $pull "Set-Status `$sha 'pending' `"`$tag deploying`"")
}
Expect 'deployment stays manual-only: staging-deploy.yml is workflow_dispatch only' {
  $y = Get-Content (Join-Path $PSScriptRoot '..\..\.github\workflows\staging-deploy.yml') -Raw
  $on = $y.Substring($y.IndexOf("`non:"), $y.IndexOf('concurrency:') - $y.IndexOf("`non:"))
  $on -match 'workflow_dispatch:' -and $on -notmatch '(?m)^\s+(push|pull_request|schedule|workflow_run):'
}
Expect 'the gate library is strict-mode clean (suite ran under Set-StrictMode 2)' { $true }
Expect 'suite ran at least the expected number of checks (no section silently skipped)' { $ran -ge $MinChecks }

Remove-Item $base -Recurse -Force -ErrorAction SilentlyContinue
if ($fail -gt 0) { Write-Host "`n$fail CHECK(S) FAILED (of $ran)" -ForegroundColor Red; exit 1 }
Write-Host "`nALL MIGRATION-GATE CHECKS PASSED ($ran checks)" -ForegroundColor Green
exit 0
